<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Aps;

use Gulf\Payments\Contracts\SupportsReturnConfirmation;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Enums\ActionType;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Gateways\AbstractGateway;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The Amazon Payment Services (APS, ex-PayFort — cards / mada / MEEZA / Apple Pay / KNET /
 * NAPS / Benefit / STC Pay; Egypt / UAE / KSA / Jordan / GCC) driver — the package's
 * EIGHTH real gateway and its FIRST form-POST-redirect PSP (design §0). It extends
 * AbstractGateway (so every disclaimed primitive inherits the capability-gated
 * UnsupportedCapability throw) and implements SupportsReturnConfirmation (so the browser
 * return lights up the return-URL ingress). The frozen GatewayDriver contract, RedirectAction,
 * and ActionType are UNTOUCHED — APS is merely the FIRST PRODUCER of the long-existing
 * ActionType::RedirectPost.
 *
 * ── THE CRUX — the form-POST initiation makes NO API call (design §3) ─────────
 * Unlike all seven shipped gateways, createCheckoutSession()/authorize() perform NO HTTP:
 * they locally build a SIGNED hidden-field set and return a RedirectAction{method:'POST',
 * parameters, type: RedirectPost} the customer's browser must HTTP-POST to APS's
 * …/FortAPI/paymentPage. The confirmation returns as TWO signed form-POSTs (the browser
 * return + the server notification), both verified with the SHA RESPONSE phrase; the
 * maintenance ops (capture / void / refund / check-status) are clean JSON POSTs to a
 * DIFFERENT host (…/FortAPI/paymentApi).
 *
 * ── Auth (design §1) — there is NO auth header at all ─────────────────────────
 * APS authenticates PER-MESSAGE: the access_code + merchant_identifier ride in every body/
 * field-set and the `signature` (SHA REQUEST phrase) proves possession. http() therefore
 * attaches ONLY the API base URL + timeout — NEVER withToken()/an authorization header.
 * Every maintenance call rides Concerns\SendsHttpRequests (the retryable 5xx/429/transport
 * → GatewayUnavailableException split). No SDK — zero new deps.
 *
 * ── The TWO-PHRASE signature (design §5) — one algorithm, two secrets ─────────
 * The SHA REQUEST phrase signs everything we SEND (the redirect field set + every
 * maintenance body); the SHA RESPONSE phrase verifies everything APS sends BACK (owned by
 * ApsWebhookParser). Crossing them is the classic APS bug — the driver never expresses a
 * cross-phrase call (ApsSignature bakes the phrase into the method name), and a crossed
 * CONFIG surfaces as APS message code 008 → ApsErrorMapper's crossed-phrase diagnosis.
 *
 * ── Reference model (design §4.1) — fort_id canonical, merchant_reference the creation key ──
 * Initiation makes no API call, so the creation-time row is keyed on our own
 * merchant_reference (= the ledger idempotency key); the first confirmation carries fort_id
 * + merchant_reference and the ingress re-keys the row merchant_reference → fort_id (the
 * Paymob alternate-reference mechanism, emitted by the parser). capture/void/refund/retrieve
 * then key by fort_id (retrieve sniffs which axis it was handed).
 *
 * ── Amounts are MINOR-UNIT integers (design §7) — the OPPOSITE of Tap/PayTabs ──
 * Outbound amounts are (string) toMinorUnits($money) — USD 10.00 → "1000", KWD 1.500 →
 * "1500". NEVER toMajorUnits. Because the amount is an integer string, there is no
 * per-currency decimal-formatting hazard inside the signature (Tap's trap does not exist).
 *
 * ── Capture-cumulative vs refund-increment ASYMMETRY (design §6.1/§6.3) ───────
 * capture() returns the CUMULATIVE captured total (from the REQUIRED follow-up CHECK_STATUS)
 * because PaymentTransitioner::applyLedger OVERLAYS amountCaptured (SETs, never accumulates).
 * refund() returns the INCREMENT of THIS call because PaymentManager::refund accumulates
 * itself. Do NOT confuse the two.
 */
final class ApsGateway extends AbstractGateway implements SupportsReturnConfirmation
{
    /** The APS maintenance-op success 2-digit statuses (design §6, RESEARCH §7). */
    private const CAPTURE_SUCCESS = '04';

    private const VOID_SUCCESS = '08';

    private const REFUND_SUCCESS = '06';

    /** The CHECK_STATUS ENVELOPE success (the query worked — the payment state is transaction_status). */
    private const QUERY_SUCCESS = '12';

    private readonly ApsSignature $signature;

    public function __construct(
        private readonly ApsConfig $config,
        private readonly ApsStatusMapper $status,
        private readonly ApsErrorMapper $errors,
        private readonly ApsWebhookParser $parser,
    ) {
        // The OUTBOUND signer — REQUEST phrase signs everything the driver sends (§5.4).
        $this->signature = new ApsSignature(
            $config->shaRequestPhrase,
            $config->shaResponsePhrase,
            $config->shaType,
        );
    }

    public function name(): string
    {
        return 'aps';
    }

    /**
     * The HONEST capability table (design §2). Everything not listed here is false —
     * AbstractGateway's gate then throws UnsupportedCapability for the disclaimed primitives
     * (CreateIntent, and the DISCLAIMED ManageCustomers/OffSession/SetupIntent/
     * NativeIdempotency), and ConfigValidator fails a flow at boot if it requires one APS
     * does not support. Void is CLAIMED but FULL-ONLY (VOID_AUTHORIZATION takes no amount;
     * there is no PartialVoid capability to disclaim). ThreeDSecure is a truthful declaration
     * (real card 3DS folded into the APS page); it has no dedicated primitive to gate.
     */
    public function supports(Capability $capability): bool
    {
        return match ($capability) {
            Capability::HostedCheckout,
            Capability::Authorize,
            Capability::Capture,
            Capability::PartialCapture,
            Capability::Void,           // FULL-ONLY — VOID_AUTHORIZATION takes no amount (§0.6)
            Capability::Refund,
            Capability::PartialRefund,
            Capability::ThreeDSecure,   // real card 3DS folded into the APS page (§0)
            Capability::Webhooks => true,
            default => false,
        };
    }

    /**
     * The hosted-checkout initiation (design §3.1, §9) — NO HTTP CALL. The driver fast-fails
     * (config / currency / customer_email), assembles the §9 zero-code field set, signs it
     * LAST with the REQUEST phrase, and returns a RedirectPost action the browser must
     * form-POST to …/FortAPI/paymentPage. The row is keyed on our merchant_reference (the
     * only handle that exists pre-payment); the first confirmation re-keys it to fort_id.
     */
    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        return $this->initiate($ctx, 'PURCHASE', 'create_checkout_session');
    }

    /**
     * Authorize a hold (design §3.1) — identical to createCheckoutSession with
     * command:'AUTHORIZATION' (the 7-day capture window). Still a local build → a
     * RedirectPost action; the status-02 confirmation then lands RequiresCapture.
     */
    public function authorize(FlowContext $ctx): GatewayResponse
    {
        $this->requireCapability(Capability::Authorize);

        return $this->initiate($ctx, 'AUTHORIZATION', 'authorize');
    }

    /**
     * Capture a held authorization (design §6.1): a JSON POST command:'CAPTURE' with an
     * amount ≤ authorized (full = the remaining resolved from a pre-CHECK_STATUS), THEN a
     * REQUIRED follow-up CHECK_STATUS for the CUMULATIVE captured total. The follow-up is not
     * optional: the capture response alone cannot say whether the hold is now fully or
     * partially captured, and applyLedger OVERLAYS amountCaptured (SETs), so the driver MUST
     * return the CUMULATIVE total, never the increment (contrast refund()).
     *
     * @param  string  $gatewayReference  the fort_id (UNCHANGED — never re-keys)
     */
    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        $this->requireCapability(Capability::Capture);
        $this->assertConfigured('capture');

        if ($amount !== null) {
            $amountString = (string) $this->toMinorUnits($amount);
            $currency = $amount->currency();
        } else {
            [$amountString, $currency] = $this->remainingForCapture($gatewayReference);
        }

        $captureResponse = $this->post(
            $this->signedBody([
                'command' => 'CAPTURE',
                'fort_id' => $gatewayReference,
                'amount' => $amountString,
                'currency' => $currency,
            ]),
            ['operation' => 'capture', 'reference' => $gatewayReference],
        );
        $this->assertSucceeded($captureResponse, self::CAPTURE_SUCCESS, ['operation' => 'capture', 'reference' => $gatewayReference]);

        // The REQUIRED follow-up — the SOLE truth source for the cumulative captured total
        // AND the fully-captured-vs-still-holding outcome (design §6.1 step 3).
        $query = $this->checkStatus($gatewayReference);
        $this->assertSucceeded($query, self::QUERY_SUCCESS, ['operation' => 'capture_status', 'reference' => $gatewayReference]);

        $queryCurrency = strtoupper($this->scalar($query['currency'] ?? '')) ?: $currency;
        $authorizedMinor = $this->intMinor($query['authorized_amount'] ?? null);
        $cumulativeMinor = $this->intMinor($query['captured_amount'] ?? null);
        if ($cumulativeMinor === 0) {
            // Single-capture common case: the query surfaced no cumulative captured figure,
            // so cumulative == this capture's own amount.
            $cumulativeMinor = $this->intMinor($amountString);
        }

        // Fully captured → Succeeded; a remainder → RequiresCapture (same-state legal).
        $captured = $authorizedMinor > 0 && $cumulativeMinor >= $authorizedMinor;

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: $captured ? PaymentStatus::Succeeded : PaymentStatus::RequiresCapture,
            amountCaptured: $this->moneyMinor($cumulativeMinor, $queryCurrency),
            raw: ['capture' => $captureResponse, 'status' => $query],
        );
    }

    /**
     * Void a held authorization (design §6.2): command:'VOID_AUTHORIZATION' — FULL-ONLY (no
     * amount param exists; pre-capture, 7-day window). An 08 status → Canceled
     * (requires_capture → canceled is legal); a failure body → ApsErrorMapper
     * (void_unavailable — post-capture or window elapsed). A captured charge is reversed via
     * refund() (the standard PSP split).
     *
     * @param  string  $gatewayReference  the fort_id
     */
    public function void(string $gatewayReference): GatewayResponse
    {
        $this->requireCapability(Capability::Void);
        $this->assertConfigured('void');

        $body = $this->post(
            $this->signedBody([
                'command' => 'VOID_AUTHORIZATION',
                'fort_id' => $gatewayReference,
            ]),
            ['operation' => 'void', 'reference' => $gatewayReference],
        );
        $this->assertSucceeded($body, self::VOID_SUCCESS, ['operation' => 'void', 'reference' => $gatewayReference]);

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Canceled,
            raw: $body,
        );
    }

    /**
     * Refund a captured transaction (design §6.3): command:'REFUND' (full + partial).
     * Returns the INCREMENT of THIS call (contrast capture()'s CUMULATIVE) — PaymentManager::
     * refund accumulates cumulatively itself and re-derives Refunded vs PartiallyRefunded from
     * the ledger. $amount null → full remaining (captured − refunded), resolved from one
     * pre-CHECK_STATUS. gatewayReference on the response is the INPUT fort_id (the row key
     * never changes). A failure body → ApsErrorMapper (refund_exceeds_remaining / _unavailable).
     */
    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        $this->requireCapability(Capability::Refund);
        $this->assertConfigured('refund');

        if ($amount !== null) {
            $amountString = (string) $this->toMinorUnits($amount);
            $currency = $amount->currency();
            $increment = $amount;
        } else {
            [$amountString, $currency] = $this->remainingForRefund($gatewayReference);
            $increment = $this->moneyMinor((int) $amountString, $currency);
        }

        $fields = [
            'command' => 'REFUND',
            'fort_id' => $gatewayReference,
            'amount' => $amountString,
            'currency' => $currency,
        ];
        // order_description is optional — the driver sends and hashes the IDENTICAL string,
        // omitted entirely when null/'' (never a default sentence that changes the digest).
        if ($reason !== null && trim($reason) !== '') {
            $fields['order_description'] = $reason;
        }

        $body = $this->post(
            $this->signedBody($fields),
            ['operation' => 'refund', 'reference' => $gatewayReference],
        );
        $this->assertSucceeded($body, self::REFUND_SUCCESS, ['operation' => 'refund', 'reference' => $gatewayReference]);

        return new GatewayResponse(
            // The INPUT reference — the row key never changes (design §4.1, §6.3).
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Refunded,
            amountRefunded: $increment,
            raw: $body,
        );
    }

    /**
     * The reconciliation primitive (design §6.4): query_command:'CHECK_STATUS' (NOT `command`
     * — the field key is genuinely different) keyed by the reference sniff (fort_id is
     * numeric; our merchant_reference is a hyphenated UUID). The envelope status 12 means the
     * query worked; the PAYMENT state is transaction_status, disambiguated for a partial
     * capture by the money fields. APS 4xx / a bad reference → ApsErrorMapper. Not
     * capability-gated (mandatory).
     */
    public function retrieve(string $gatewayReference): GatewayResponse
    {
        $this->assertConfigured('retrieve');

        $query = $this->checkStatus($gatewayReference);
        $this->assertSucceeded($query, self::QUERY_SUCCESS, ['operation' => 'retrieve', 'reference' => $gatewayReference]);

        return $this->projectStatus($query, $gatewayReference);
    }

    /**
     * Verify + normalize an APS server notification — delegated to the shared parser
     * (design §4.4). Stays ?NormalizedEvent: a capture-confirmation notification is
     * 200-ignored (null, §0.4); an absent/mismatched signature (or an empty configured
     * Response phrase) throws WebhookSignatureException → ingress 400.
     *
     * @param  array<string, mixed>  $headers
     */
    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        return $this->parser->fromWebhook($payload, $headers);
    }

    /**
     * Confirm a payment from the browser return (design §4.5) — SIGNED AND
     * DIRECT-NORMALIZED (the Paymob posture, NOT the PayTabs retrieve posture). APS's return
     * feedback is signed over its FULL param set (status/amount/ids), so after hash_equals it
     * is gateway-grade and normalizes straight through the SAME parser owner as the webhook —
     * the return collapses onto the webhook's dedupe slot by construction, with NO
     * PaymentRepository coupling and NO inline retrieve. Returns null for a non-APS /
     * unconfirmable return (→ ingress 200-ignore); a forged signature throws → ingress 400.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function parseReturn(array $query, array $headers): ?NormalizedEvent
    {
        return $this->parser->fromReturn($query, $headers);
    }

    /**
     * base URL (the …/FortAPI/paymentApi maintenance host) + timeout ONLY (design §1) —
     * NEVER withToken()/an authorization header: APS has no auth header, it authenticates
     * per-message via the signed body. Every call still rides SendsHttpRequests.
     */
    protected function http(): PendingRequest
    {
        return Http::asJson()
            ->acceptJson()
            ->baseUrl($this->config->apiBaseUrl)   // …/FortAPI/paymentApi — maintenance only
            ->timeout($this->config->timeout);      // NEVER withToken() — APS has no auth header
    }

    /**
     * The shared local build for createCheckoutSession()/authorize() (design §3.1) — NO
     * HTTP. Fast-fail, assemble the signed field set, return the RedirectPost action.
     */
    private function initiate(FlowContext $ctx, string $command, string $operation): GatewayResponse
    {
        $this->requireCapability(Capability::HostedCheckout);
        $this->assertConfigured($operation);
        $this->assertCurrencyEnabled($ctx->amount->currency(), $operation);

        $merchantReference = $this->merchantReference($ctx);
        $fields = $this->redirectFields($ctx, $command, $merchantReference);

        return new GatewayResponse(
            gatewayReference: $merchantReference,   // the ONLY handle that exists pre-payment (§4.1)
            status: PaymentStatus::Created,
            action: new RedirectAction(
                url: $this->config->checkoutBaseUrl,    // …/FortAPI/paymentPage
                method: 'POST',
                parameters: $fields,                    // incl. the computed 'signature'
                type: ActionType::RedirectPost,         // the flow preserves it (HostedCheckoutFlow)
            ),
            raw: ['request_fields' => $fields],
        );
    }

    /**
     * The Redirection zero-code field set (design §9 — the 3-tier builder, sign-LAST). Tier 1
     * synthesizes command/credentials/reference/amount/currency/language/customer_email/
     * return_url; Tier 2 the one-time aps.defaults block; Tier 3 per-charge gatewayOptions
     * shallow-merge in — then the PROTECTED driver-owned keys are re-asserted AFTER the merge
     * so no override wins (command, access_code, merchant_identifier, merchant_reference,
     * amount, currency, return_url, and signature are NEVER overridable; order_description,
     * customer_name, phone_number, customer_ip, payment_option, eci, token_name,
     * merchant_extra…, language ARE). The signature is computed LAST over the final field set.
     *
     * @return array<string, scalar|null>
     */
    private function redirectFields(FlowContext $ctx, string $command, string $merchantReference): array
    {
        $defaults = $this->config->defaults;
        $amount = (string) $this->toMinorUnits($ctx->amount);
        $currency = strtoupper($ctx->amount->currency());
        $email = $this->customerEmail($ctx, $defaults);
        $returnUrl = $this->returnUrl($ctx, $defaults);

        // Tier 1 (synthesized) + Tier 2 (defaults) — empties dropped so the field set and the
        // signature pre-image (which also drops empties) stay consistent by construction.
        $fields = array_filter([
            'command' => $command,
            'access_code' => $this->config->accessCode,
            'merchant_identifier' => $this->config->merchantIdentifier,
            'merchant_reference' => $merchantReference,
            'amount' => $amount,
            'currency' => $currency,
            'language' => $this->config->language,
            'customer_email' => $email,
            'return_url' => $returnUrl,
            'order_description' => $this->stringDefault($defaults, 'order_description'),
            'payment_option' => $this->stringDefault($defaults, 'payment_option'),
        ], static fn (string $v): bool => $v !== '');

        // Tier 3 merge: every gatewayOptions key shallow-replaces its field. A non-scalar
        // override is rejected (APS has no nested fields; it would corrupt the signature).
        foreach ($ctx->gatewayOptions as $key => $value) {
            if ($value !== null && ! is_scalar($value)) {
                throw new GatewayConfigurationException(
                    sprintf('APS gatewayOptions field [%s] must be a scalar — APS has no nested fields.', (string) $key),
                    ['gateway' => 'aps', 'field' => (string) $key, 'operation' => 'redirect_fields'],
                );
            }
            $fields[$key] = $value;
        }

        // PROTECTED driver-owned keys — re-asserted AFTER the merge so no override wins.
        $fields['command'] = $command;
        $fields['access_code'] = $this->config->accessCode;
        $fields['merchant_identifier'] = $this->config->merchantIdentifier;
        $fields['merchant_reference'] = $merchantReference;
        $fields['amount'] = $amount;
        $fields['currency'] = $currency;
        if ($returnUrl !== '') {
            $fields['return_url'] = $returnUrl;
        }
        // The signature is MINTED last — never overridable from gatewayOptions.
        unset($fields['signature']);

        // Drop any field a Tier-3 override blanked, so the POSTed set matches the pre-image.
        $fields = array_filter($fields, static fn (mixed $v): bool => $v !== null && $v !== '');

        // Sign LAST over the FINAL field set (design §5.3 — the sign-last invariant).
        $fields['signature'] = $this->signature->signRequest($fields);

        /** @var array<string, scalar|null> $fields */
        return $fields;
    }

    /**
     * Build a signed maintenance/query body: the shared credentials + language + the op
     * fields, then the REQUEST-phrase signature computed LAST over that exact body (design
     * §5.2, §6). Maintenance ops take NO gatewayOptions (the frozen signatures carry none).
     *
     * @param  array<string, mixed>  $fields  The op-specific fields (incl. command/query_command).
     * @return array<string, mixed>
     */
    private function signedBody(array $fields): array
    {
        $body = array_merge([
            'access_code' => $this->config->accessCode,
            'merchant_identifier' => $this->config->merchantIdentifier,
            'language' => $this->config->language,
        ], $fields);

        $body['signature'] = $this->signature->signRequest($body);

        return $body;
    }

    /**
     * A CHECK_STATUS query (design §6.4) — `query_command` (NOT `command`), keyed by the
     * reference sniff: fort_id is a long numeric (e.g. 149295435400084008); our
     * merchant_reference is a hyphenated UUID. One method serves retrieve(), the capture
     * follow-up, and the capture/refund pre-queries.
     *
     * @return array<string, mixed>
     */
    private function checkStatus(string $reference): array
    {
        $referenceField = ctype_digit($reference)
            ? ['fort_id' => $reference]
            : ['merchant_reference' => $reference];

        return $this->post(
            $this->signedBody(['query_command' => 'CHECK_STATUS'] + $referenceField),
            ['operation' => 'check_status', 'reference' => $reference],
        );
    }

    /**
     * Project a CHECK_STATUS response onto a GatewayResponse for reconciliation (design
     * §6.4). The payment state is transaction_status through ApsStatusMapper, disambiguated
     * for a partial capture by the money fields (04 + captured < authorized → RequiresCapture).
     *
     * @param  array<string, mixed>  $body
     */
    private function projectStatus(array $body, string $fallbackReference): GatewayResponse
    {
        $transactionStatus = $this->scalar($body['transaction_status'] ?? null);
        $currency = strtoupper($this->scalar($body['currency'] ?? null));
        $authorized = $this->intMinor($body['authorized_amount'] ?? null);
        $captured = $this->intMinor($body['captured_amount'] ?? null);
        $refunded = $this->intMinor($body['refunded_amount'] ?? null);

        $reference = $this->scalar($body['fort_id'] ?? null);
        if ($reference === '') {
            $reference = $fallbackReference;
        }

        // A partially-captured hold reports transaction_status 04 (capture success) but
        // captured < authorized → RequiresCapture; retrieve is the full-vs-partial oracle the
        // webhook channel deliberately defers to (§0.4).
        if ($transactionStatus === '04' && $authorized > 0 && $captured < $authorized) {
            $status = PaymentStatus::RequiresCapture;
        } else {
            $status = $this->status->map($transactionStatus, [
                'gateway_reference' => $reference,
                'operation' => 'retrieve',
            ]);
        }

        return new GatewayResponse(
            gatewayReference: $reference,
            status: $status,
            amountAuthorized: $authorized > 0 ? $this->moneyMinor($authorized, $currency) : null,
            amountCaptured: $captured > 0 ? $this->moneyMinor($captured, $currency) : null,
            amountRefunded: $refunded > 0 ? $this->moneyMinor($refunded, $currency) : null,
            raw: $body,
        );
    }

    /**
     * The full-capture remaining [amountString, currency] (design §6.1): a pre-CHECK_STATUS
     * resolves authorized − captured. Falls back to "0" when absent.
     *
     * @return array{0: string, 1: string}
     */
    private function remainingForCapture(string $reference): array
    {
        $query = $this->checkStatus($reference);
        $this->assertSucceeded($query, self::QUERY_SUCCESS, ['operation' => 'capture_pre_query', 'reference' => $reference]);

        $currency = strtoupper($this->scalar($query['currency'] ?? null));
        $remaining = max(0, $this->intMinor($query['authorized_amount'] ?? null) - $this->intMinor($query['captured_amount'] ?? null));

        return [(string) $remaining, $currency];
    }

    /**
     * The full-refund remaining [amountString, currency] (design §6.3): a pre-CHECK_STATUS
     * resolves captured − refunded. Falls back to "0" when absent.
     *
     * @return array{0: string, 1: string}
     */
    private function remainingForRefund(string $reference): array
    {
        $query = $this->checkStatus($reference);
        $this->assertSucceeded($query, self::QUERY_SUCCESS, ['operation' => 'refund_pre_query', 'reference' => $reference]);

        $currency = strtoupper($this->scalar($query['currency'] ?? null));
        $remaining = max(0, $this->intMinor($query['captured_amount'] ?? null) - $this->intMinor($query['refunded_amount'] ?? null));

        return [(string) $remaining, $currency];
    }

    /**
     * merchant_reference ← ctx->idempotencyKey, VALIDATED (design §7): 1–40 chars of
     * [A-Za-z0-9_.-] (the manager mints 36-char UUIDv7s, which fit). A caller-supplied key
     * violating the constraint is a config error naming it — NEVER truncated (truncation would
     * desync the row key, the alternate-reference match, and APS's own de-dup axis).
     */
    private function merchantReference(FlowContext $ctx): string
    {
        $key = $ctx->idempotencyKey;

        if (preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $key) !== 1) {
            throw new GatewayConfigurationException(
                sprintf(
                    'APS merchant_reference (the idempotency key) must be 1–40 characters of [A-Za-z0-9_.-]; got [%s]. '
                    .'It is used verbatim as the correlation axis and is NEVER truncated.',
                    $key,
                ),
                ['gateway' => 'aps', 'operation' => 'merchant_reference'],
            );
        }

        return $key;
    }

    /**
     * customer_email ← ctx->customer?->email ?? defaults.customer_email — APS REQUIRES it, so
     * an unresolvable email is a config fast-fail naming APS_DEFAULT_CUSTOMER_EMAIL (design §9).
     *
     * @param  array<string, mixed>  $defaults
     */
    private function customerEmail(FlowContext $ctx, array $defaults): string
    {
        $customer = $ctx->customer;
        if ($customer !== null && $customer->email !== null && trim($customer->email) !== '') {
            return $customer->email;
        }

        $fallback = $this->stringDefault($defaults, 'customer_email');
        if ($fallback === '') {
            throw new GatewayConfigurationException(
                'APS requires a customer_email and none is resolvable — pass a customer with an email, or set '
                .'APS_DEFAULT_CUSTOMER_EMAIL (payments.gateways.aps.defaults.customer_email).',
                ['gateway' => 'aps', 'operation' => 'customer_email'],
            );
        }

        return $fallback;
    }

    /**
     * return_url ← ctx->returnUrl ?? defaults.return_url ?? '' (design §9). When '' → APS
     * confirms webhook-only; when set it MUST point at a POST-capable endpoint (the stub).
     *
     * @param  array<string, mixed>  $defaults
     */
    private function returnUrl(FlowContext $ctx, array $defaults): string
    {
        if ($ctx->returnUrl !== null && trim($ctx->returnUrl) !== '') {
            return $ctx->returnUrl;
        }

        return $this->stringDefault($defaults, 'return_url');
    }

    /**
     * @param  array<string, mixed>  $defaults
     */
    private function stringDefault(array $defaults, string $key, string $fallback = ''): string
    {
        $value = $defaults[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : $fallback;
    }

    /**
     * §1 fast-fail: the credentials + REQUEST phrase are REQUIRED before any outbound build
     * or call. A missing REQUEST phrase would sign every message with an empty phrase (APS
     * rejects it as 008); missing credentials cannot authenticate. A misconfiguration, caught
     * pre-HTTP. (The empty RESPONSE-phrase guard lives in the parser, fired on the inbound
     * channels — design §5.4.)
     */
    private function assertConfigured(string $operation): void
    {
        $missing = [];
        if ($this->config->accessCode === '') {
            $missing[] = 'APS_ACCESS_CODE';
        }
        if ($this->config->merchantIdentifier === '') {
            $missing[] = 'APS_MERCHANT_IDENTIFIER';
        }
        if ($this->config->shaRequestPhrase === '') {
            $missing[] = 'APS_SHA_REQUEST_PHRASE';
        }

        if ($missing !== []) {
            throw new GatewayConfigurationException(
                sprintf(
                    'APS is not configured for outbound calls — set: %s. APS authenticates PER-MESSAGE (no auth header): '
                    .'the access_code + merchant_identifier ride in every body and the SHA REQUEST phrase signs it.',
                    implode(', ', $missing),
                ),
                ['gateway' => 'aps', 'operation' => $operation, 'missing' => $missing],
            );
        }
    }

    /**
     * §7 fast-fail: a non-enabled currency is a MISCONFIGURATION, not a decline.
     */
    private function assertCurrencyEnabled(string $currency, string $operation): void
    {
        if (! $this->config->allowsCurrency($currency)) {
            throw new GatewayConfigurationException(
                sprintf(
                    'APS is not enabled for currency [%s] — add it to payments.gateways.aps.currencies (it must match '
                    .'your APS account/channel; enabled: %s).',
                    $currency,
                    implode('/', $this->config->currencies),
                ),
                ['gateway' => 'aps', 'currency' => $currency, 'operation' => $operation],
            );
        }
    }

    /**
     * The 200-BODY reality (design §8): APS signals MOST maintenance failures INSIDE an HTTP
     * 200 with a failure response_code, so each op declares its single success 2-digit status
     * and any other value routes the body EXPLICITLY to ApsErrorMapper (never guessing a 200
     * is a success anywhere else).
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $context
     */
    private function assertSucceeded(array $body, string $successStatus, array $context): void
    {
        if ($this->twoDigit($body) !== $successStatus) {
            throw $this->errors->map(200, $body, $context);
        }
    }

    /**
     * A JSON POST to the APS maintenance host → the decoded 2xx body, or the ErrorMapper's
     * package exception on a non-retryable 4xx (transport / 5xx / 429 already became
     * GatewayUnavailableException inside SendsHttpRequests). Posts to the base URL (the full
     * …/FortAPI/paymentApi endpoint) directly.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function post(array $body, array $context): array
    {
        $response = $this->postJson('', $body);

        if (! $response->successful()) {
            throw $this->errors->map($response->status(), $this->body($response), $context);
        }

        return $this->body($response);
    }

    /**
     * The canonical 2-digit status of an APS body: the first 2 chars of a 5-digit
     * response_code, falling back to the `status` field (design §4.4 — response_code prefix
     * wins on disagreement).
     *
     * @param  array<string, mixed>  $body
     */
    private function twoDigit(array $body): string
    {
        $responseCode = $this->scalar($body['response_code'] ?? null);

        if (preg_match('/^\d{5}$/', $responseCode) === 1) {
            return substr($responseCode, 0, 2);
        }

        return $this->scalar($body['status'] ?? null);
    }

    /**
     * The integer minor units of an APS amount field — already a minor-unit integer STRING.
     * Non-numeric / absent → 0.
     */
    private function intMinor(mixed $value): int
    {
        $string = $this->scalar($value);

        return preg_match('/^-?\d+$/', $string) === 1 ? (int) $string : 0;
    }

    private function moneyMinor(int $minor, string $currency): ?Money
    {
        if ($currency === '') {
            return null;
        }

        return Money::ofMinor($minor, $currency);
    }

    /**
     * The decoded JSON body of a response, or [] when the body is not a JSON object.
     *
     * @return array<string, mixed>
     */
    private function body(Response $response): array
    {
        /** @var mixed $json */
        $json = $response->json();

        if (! is_array($json)) {
            return [];
        }

        /** @var array<string, mixed> $json */
        return $json;
    }

    private function scalar(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null || is_array($value)) {
            return '';
        }

        return (string) $value;
    }
}
