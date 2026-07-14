<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tap;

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
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentException;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\AbstractGateway;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The Tap Payments (KNET / mada / GCC cards / Benefit / Apple Pay) driver — the
 * package's SIXTH real gateway and the cleanest additive card PSP so far (design
 * §0). It extends AbstractGateway (so every disclaimed primitive inherits the
 * capability-gated UnsupportedCapability throw for free) and implements
 * SupportsReturnConfirmation (so the browser return lights up the return-URL
 * ingress). The frozen GatewayDriver contract is UNTOUCHED.
 *
 * Posture: pure hosted-checkout + real auth-then-capture + card-3DS +
 * native-idempotency + webhook/return confirmation. Every disclaim is LOUD
 * (supports() honesty + AbstractGateway's gate + a boot-time ConfigValidator
 * failure), never silent.
 *
 * ── Auth (design §1) ─────────────────────────────────────────────────────────
 * ONE Bearer token on every call — `Authorization: Bearer {secret_key}` — attached
 * once in http() via withToken (single-scheme, like Tabby/MyFatoorah, unlike
 * Paymob's two-scheme dance). Environment IS the KEY PREFIX (sk_test_ / sk_live_),
 * NOT a flag, on a SINGLE host either way (https://api.tap.company — Tap has no
 * separate sandbox host). The SAME secret key both authenticates AND signs the
 * webhook `hashstring` (there is deliberately NO separate webhook secret). Every
 * call rides Concerns\SendsHttpRequests (the shared retryable
 * 5xx/429/transport → GatewayUnavailableException split). No SDK — zero new deps.
 *
 * ── Reference model (design §3.1) — single-axis PER FLOW, no re-keying ────────
 * The charge flow keys the row on the charge id `chg_…` end to end; the authorize
 * flow keys it on the authorize id `auth_…` through authorize/capture/void. The row
 * is NEVER re-keyed, so alternateReferences is always [] and capture/void/refund/
 * retrieve receive that one id straight off the row.
 *
 * ── The capture-model wrinkle (design §4, §0.6) ──────────────────────────────
 * There is NO `/capture` endpoint. capture() = create a charge whose `source.id` is
 * the authorize id (`POST /v2/charges`), THEN a REQUIRED follow-up
 * `GET /v2/authorize/{id}` — the cumulative source of truth.
 *
 * ── Capture-cumulative vs refund-increment ASYMMETRY (design §4.2/§4.4) ───────
 * capture() returns the CUMULATIVE captured total (from the authorize follow-up
 * retrieve) because PaymentTransitioner::applyLedger OVERLAYS amountCaptured (SETs,
 * never accumulates) and PaymentManager::capture passes the figure straight through.
 * refund() returns the INCREMENT of THIS call because PaymentManager::refund
 * accumulates cumulatively itself. Do NOT confuse the two.
 */
final class TapGateway extends AbstractGateway implements SupportsReturnConfirmation
{
    public function __construct(
        private readonly TapConfig $config,
        private readonly TapStatusMapper $status,
        private readonly TapErrorMapper $errors,
        private readonly TapWebhookParser $parser,
    ) {}

    public function name(): string
    {
        return 'tap';
    }

    /**
     * The HONEST capability table (design §2). Everything not listed here is false —
     * AbstractGateway's gate then throws UnsupportedCapability for the disclaimed
     * primitives (CreateIntent, and the DEFERRED ManageCustomers/OffSession/
     * SetupIntent vault — §0.1), and ConfigValidator fails a flow at boot if it
     * requires one Tap does not support (e.g. pay_now/payment_intent → CreateIntent;
     * save_card → SetupIntent/OffSession). NativeIdempotency + ThreeDSecure are
     * truthful declarations (a real 24h `reference.idempotent` window and real card
     * 3DS folded into the hosted page); neither has a dedicated primitive to gate.
     */
    public function supports(Capability $capability): bool
    {
        return match ($capability) {
            Capability::HostedCheckout,
            Capability::Authorize,
            Capability::Capture,
            Capability::PartialCapture,
            Capability::Void,
            Capability::Refund,
            Capability::PartialRefund,
            Capability::ThreeDSecure,      // real card 3DS folded into the hosted page (§0.3)
            Capability::NativeIdempotency, // reference.idempotent, 24h window (§0.2, §6)
            Capability::Webhooks => true,
            default => false,
        };
    }

    /**
     * The hosted-checkout initiation primitive (design §4/§7): POST /v2/charges with
     * `source.id: src_all` → a `transaction.url` redirect. A currency the merchant
     * did not enable fails fast as a config error BEFORE any HTTP (design §6). The
     * ledger row is keyed on the charge id `chg_…`; branch on the response BODY
     * status (INITIATED → redirect; a synchronous CAPTURED/AUTHORIZED completes
     * inline; a clean 200 decline is FAILED, no exception).
     */
    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        $this->requireCapability(Capability::HostedCheckout);
        $this->assertCurrencyEnabled($ctx->amount->currency(), 'create_checkout_session');

        $body = $this->post(
            '/v2/charges',
            $this->chargeBody($ctx, $ctx->idempotencyKey),
            ['operation' => 'create_checkout_session', 'reference' => $ctx->idempotencyKey],
        );

        return $this->initiationResponse($ctx, $body, 'create_checkout_session');
    }

    /**
     * Authorize a hold (design §4.1): POST /v2/authorize (the same zero-code payload
     * PLUS the `auto` VOID/CAPTURE timer). Hosted-redirect-first exactly like the
     * charge — the row is keyed on the authorize id `auth_…`; the common card path
     * returns INITIATED + transaction.url (row stays Created; the AUTHORIZED
     * webhook/return then lands RequiresCapture), while a saved-source/no-3DS auth
     * that completes inline returns AUTHORIZED → RequiresCapture synchronously.
     */
    public function authorize(FlowContext $ctx): GatewayResponse
    {
        $this->requireCapability(Capability::Authorize);
        $this->assertCurrencyEnabled($ctx->amount->currency(), 'authorize');

        $body = $this->post(
            '/v2/authorize',
            $this->authorizeBody($ctx, $ctx->idempotencyKey),
            ['operation' => 'authorize', 'reference' => $ctx->idempotencyKey],
        );

        return $this->initiationResponse($ctx, $body, 'authorize');
    }

    /**
     * Capture a held authorization (design §4.2). There is NO `/capture` endpoint —
     * capture = create a charge whose `source.id` is the authorize id
     * (POST /v2/charges) THEN a REQUIRED follow-up GET /v2/authorize/{id}. The
     * follow-up is not optional: the capture charge alone cannot say whether the hold
     * is now fully or partially captured, and PaymentTransitioner::applyLedger
     * OVERLAYS amountCaptured, so the driver MUST return the CUMULATIVE captured
     * total (Σ from the authorize retrieve), never the increment (the Tabby
     * asymmetry). $amount null (full) → the remaining is resolved from a pre-retrieve;
     * the derived reference uses the stable 'full' component so a retry is idempotent.
     *
     * @param  string  $gatewayReference  the authorize id `auth_…` (UNCHANGED — never re-keys)
     */
    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        $this->requireCapability(Capability::Capture);

        if ($amount !== null) {
            $amountString = $this->toMajorUnits($amount);
            $currency = $amount->currency();
        } else {
            [$amountString, $currency] = $this->remainingCaptureAmount($gatewayReference);
        }

        $captureCharge = $this->post(
            '/v2/charges',
            array_filter([
                'source' => ['id' => $gatewayReference],
                'amount' => $amountString,
                'currency' => $currency !== '' ? $currency : null,
                // Driver-DERIVED idempotency key (design §6) — the frozen signature
                // carries no caller key; 'full' keeps a null-amount retry stable.
                'reference' => ['idempotent' => $this->derivedReference('capture', $gatewayReference, $amount)],
            ], static fn (mixed $v): bool => $v !== null),
            ['operation' => 'capture', 'reference' => $gatewayReference],
        );

        // The REQUIRED follow-up — the SOLE truth source for the cumulative captured
        // total AND the CAPTURED-vs-still-AUTHORIZED outcome (design §4.2).
        $authorize = $this->getDecoded(
            '/v2/authorize/'.rawurlencode($gatewayReference),
            $gatewayReference,
            'capture',
        );

        $status = $this->status->fromObject($authorize, [
            'gateway_reference' => $gatewayReference,
            'operation' => 'capture',
        ]);

        $authCurrency = strtoupper($this->scalar($authorize['currency'] ?? ''));
        if ($authCurrency === '') {
            $authCurrency = $currency;
        }

        $capturedMinor = $this->cumulativeCaptured($authorize, $authCurrency);
        if ($capturedMinor === 0) {
            // Single-capture common case (OPEN DECISION 1): cumulative == this
            // capture's own amount when the authorize retrieve lists no breakdown.
            $capturedMinor = $this->minorFromString($amountString, $authCurrency);
        }

        $raw = $authorize;
        $raw['capture'] = $captureCharge;

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: $status,
            amountCaptured: $this->moneyMinor($capturedMinor, $authCurrency),
            raw: $raw,
        );
    }

    /**
     * Release an un-captured authorization (design §4.3): POST /v2/authorize/{id}/void
     * (no request body; path param). A successful 2xx released the hold → Canceled
     * (requires_capture → canceled is legal). void() targets an AUTHORIZE object only
     * — a captured charge is reversed via refund(), not void(). A `1115 Authorize not
     * found` → TapErrorMapper → PaymentDeclinedException (void_authorize_not_found).
     *
     * @param  string  $gatewayReference  the authorize id `auth_…`
     */
    public function void(string $gatewayReference): GatewayResponse
    {
        $this->requireCapability(Capability::Void);

        $body = $this->post(
            '/v2/authorize/'.rawurlencode($gatewayReference).'/void',
            [],
            ['operation' => 'void', 'reference' => $gatewayReference],
        );

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Canceled,
            raw: $body,
        );
    }

    /**
     * Refund a captured charge (design §4.4): POST /v2/refunds. On the charge flow
     * `$gatewayReference` IS the `chg_` → `charge_id` directly; on the authorize flow
     * it is `auth_` → the driver resolves the captured child `chg_` from
     * GET /v2/authorize/{id} first. Returns the INCREMENT of THIS call (contrast
     * capture()'s CUMULATIVE) — PaymentManager::refund accumulates cumulatively itself
     * and refundStatusFor re-derives Refunded vs PartiallyRefunded from the ledger.
     * gatewayReference on the response is the INPUT reference (the row key never
     * changes) — the `re_` id rides in raw.
     */
    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        $this->requireCapability(Capability::Refund);

        $chargeId = $this->resolveChargeId($gatewayReference);

        if ($amount !== null) {
            $amountString = $this->toMajorUnits($amount);
            $currency = $amount->currency();
            $increment = $amount;
        } else {
            [$amountString, $currency] = $this->remainingRefundAmount($chargeId);
            $increment = $this->money($amountString, $currency);
        }

        $refundResponse = $this->post(
            '/v2/refunds',
            array_filter([
                'charge_id' => $chargeId,
                'amount' => $amountString,
                'currency' => $currency !== '' ? $currency : null,
                // Tap enum: duplicate | fraudulent | requested_by_customer.
                'reason' => $reason ?? 'requested_by_customer',
                'reference' => ['idempotent' => $this->derivedReference('refund', $gatewayReference, $amount)],
            ], static fn (mixed $v): bool => $v !== null),
            ['operation' => 'refund', 'reference' => $gatewayReference],
        );

        return new GatewayResponse(
            // The INPUT reference — the row key never changes (design §3.1, §4.4).
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Refunded,
            amountRefunded: $increment,
            raw: $refundResponse,
        );
    }

    /**
     * The reconciliation primitive (design §4.5): prefix-branch
     * GET /v2/authorize/{id} (auth_…) or GET /v2/charges/{id} (else). The shared
     * projection used by capture/void/return. Tap 4xx (bad id) → TapErrorMapper →
     * GatewayConfigurationException. Not capability-gated (mandatory).
     */
    public function retrieve(string $gatewayReference): GatewayResponse
    {
        $object = $this->getDecoded($this->objectPath($gatewayReference), $gatewayReference, 'retrieve');

        return $this->projectObject($object, $gatewayReference);
    }

    /**
     * Verify + normalize a Tap webhook delivery — delegated to the shared parser
     * (the TabbyGateway shape, design §3.4). Stays ?NormalizedEvent: an INITIATED
     * delivery is 200-ignored (null); a bad/absent `hashstring` (or an empty
     * configured secret) throws WebhookSignatureException → ingress 400.
     *
     * @param  array<string, mixed>  $headers
     */
    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        $event = $this->parser->fromWebhook($payload, $headers);

        if ($event !== null) {
            // Layer-2 corroboration for a refund webhook (the Paymob corroborateChildParent
            // analogue). Runs PRE-transaction (WebhookController parses before the ingest
            // DB::transaction), so the outbound read holds no lock/dedupe slot.
            $this->corroborateRefundCharge($event);
        }

        return $event;
    }

    /**
     * Corroborate a refund webhook's UNSIGNED `charge_id` against Tap's authoritative refund
     * record. Tap's `hashstring` covers the refund object's OWN id (x_id, the re_…) but NOT
     * its `charge_id`, and the parser re-keys the canonical reference to that unsigned
     * `charge_id` and forces Refunded — so a genuinely-signed refund webhook (captured via a
     * log/proxy/intermediary, WITHOUT the secret) could be re-pointed at an UNRELATED victim
     * charge to flip it to Refunded. Because the refund id IS signed, fetch the authoritative
     * refund by it (GET /v2/refunds/{re_id}) and assert its authoritative `charge_id` equals
     * the delivered one. A mismatch is a rejection (WebhookSignatureException → ingress 400,
     * state untouched); a transport/5xx failure propagates as GatewayUnavailableException (Tap
     * redelivers); a Tap 4xx (unknown refund id — a forged id) is likewise a signature-class
     * failure. Non-refund webhooks (no `charge_id`) return immediately — zero extra cost on the
     * hot charge/authorize path; refund webhooks are rare, so the one inquiry is cheap.
     */
    private function corroborateRefundCharge(NormalizedEvent $event): void
    {
        $deliveredChargeId = $this->scalar($event->raw['charge_id'] ?? null);
        if ($deliveredChargeId === '') {
            return; // a normal charge/authorize webhook — nothing to corroborate
        }

        // The refund's OWN id is x_id — SIGNED (verified in the parser) — so it is safe to
        // fetch by.
        $refundId = $this->scalar($event->raw['id'] ?? null);

        try {
            $authoritative = $this->getDecoded('/v2/refunds/'.rawurlencode($refundId), $refundId, 'webhook_corroboration');
        } catch (GatewayUnavailableException $e) {
            throw $e; // transport / 5xx — Tap redelivers
        } catch (PaymentException $e) {
            // Not found / invalid refund id: a forged id must never 200 → ingress 400.
            throw WebhookSignatureException::for('tap', 'refund_corroboration_failed', [], $e);
        }

        $authoritativeChargeId = $this->scalar($authoritative['charge_id'] ?? null);

        if ($authoritativeChargeId === '' || $authoritativeChargeId !== $deliveredChargeId) {
            Log::warning('payments.webhook.tap_refund_charge_mismatch', [
                'gateway' => 'tap',
                'refund_id' => $refundId,
                'delivered_charge_id' => $deliveredChargeId,
                'authoritative_charge_id' => $authoritativeChargeId,
            ]);

            throw WebhookSignatureException::for('tap', 'refund_charge_mismatch');
        }
    }

    /**
     * Confirm a payment from the browser return (design §3.6) — RETRIEVE-BASED, with
     * the gateway-side id ON the return query (the MyFatoorah/Tamara posture), so
     * there is NO PaymentRepository coupling. Tap appends `tap_id` (= the `chg_…` or
     * `auth_…`) to the redirect URL; the driver retrieves it directly and normalizes
     * via the SAME parser owner as the webhook → the return collapses onto the
     * webhook's dedupe slot.
     *
     *   - no `tap_id` (case-insensitive) → null (unconfirmable → ingress 200-ignore);
     *   - prefix-branch GET /v2/authorize/{id} (auth_) or GET /v2/charges/{id} (else);
     *   - transport / 5xx → GatewayUnavailableException propagates (return ingress
     *     500s; the webhook remains authoritative);
     *   - a Tap 4xx "not found" → WebhookSignatureException (a forged id must not 200
     *     → ingress 400).
     *
     * No `hashstring` is required on this channel — the server-side retrieve IS the
     * integrity signal (the SupportsReturnConfirmation contract sanctions this).
     * Degrades to webhook-authoritative automatically when `tap_id` is absent.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function parseReturn(array $query, array $headers): ?NormalizedEvent
    {
        $tapId = $this->tapIdFrom($query);
        if ($tapId === '') {
            return null;
        }

        try {
            $object = $this->getDecoded($this->objectPath($tapId), $tapId, 'return');
        } catch (GatewayUnavailableException $e) {
            // Transport / 5xx — the webhook remains authoritative; let it propagate.
            throw $e;
        } catch (PaymentException $e) {
            // Not found / invalid id: an unconfirmable (or forged) id must never 200 —
            // surface it as a signature-class failure (ingress 400).
            throw WebhookSignatureException::for('tap', 'unconfirmable_return', [], $e);
        }

        return $this->parser->fromRetrieve($object);
    }

    /**
     * base URL + single-scheme Bearer auth + optional hosted-page language + timeout
     * (design §1). Tap is one auth scheme for every call, so the token is attached
     * here once (the Tabby/MyFatoorah shape). Every call still rides SendsHttpRequests.
     */
    protected function http(): PendingRequest
    {
        $request = Http::asJson()
            ->acceptJson()
            ->baseUrl($this->config->baseUrl)
            ->withToken($this->config->secretKey)
            ->timeout($this->config->timeout);

        return $this->config->langCode !== ''
            ? $request->withHeaders(['lang_code' => $this->config->langCode])
            : $request;
    }

    /**
     * Branch the create-response of a charge/authorize onto a GatewayResponse
     * (design §4.1): INITIATED → Created + a transaction.url redirect; a synchronous
     * CAPTURED → Succeeded; AUTHORIZED → RequiresCapture; a clean 200 decline
     * (FAILED/DECLINED) → Failed with no action. The row is keyed on the object id
     * (chg_ / auth_).
     *
     * @param  array<string, mixed>  $body
     */
    private function initiationResponse(FlowContext $ctx, array $body, string $operation): GatewayResponse
    {
        $reference = $this->scalar($body['id'] ?? null);
        $createStatus = $this->status->fromCreateResponse($this->scalar($body['status'] ?? ''), [
            'gateway_reference' => $reference,
            'operation' => $operation,
        ]);

        $transactionUrl = $this->transactionUrl($body);

        // The common card path: hosted page issued, redirect the customer. Tap
        // auto-appends `tap_id` to the redirect URL for the browser return.
        if ($createStatus === PaymentStatus::Created && $transactionUrl !== '') {
            return new GatewayResponse(
                gatewayReference: $reference,
                status: PaymentStatus::Created,
                action: new RedirectAction(url: $transactionUrl, method: 'GET', type: ActionType::Redirect),
                raw: $body,
            );
        }

        // A synchronous CAPTURED / AUTHORIZED inline completion, or a clean decline.
        return new GatewayResponse(
            gatewayReference: $reference,
            status: $createStatus,
            amountAuthorized: $createStatus === PaymentStatus::RequiresCapture ? $ctx->amount : null,
            amountCaptured: $createStatus === PaymentStatus::Succeeded ? $ctx->amount : null,
            raw: $body,
        );
    }

    /**
     * Project a retrieved charge/authorize object onto a GatewayResponse for
     * reconciliation (design §4.5). Keyed on the object id (fallback to the query
     * reference).
     *
     * @param  array<string, mixed>  $object
     */
    private function projectObject(array $object, string $fallbackReference): GatewayResponse
    {
        $reference = $this->scalar($object['id'] ?? null);
        if ($reference === '') {
            $reference = $fallbackReference;
        }

        $status = $this->status->fromObject($object, [
            'gateway_reference' => $reference,
            'operation' => 'retrieve',
        ]);

        $currency = strtoupper($this->scalar($object['currency'] ?? ''));
        $amount = $this->scalar($object['amount'] ?? null);

        return new GatewayResponse(
            gatewayReference: $reference,
            status: $status,
            amountAuthorized: $status === PaymentStatus::RequiresCapture ? $this->money($amount, $currency) : null,
            amountCaptured: $status === PaymentStatus::Succeeded ? $this->money($amount, $currency) : null,
            raw: $object,
        );
    }

    /**
     * The /v2/charges (or /v2/authorize) zero-code request body (design §7 — the
     * 3-tier zero-code builder). Tier 1 synthesizes customer/source/redirect/post;
     * Tier 2 the one-time tap.defaults block fills the placeholders; Tier 3
     * per-charge gatewayOptions.
     *
     * Merge-site ruling (design §7): every gatewayOptions key shallow-replaces its
     * synthesized top-level field, then the PROTECTED driver-owned keys are
     * re-asserted AFTER the merge — `amount`, `currency`, `reference.idempotent`,
     * `redirect.url`, `post.url` are NEVER overridable; `source`, `customer`,
     * `threeDSecure`, `description`, `metadata`, `auto` (authorize) ARE.
     *
     * @param  array<string, mixed>  $extra  authorize-only extra fields (the `auto` timer).
     * @return array<string, mixed>
     */
    private function buildBody(FlowContext $ctx, string $idempotencyKey, array $extra): array
    {
        $defaults = $this->config->defaults;
        // Decimal MAJOR-unit STRING ("3.000" KWD, "2.00" SAR) — never a float, never
        // minor units (design §6). Tap's create minimum is 0.100.
        $amount = $this->toMajorUnits($ctx->amount);
        $currency = $ctx->amount->currency();

        $body = array_filter([
            'amount' => $amount,
            'currency' => $currency,
            'threeDSecure' => $this->threeDSecure($defaults),
            'customer' => $this->customer($ctx, $defaults),
            'source' => ['id' => $this->sourceId($defaults)],
            'redirect' => $ctx->returnUrl !== null ? ['url' => $ctx->returnUrl] : null,
            'post' => ['url' => $this->postUrl($defaults)],
            'reference' => $this->reference($idempotencyKey),
            'description' => $this->stringDefault($defaults, 'description', 'Order payment'),
            'metadata' => is_array($defaults['metadata'] ?? null) ? $defaults['metadata'] : null,
            'merchant' => $this->config->merchantId !== '' ? ['id' => $this->config->merchantId] : null,
        ], static fn (mixed $v): bool => $v !== null && $v !== []);

        // authorize-only extras (the `auto` VOID/CAPTURE timer) join the base body
        // BEFORE the merge so a gatewayOptions override can replace them.
        foreach ($extra as $key => $value) {
            $body[$key] = $value;
        }

        // Tier 3 merge: every gatewayOptions key shallow-replaces its top-level field.
        foreach ($ctx->gatewayOptions as $key => $value) {
            $body[$key] = $value;
        }

        // PROTECTED driver-owned keys — re-asserted AFTER the merge so no override
        // wins: amount/currency (money), reference.idempotent (the 24h window),
        // redirect.url + post.url (the confirmation channels).
        $body['amount'] = $amount;
        $body['currency'] = $currency;

        $reference = is_array($body['reference'] ?? null) ? $body['reference'] : [];
        if ($idempotencyKey !== '') {
            $reference['idempotent'] = $idempotencyKey;
        }
        if ($reference !== []) {
            $body['reference'] = $reference;
        }

        if ($ctx->returnUrl !== null) {
            $redirect = is_array($body['redirect'] ?? null) ? $body['redirect'] : [];
            $redirect['url'] = $ctx->returnUrl;
            $body['redirect'] = $redirect;
        }

        $postUrl = $this->postUrl($defaults);
        if ($postUrl !== '') {
            $post = is_array($body['post'] ?? null) ? $body['post'] : [];
            $post['url'] = $postUrl;
            $body['post'] = $post;
        }

        return $body;
    }

    /**
     * @return array<string, mixed>
     */
    private function chargeBody(FlowContext $ctx, string $idempotencyKey): array
    {
        return $this->buildBody($ctx, $idempotencyKey, []);
    }

    /**
     * @return array<string, mixed>
     */
    private function authorizeBody(FlowContext $ctx, string $idempotencyKey): array
    {
        return $this->buildBody($ctx, $idempotencyKey, ['auto' => $this->autoObject()]);
    }

    /**
     * The synthesized Tap customer (design §7 Tier 1): first/last name split from
     * customer.name (fallback 'Customer'), email ← customer.email ?? defaults, phone
     * ← defaults (FlowContext carries no phone).
     *
     * @param  array<string, mixed>  $defaults
     * @return array<string, mixed>
     */
    private function customer(FlowContext $ctx, array $defaults): array
    {
        [$first, $last] = $this->splitName($ctx->customer?->name);

        $customer = [
            'first_name' => $first,
            'last_name' => $last,
        ];

        $email = $this->customerEmail($ctx, $defaults);
        if ($email !== '') {
            $customer['email'] = $email;
        }

        $phone = $this->customerPhone($defaults);
        if ($phone !== []) {
            $customer['phone'] = $phone;
        }

        return $customer;
    }

    /**
     * Split a full name into [first, last] with a neutral placeholder (the Paymob
     * splitName + MyFatoorah 'Customer' precedent). '' / null → ['Customer', ''].
     *
     * @return array{0: string, 1: string}
     */
    private function splitName(?string $name): array
    {
        $name = trim((string) $name);
        if ($name === '') {
            return ['Customer', ''];
        }

        $parts = preg_split('/\s+/', $name) ?: [];
        $first = (string) ($parts[0] ?? 'Customer');
        $last = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : '';

        return [$first, $last];
    }

    /**
     * customer.email ← customer.email ?? defaults.customer_email (design §7).
     *
     * @param  array<string, mixed>  $defaults
     */
    private function customerEmail(FlowContext $ctx, array $defaults): string
    {
        $customer = $ctx->customer;
        if ($customer !== null && $customer->email !== null && $customer->email !== '') {
            return $customer->email;
        }

        return $this->stringDefault($defaults, 'customer_email');
    }

    /**
     * customer.phone ← defaults.customer_phone ({country_code, number}); FlowContext
     * carries no phone. [] when absent.
     *
     * @param  array<string, mixed>  $defaults
     * @return array<string, mixed>
     */
    private function customerPhone(array $defaults): array
    {
        $phone = $defaults['customer_phone'] ?? null;

        return is_array($phone) ? $phone : [];
    }

    /**
     * reference.{transaction,order,idempotent} ← idempotencyKey (design §6/§7). Empty
     * key attaches nothing (the ForwardsIdempotency philosophy).
     *
     * @return array<string, string>
     */
    private function reference(string $idempotencyKey): array
    {
        if ($idempotencyKey === '') {
            return [];
        }

        return [
            'transaction' => $idempotencyKey,
            'order' => $idempotencyKey,
            'idempotent' => $idempotencyKey,
        ];
    }

    /**
     * The authorize-flow `auto` VOID/CAPTURE timer (design §4.1/§7): defaults.auto ??
     * {type: VOID, time: 168h}.
     *
     * @return array<string, mixed>
     */
    private function autoObject(): array
    {
        $auto = $this->config->defaults['auto'] ?? null;

        return is_array($auto) ? $auto : ['type' => 'VOID', 'time' => 168];
    }

    /**
     * @param  array<string, mixed>  $defaults
     */
    private function threeDSecure(array $defaults): bool
    {
        $value = $defaults['three_d_secure'] ?? null;

        return $value === null ? true : (bool) $value;
    }

    /**
     * @param  array<string, mixed>  $defaults
     */
    private function sourceId(array $defaults): string
    {
        return $this->stringDefault($defaults, 'source_id', 'src_all');
    }

    /**
     * post.url ← defaults.post_url ?? url({webhooks.prefix}/tap) (design §7 — the
     * Tamara notification-url precedent).
     *
     * @param  array<string, mixed>  $defaults
     */
    private function postUrl(array $defaults): string
    {
        $configured = $defaults['post_url'] ?? null;
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $prefix = trim((string) config('payments.webhooks.prefix', 'payments/webhook'), '/');

        return url($prefix.'/tap');
    }

    /**
     * @param  array<string, mixed>  $defaults
     */
    private function stringDefault(array $defaults, string $key, string $fallback = ''): string
    {
        $value = $defaults[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : $fallback;
    }

    /**
     * Resolve the child `chg_` to refund (design §4.4): a `chg_` reference IS the
     * charge; an `auth_` reference resolves the captured child charge from a
     * GET /v2/authorize/{id} (OPEN DECISION 1). Falls back to the input reference
     * when no child is surfaced (single-capture common case).
     */
    private function resolveChargeId(string $gatewayReference): string
    {
        if (! str_starts_with($gatewayReference, 'auth_')) {
            return $gatewayReference;
        }

        $authorize = $this->getDecoded(
            '/v2/authorize/'.rawurlencode($gatewayReference),
            $gatewayReference,
            'refund',
        );

        $childId = $this->childChargeId($authorize);

        return $childId !== '' ? $childId : $gatewayReference;
    }

    /**
     * The captured child charge id from an authorize retrieve — the capture charge's
     * own id under a transactions[]/charges[] list. '' when none is surfaced.
     *
     * @param  array<string, mixed>  $authorize
     */
    private function childChargeId(array $authorize): string
    {
        foreach (['transactions', 'charges'] as $key) {
            $list = $authorize[$key] ?? null;
            if (! is_array($list)) {
                continue;
            }

            foreach ($list as $entry) {
                if (is_array($entry)) {
                    $id = $this->scalar($entry['id'] ?? null);
                    if ($id !== '') {
                        return $id;
                    }
                }
            }
        }

        return '';
    }

    /**
     * The full-capture remaining [amountString, currency] (design §4.2): one
     * pre-retrieve of the authorize resolves amount − Σ captured; falls back to the
     * full authorized amount.
     *
     * @return array{0: string, 1: string}
     */
    private function remainingCaptureAmount(string $gatewayReference): array
    {
        $authorize = $this->getDecoded(
            '/v2/authorize/'.rawurlencode($gatewayReference),
            $gatewayReference,
            'capture',
        );

        $currency = strtoupper($this->scalar($authorize['currency'] ?? ''));
        $total = $this->scalar($authorize['amount'] ?? null);

        if ($currency === '' || $total === '') {
            return [$total !== '' ? $total : '0', $currency];
        }

        $capturedMinor = $this->cumulativeCaptured($authorize, $currency);

        try {
            return [Money::of($total, $currency)->minus(Money::ofMinor($capturedMinor, $currency))->amount(), $currency];
        } catch (\Throwable) {
            return [$total, $currency];
        }
    }

    /**
     * The full-refund remaining [amountString, currency] (design §4.4): one retrieve
     * of the charge resolves its amount as the exact decimal string.
     *
     * @return array{0: string, 1: string}
     */
    private function remainingRefundAmount(string $chargeId): array
    {
        $charge = $this->getDecoded('/v2/charges/'.rawurlencode($chargeId), $chargeId, 'refund');

        $currency = strtoupper($this->scalar($charge['currency'] ?? ''));
        $amount = $this->scalar($charge['amount'] ?? null);

        return [$amount !== '' ? $amount : '0', $currency];
    }

    /**
     * The CUMULATIVE captured minor units from an authorize retrieve (design §4.2,
     * OPEN DECISION 1): a first-class `captured_amount`, else Σ of the child
     * transactions[]/charges[] amounts. 0 when neither is surfaced (the caller then
     * falls back to this capture's own amount).
     *
     * @param  array<string, mixed>  $authorize
     */
    private function cumulativeCaptured(array $authorize, string $currency): int
    {
        if ($currency === '') {
            return 0;
        }

        $firstClass = $authorize['captured_amount'] ?? $authorize['captured'] ?? null;
        if (is_scalar($firstClass)) {
            $minor = $this->minorFromString((string) $firstClass, $currency);
            if ($minor > 0) {
                return $minor;
            }
        }

        foreach (['transactions', 'charges'] as $key) {
            $list = $authorize[$key] ?? null;
            if (! is_array($list)) {
                continue;
            }

            $sum = 0;
            foreach ($list as $entry) {
                if (is_array($entry) && isset($entry['amount'])) {
                    $sum += $this->minorFromString($this->scalar($entry['amount']), $currency);
                }
            }

            if ($sum > 0) {
                return $sum;
            }
        }

        return 0;
    }

    /**
     * Derive a deterministic reference.idempotent for a capture/refund (design §6) —
     * the frozen signatures carry no caller key. $amountComponent = the amount's
     * minor units, or 'full' for a null (full) op so a retry stays stable even after
     * a lost-response success. Retry of the same logical op → identical key → Tap's
     * 24h window dedups. (Documented edge: two INTENTIONALLY-distinct partial ops of
     * the IDENTICAL amount collide; the escape is a different amount or one combined
     * op.) `reason` is EXCLUDED (free text).
     */
    private function derivedReference(string $operation, string $gatewayReference, ?Money $amount): string
    {
        $amountComponent = $amount?->minorUnits() ?? 'full';

        return 'gp_'.substr(hash('sha256', $operation.':'.$gatewayReference.':'.$amountComponent), 0, 40);
    }

    /**
     * The retrieve path for a reference — prefix-branch auth_ vs chg_ (design §4.5).
     */
    private function objectPath(string $reference): string
    {
        return str_starts_with($reference, 'auth_')
            ? '/v2/authorize/'.rawurlencode($reference)
            : '/v2/charges/'.rawurlencode($reference);
    }

    /**
     * Read `tap_id` from the return query CASE-INSENSITIVELY (design §3.6). '' when
     * absent/non-scalar.
     *
     * @param  array<string, mixed>  $query
     */
    private function tapIdFrom(array $query): string
    {
        foreach ($query as $key => $value) {
            if (strtolower((string) $key) === 'tap_id') {
                return is_scalar($value) ? (string) $value : '';
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function transactionUrl(array $body): string
    {
        $transaction = is_array($body['transaction'] ?? null) ? $body['transaction'] : [];

        return $this->scalar($transaction['url'] ?? null);
    }

    /**
     * §6 fast-fail: a non-enabled currency is a MISCONFIGURATION, not a decline.
     */
    private function assertCurrencyEnabled(string $currency, string $operation): void
    {
        if (! $this->config->allowsCurrency($currency)) {
            throw new GatewayConfigurationException(
                sprintf(
                    'Tap is not enabled for currency [%s] — add it to payments.gateways.tap.currencies (documented enum: %s).',
                    $currency,
                    implode('/', $this->config->currencies),
                ),
                ['gateway' => 'tap', 'currency' => $currency, 'operation' => $operation],
            );
        }
    }

    /**
     * A Bearer POST → the decoded 2xx body, or the ErrorMapper's package exception on
     * a non-retryable 4xx (transport / 5xx / 429 already became
     * GatewayUnavailableException inside SendsHttpRequests).
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function post(string $url, array $body, array $context): array
    {
        $response = $this->postJson($url, $body);

        if (! $response->successful()) {
            throw $this->errors->map($response->status(), $this->body($response), $context);
        }

        return $this->body($response);
    }

    /**
     * A Bearer GET → the decoded 2xx body, or the ErrorMapper's package exception on
     * a non-retryable 4xx.
     *
     * @return array<string, mixed>
     */
    private function getDecoded(string $url, string $reference, string $operation): array
    {
        $response = $this->get($url);

        if (! $response->successful()) {
            throw $this->errors->map(
                $response->status(),
                $this->body($response),
                ['operation' => $operation, 'reference' => $reference],
            );
        }

        return $this->body($response);
    }

    /**
     * The integer minor units of a decimal amount STRING via brick/money. '' / over-
     * precise → 0.
     */
    private function minorFromString(string $amount, string $currency): int
    {
        if ($amount === '' || $currency === '') {
            return 0;
        }

        try {
            return Money::of($amount, $currency)->minorUnits();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Money::of a decimal MAJOR-unit string, guarding a benign precision quirk → null
     * (reconcile then supplies truth). '' amount/currency → null.
     */
    private function money(string $amount, string $currency): ?Money
    {
        if ($amount === '' || $currency === '') {
            return null;
        }

        try {
            return Money::of($amount, $currency);
        } catch (\Throwable) {
            return null;
        }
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
