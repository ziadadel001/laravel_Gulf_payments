<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\PayTabs;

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
use Illuminate\Support\Str;

/**
 * The PayTabs (mada / cards / KNET / GCC + MENA — KSA / UAE / Egypt / Oman / Jordan /
 * Global) driver — the package's SEVENTH real gateway and the RICHEST regional PSP so
 * far (design §0): real hosted checkout AND a real dedicated auth → capture (partial) →
 * void → refund primitive family, all on ONE endpoint (POST {region}/payment/request)
 * with a switching `tran_type`. So BOTH the hosted_checkout flow AND the
 * authorize_capture flow light up CONFIG-ONLY. It extends AbstractGateway (so every
 * disclaimed primitive inherits the capability-gated UnsupportedCapability throw for
 * free) and implements SupportsReturnConfirmation (so the browser return lights up the
 * return-URL ingress). The frozen GatewayDriver contract is UNTOUCHED.
 *
 * ── Auth (design §1) — RAW server key, NOT Bearer ─────────────────────────────
 * The Server Key goes RAW in the `authorization` header (`authorization: SJ…DZ`, NO
 * `Bearer ` prefix), attached once in http() via withHeaders() — NEVER withToken()
 * (which would prefix `Bearer `). `profile_id` is a BODY field on every call. The
 * Server Key is TRIPLE-DUTY: the REST auth header AND the HMAC secret for BOTH
 * signature schemes (§5). There is deliberately NO separate webhook secret. Every call
 * rides Concerns\SendsHttpRequests (the shared retryable 5xx/429/transport →
 * GatewayUnavailableException split). No SDK — zero new deps.
 *
 * ── The region base URL is REQUIRED — no silent default (design §1) ───────────
 * PayTabs has no single global host and the profile_id + Server Key are SCOPED to a
 * region, so defaulting ANY host would silently pair most merchants' keys with the
 * wrong region. assertConfigured() fail-fasts pre-HTTP (listing the four documented
 * region hosts) when base_url is empty.
 *
 * ── Reference model (design §3.1) — single-axis tran_ref, no re-keying ────────
 * The ledger row is keyed on the originating transaction's tran_ref (the sale's on
 * hosted checkout, the auth's on the authorize flow) and NEVER re-keyed — so
 * alternateReferences is always [] and capture/void/refund/retrieve receive that one
 * id straight off the row. Follow-up ops mint a CHILD tran_ref that rides in `raw` only.
 *
 * ── Capture-cumulative vs refund-increment ASYMMETRY (design §4.2/§4.4) ───────
 * capture() returns the CUMULATIVE captured total (from the REQUIRED follow-up
 * POST /payment/query) because PaymentTransitioner::applyLedger OVERLAYS amountCaptured
 * (SETs, never accumulates) and PaymentManager::capture passes the figure straight
 * through. refund() returns the INCREMENT of THIS call because PaymentManager::refund
 * accumulates cumulatively itself. Do NOT confuse the two.
 */
final class PayTabsGateway extends AbstractGateway implements SupportsReturnConfirmation
{
    public function __construct(
        private readonly PayTabsConfig $config,
        private readonly PayTabsStatusMapper $status,
        private readonly PayTabsErrorMapper $errors,
        private readonly PayTabsWebhookParser $parser,
    ) {}

    public function name(): string
    {
        return 'paytabs';
    }

    /**
     * The HONEST capability table (design §2). Everything not listed here is false —
     * AbstractGateway's gate then throws UnsupportedCapability for the disclaimed
     * primitives (CreateIntent, and the DISCLAIMED ManageCustomers/OffSession/
     * SetupIntent/NativeIdempotency), and ConfigValidator fails a flow at boot if it
     * requires one PayTabs does not support (e.g. pay_now/payment_intent → CreateIntent;
     * save_card → SetupIntent/OffSession). ThreeDSecure is a truthful declaration (real
     * card 3DS/OTP folded into the hosted page); it has no dedicated primitive to gate.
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
            Capability::ThreeDSecure,   // real card 3DS/OTP folded into the hosted page (§0.3)
            Capability::Webhooks => true,
            default => false,
        };
    }

    /**
     * The hosted-checkout initiation primitive (design §4.1/§7): POST /payment/request
     * with tran_type:'sale' → a redirect_url. A currency the merchant did not enable
     * fails fast as a config error BEFORE any HTTP (§6); a missing region base_url fails
     * fast too (§1). The ledger row is keyed on the response tran_ref.
     */
    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        $this->requireCapability(Capability::HostedCheckout);
        $this->assertConfigured('create_checkout_session');
        $this->assertCurrencyEnabled($ctx->amount->currency(), 'create_checkout_session');

        $body = $this->post(
            '/payment/request',
            $this->requestBody($ctx, 'sale'),
            ['operation' => 'create_checkout_session', 'reference' => $ctx->idempotencyKey],
        );

        return $this->initiationResponse($body, 'create_checkout_session');
    }

    /**
     * Authorize a hold (design §4.1): POST /payment/request with tran_type:'auth' (the
     * ENGAGING type — returns a redirect_url like the sale; the hold lasts 7–14 days).
     * Hosted-redirect-first exactly like the sale; the A-status auth confirmation then
     * lands RequiresCapture (§3.7). The row is keyed on the response tran_ref.
     */
    public function authorize(FlowContext $ctx): GatewayResponse
    {
        $this->requireCapability(Capability::Authorize);
        $this->assertConfigured('authorize');
        $this->assertCurrencyEnabled($ctx->amount->currency(), 'authorize');

        $body = $this->post(
            '/payment/request',
            $this->requestBody($ctx, 'auth'),
            ['operation' => 'authorize', 'reference' => $ctx->idempotencyKey],
        );

        return $this->initiationResponse($body, 'authorize');
    }

    /**
     * Capture a held authorization (design §4.2): POST /payment/request with
     * tran_type:'capture' + tran_ref (a dedicated Direct capture type), THEN a REQUIRED
     * follow-up POST /payment/query for the CUMULATIVE captured total. The follow-up is
     * not optional: the capture response alone cannot say whether the hold is now fully
     * or partially captured, and PaymentTransitioner::applyLedger OVERLAYS amountCaptured
     * (SETs, never accumulates), so the driver MUST return the CUMULATIVE total, never
     * the increment (contrast refund()). $amount null (full) → the amount is resolved
     * from a pre-query. A 200-body E/D result → PaymentDeclinedException (§3.8).
     *
     * @param  string  $gatewayReference  the originating tran_ref (UNCHANGED — never re-keys)
     */
    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        $this->requireCapability(Capability::Capture);
        $this->assertConfigured('capture');

        if ($amount !== null) {
            $amountString = $this->toMajorUnits($amount);
            $currency = $amount->currency();
        } else {
            [$amountString, $currency] = $this->remainingAmount($gatewayReference, 'capture');
        }

        $captureChild = $this->post(
            '/payment/request',
            $this->followUpBody('capture', $gatewayReference, $amountString, $currency, 'Capture'),
            ['operation' => 'capture', 'reference' => $gatewayReference],
        );
        $this->assertNotDeclined($captureChild, ['operation' => 'capture', 'reference' => $gatewayReference]);

        // The REQUIRED follow-up — the SOLE truth source for the cumulative captured
        // total AND the fully-captured-vs-still-holding outcome (design §4.2).
        $query = $this->query($gatewayReference, 'capture');

        $queryCurrency = strtoupper($this->scalar($query['cart_currency'] ?? '')) ?: $currency;
        $authorizedTotal = $this->minorFromString($this->scalar($query['cart_amount'] ?? ''), $queryCurrency);

        $cumulativeMinor = $this->cumulativeCaptured($query, $queryCurrency);
        if ($cumulativeMinor === 0) {
            // Single-capture common case (Open Decision 3): cumulative == this capture's
            // own amount when the query surfaces no captured breakdown.
            $cumulativeMinor = $this->minorFromString($amountString, $queryCurrency);
        }

        // Fully captured → Succeeded; a remainder → RequiresCapture (same-state legal).
        $captured = $authorizedTotal > 0 && $cumulativeMinor >= $authorizedTotal;

        $raw = $query;
        $raw['capture'] = $captureChild;

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: $captured ? PaymentStatus::Succeeded : PaymentStatus::RequiresCapture,
            amountCaptured: $this->moneyMinor($cumulativeMinor, $queryCurrency),
            raw: $raw,
        );
    }

    /**
     * Release an un-captured authorization (design §4.3): POST /payment/request with
     * tran_type:'void' + tran_ref (un-captured holds only; a captured charge is reversed
     * via refund(), the standard PSP split). An A result → Canceled (requires_capture →
     * canceled is legal); a 200-body E/D or a 4xx → PayTabsErrorMapper (void_unavailable).
     *
     * @param  string  $gatewayReference  the originating tran_ref
     */
    public function void(string $gatewayReference): GatewayResponse
    {
        $this->requireCapability(Capability::Void);
        $this->assertConfigured('void');

        $body = $this->post(
            '/payment/request',
            [
                'profile_id' => $this->config->profileId,
                'tran_type' => 'void',
                'tran_ref' => $gatewayReference,
            ],
            ['operation' => 'void', 'reference' => $gatewayReference],
        );
        $this->assertNotDeclined($body, ['operation' => 'void', 'reference' => $gatewayReference]);

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Canceled,
            raw: $body,
        );
    }

    /**
     * Refund a captured transaction (design §4.4): POST /payment/request with
     * tran_type:'refund' + tran_ref (full + partial). Returns the INCREMENT of THIS call
     * (contrast capture()'s CUMULATIVE) — PaymentManager::refund accumulates cumulatively
     * itself and refundStatusFor re-derives Refunded vs PartiallyRefunded from the ledger.
     * $amount null → full remaining, resolved from one pre-query. gatewayReference on the
     * response is the INPUT reference (the row key never changes) — the refund child's
     * tran_ref rides in `raw`. A 200-body E/D result → PaymentDeclinedException (§3.8).
     */
    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        $this->requireCapability(Capability::Refund);
        $this->assertConfigured('refund');

        if ($amount !== null) {
            $amountString = $this->toMajorUnits($amount);
            $currency = $amount->currency();
            $increment = $amount;
        } else {
            [$amountString, $currency] = $this->remainingAmount($gatewayReference, 'refund');
            $increment = $this->money($amountString, $currency);
        }

        $refundChild = $this->post(
            '/payment/request',
            $this->followUpBody('refund', $gatewayReference, $amountString, $currency, $reason ?? 'Refund'),
            ['operation' => 'refund', 'reference' => $gatewayReference],
        );
        $this->assertNotDeclined($refundChild, ['operation' => 'refund', 'reference' => $gatewayReference]);

        return new GatewayResponse(
            // The INPUT reference — the row key never changes (design §3.1, §4.4).
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Refunded,
            amountRefunded: $increment,
            raw: $refundChild,
        );
    }

    /**
     * The reconciliation primitive (design §4.5): POST /payment/query { profile_id,
     * tran_ref } → the transaction object → the shared projection used by the reconcile
     * sweep, capture/refund pre-queries, and the return channel. PayTabs 4xx (bad id) →
     * PayTabsErrorMapper → GatewayConfigurationException. Not capability-gated (mandatory).
     */
    public function retrieve(string $gatewayReference): GatewayResponse
    {
        $this->assertConfigured('retrieve');

        $tx = $this->query($gatewayReference, 'retrieve');

        return $this->projectTransaction($tx, $gatewayReference);
    }

    /**
     * Verify + normalize a PayTabs callback/IPN — delegated to the shared parser (the
     * Tap/Tabby shape, design §3.4). Stays ?NormalizedEvent: a capture-child IPN is
     * 200-ignored (null, §0.7); a bad/absent Signature header (or an empty configured
     * server key) throws WebhookSignatureException → ingress 400.
     *
     * @param  array<string, mixed>  $headers
     */
    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        return $this->parser->fromWebhook($payload, $headers);
    }

    /**
     * Confirm a payment from the browser return (design §3.6) — SIGNED AND
     * RETRIEVE-CONFIRMED. PayTabs POSTs the browser back with camelCase form fields
     * (incl. a `signature`); the app-side stub 302-forwards them verbatim to the package
     * GET return route, so parseReturn receives them as $query. The steps:
     *
     *   1. parser.fromReturn VERIFIES the sorted-querystring signature (fail-closed on an
     *      empty server key FIRST) and returns a preliminary event carrying tranRef — or
     *      null for a non-PayTabs / unconfirmable return (→ ingress 200-ignore);
     *   2. because the signed return carries NO tran_type/amount (and PayTabs marks it
     *      non-authoritative), retrieve the authoritative object via POST /payment/query
     *      and re-normalize via the SAME parser owner (fromInquiry) → the return collapses
     *      onto the webhook's dedupe slot by construction;
     *   3. transport / 5xx → GatewayUnavailableException propagates (the return ingress
     *      500s; the webhook remains authoritative); a PayTabs 4xx / not-found →
     *      WebhookSignatureException (a forged id must not 200 → ingress 400).
     *
     * There is NO PaymentRepository coupling — the id (tranRef) is ON the return (the
     * MyFatoorah/Tap posture). Degrades to webhook-authoritative when the route is
     * disabled or the stub is not installed.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function parseReturn(array $query, array $headers): ?NormalizedEvent
    {
        // (1) Verify the return signature (fail-closed) + gate the null cases.
        $preliminary = $this->parser->fromReturn($query, $headers);
        if ($preliminary === null) {
            return null;
        }

        // The retrieve needs the region host — a signed return but no base_url is a
        // genuine config error (fails after the security check, so a forged return still
        // 400s at the signature boundary above).
        $this->assertConfigured('return');

        // (2) The authoritative confirm — the SAME owner as the webhook (§5.4).
        try {
            $tx = $this->query($preliminary->gatewayReference, 'return');
        } catch (GatewayUnavailableException $e) {
            // Transport / 5xx — the webhook remains authoritative; let it propagate.
            throw $e;
        } catch (PaymentException $e) {
            // Not found / invalid id: an unconfirmable (or forged) id must never 200 —
            // surface it as a signature-class failure (ingress 400).
            throw WebhookSignatureException::for('paytabs', 'unconfirmable_return', [], $e);
        }

        return $this->parser->fromInquiry($tx);
    }

    /**
     * base URL + RAW `authorization` header (NOT Bearer) + timeout (design §1). The
     * Server Key goes VERBATIM in the `authorization` header via withHeaders() — NEVER
     * withToken() (which prefixes `Bearer `). Every call still rides SendsHttpRequests.
     */
    protected function http(): PendingRequest
    {
        return Http::asJson()
            ->acceptJson()
            ->baseUrl($this->config->baseUrl)
            ->withHeaders(['authorization' => $this->config->serverKey]) // RAW — NEVER withToken()
            ->timeout($this->config->timeout);
    }

    /**
     * Branch the create-response of a sale/authorize onto a GatewayResponse (design
     * §4.1): tran_ref + redirect_url → Created + a Redirect action; a 2xx WITHOUT them →
     * GatewayConfigurationException (malformed create — never guess). The row is keyed on
     * the response tran_ref.
     *
     * @param  array<string, mixed>  $body
     */
    private function initiationResponse(array $body, string $operation): GatewayResponse
    {
        $reference = $this->scalar($body['tran_ref'] ?? null);
        $redirectUrl = $this->scalar($body['redirect_url'] ?? null);

        if ($reference === '' || $redirectUrl === '') {
            throw new GatewayConfigurationException(
                'PayTabs did not return a tran_ref + redirect_url for the hosted page.',
                ['gateway' => 'paytabs', 'operation' => $operation],
            );
        }

        return new GatewayResponse(
            gatewayReference: $reference,
            status: PaymentStatus::Created,
            action: new RedirectAction(url: $redirectUrl, method: 'GET', type: ActionType::Redirect),
            raw: $body,
        );
    }

    /**
     * Project a retrieved transaction object onto a GatewayResponse for reconciliation
     * (design §4.5). Keyed on the object tran_ref (fallback to the query reference).
     *
     * @param  array<string, mixed>  $tx
     */
    private function projectTransaction(array $tx, string $fallbackReference): GatewayResponse
    {
        $reference = $this->scalar($tx['tran_ref'] ?? null);
        if ($reference === '') {
            $reference = $fallbackReference;
        }

        $status = $this->status->fromTransaction($tx, [
            'gateway_reference' => $reference,
            'operation' => 'retrieve',
        ]);

        $currency = strtoupper($this->scalar($tx['cart_currency'] ?? ''));
        $amount = $this->scalar($tx['cart_amount'] ?? '');

        return new GatewayResponse(
            gatewayReference: $reference,
            status: $status,
            amountAuthorized: $status === PaymentStatus::RequiresCapture ? $this->money($amount, $currency) : null,
            amountCaptured: $status === PaymentStatus::Succeeded ? $this->money($amount, $currency) : null,
            raw: $tx,
        );
    }

    /**
     * The /payment/request zero-code request body for a sale/authorize (design §7 — the
     * 3-tier zero-code builder; PayTabs' create body is the LIGHTEST of the seven, since
     * customer_details is optional). Tier 1 synthesizes cart/customer/return/callback;
     * Tier 2 the one-time paytabs.defaults block fills the placeholders; Tier 3 per-charge
     * gatewayOptions shallow-merge in — then the PROTECTED driver-owned keys are
     * re-asserted AFTER the merge so no override wins: profile_id, tran_type, tran_ref,
     * cart_amount, cart_currency, cart_id, callback, return are NEVER overridable;
     * customer_details, shipping_details, cart_description, paypage_lang, hide_shipping,
     * config_id, tokenise, user_defined ARE.
     *
     * @return array<string, mixed>
     */
    private function requestBody(FlowContext $ctx, string $tranType): array
    {
        $defaults = $this->config->defaults;
        $amount = $this->toMajorUnits($ctx->amount);
        $currency = $ctx->amount->currency();
        $cartId = $this->cartId($ctx);
        $callback = $this->callbackUrl($defaults);

        $body = array_filter([
            'profile_id' => $this->config->profileId,
            'tran_type' => $tranType,
            'tran_class' => $this->stringDefault($defaults, 'tran_class', 'ecom'),
            'cart_id' => $cartId,
            'cart_currency' => $currency,
            'cart_amount' => $amount,
            'cart_description' => $this->stringDefault($defaults, 'cart_description', 'Order payment'),
            'customer_details' => $this->customerDetails($ctx, $defaults),
            'paypage_lang' => $this->stringDefault($defaults, 'paypage_lang', 'en'),
            'hide_shipping' => $this->hideShipping($defaults),
            'return' => $ctx->returnUrl,
            'callback' => $callback,
        ], static fn (mixed $v): bool => $v !== null && $v !== []);

        // Tier 3 merge: every gatewayOptions key shallow-replaces its top-level field.
        foreach ($ctx->gatewayOptions as $key => $value) {
            $body[$key] = $value;
        }

        // PROTECTED driver-owned keys — re-asserted AFTER the merge so no override wins.
        $body['profile_id'] = $this->config->profileId;
        $body['tran_type'] = $tranType;
        $body['cart_amount'] = $amount;
        $body['cart_currency'] = $currency;
        $body['cart_id'] = $cartId;
        $body['callback'] = $callback;
        if ($ctx->returnUrl !== null) {
            $body['return'] = $ctx->returnUrl;
        }
        // A create MINTS its tran_ref — never overridable from gatewayOptions.
        unset($body['tran_ref']);

        return $body;
    }

    /**
     * The Direct-op (capture/refund) request body: the same cart-echo shape + tran_ref
     * (design §4). cart_id is a generated correlation id (PayTabs identifies the parent
     * by tran_ref; the original cart_id is not required for a follow-up op).
     *
     * @return array<string, mixed>
     */
    private function followUpBody(string $tranType, string $tranRef, string $amount, string $currency, string $description): array
    {
        return array_filter([
            'profile_id' => $this->config->profileId,
            'tran_type' => $tranType,
            'tran_ref' => $tranRef,
            'cart_id' => substr('gp-'.$tranType.'-'.$tranRef, 0, 64),
            'cart_currency' => $currency !== '' ? $currency : null,
            'cart_amount' => $amount !== '' ? $amount : null,
            'cart_description' => $description,
        ], static fn (mixed $v): bool => $v !== null && $v !== '');
    }

    /**
     * The synthesized customer_details (design §7 Tier 1) — emitted ONLY when at least
     * an email is resolvable (the object is optional; the hosted page collects the rest).
     * name ← customer.name ?? 'Customer'; email ← customer.email ?? defaults.customer_email;
     * street1 ← defaults.customer_street (omitted when unset).
     *
     * @param  array<string, mixed>  $defaults
     * @return array<string, mixed>
     */
    private function customerDetails(FlowContext $ctx, array $defaults): array
    {
        $email = $this->customerEmail($ctx, $defaults);
        if ($email === '') {
            return [];
        }

        $customer = $ctx->customer;
        $name = ($customer !== null && $customer->name !== null && trim($customer->name) !== '')
            ? trim($customer->name)
            : 'Customer';

        $details = ['name' => $name, 'email' => $email];

        $street = $this->stringDefault($defaults, 'customer_street');
        if ($street !== '') {
            $details['street1'] = $street;
        }

        return $details;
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
     * callback (the IPN URL) ← defaults.callback_url ?? url({webhooks.prefix}/paytabs)
     * (design §7 — the Tap/Tamara notification-url precedent; MUST be HTTPS in production
     * or PayTabs sends an EMPTY IPN body, §5.1).
     *
     * @param  array<string, mixed>  $defaults
     */
    private function callbackUrl(array $defaults): string
    {
        $configured = $defaults['callback_url'] ?? null;
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $prefix = trim((string) config('payments.webhooks.prefix', 'payments/webhook'), '/');

        return url($prefix.'/paytabs');
    }

    /**
     * cart_id ← ctx->idempotencyKey (UUID fallback when the key is '' — correlation
     * only, §6), truncated to PayTabs' 64-char limit (the manager mints 36-char UUIDs, so
     * truncation never fires in practice). NEVER a ledger key.
     */
    private function cartId(FlowContext $ctx): string
    {
        $key = $ctx->idempotencyKey;
        if ($key === '') {
            $key = Str::uuid()->toString();
        }

        return substr($key, 0, 64);
    }

    /**
     * @param  array<string, mixed>  $defaults
     */
    private function hideShipping(array $defaults): bool
    {
        $value = $defaults['hide_shipping'] ?? null;

        return $value === null ? true : (bool) $value;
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
     * The full-op remaining [amountString, currency] (design §4.2/§4.4): one pre-query
     * resolves the original cart_amount / cart_currency (the single-op common case;
     * multi-partial breakdown is Open Decision 3). Falls back to '0' when absent.
     *
     * @return array{0: string, 1: string}
     */
    private function remainingAmount(string $tranRef, string $operation): array
    {
        $tx = $this->query($tranRef, $operation);

        $currency = strtoupper($this->scalar($tx['cart_currency'] ?? ''));
        $amount = $this->scalar($tx['cart_amount'] ?? '');

        return [$amount !== '' ? $amount : '0', $currency];
    }

    /**
     * The CUMULATIVE captured minor units from a /payment/query response (design §4.2,
     * Open Decision 3): a first-class captured field, else Σ of a captures[]/transactions[]
     * list. 0 when neither is surfaced (the caller then falls back to this capture's own
     * amount — the single-capture common case).
     *
     * NOTE: `tran_total` is deliberately NOT read here — it is the transaction's OWN total
     * (its authorized/captured amount for THAT tran), not the cumulative captured across an
     * order. On a FIRST partial capture the auth's tran_total == the full authorized amount,
     * so reading it would compute cumulative == authorized → a premature Succeeded + full-
     * amount overlay (the Tap-F1 / MyFatoorah premature-close class). Only genuinely-
     * cumulative fields are trusted; reconcile/retrieve supplies truth otherwise.
     *
     * @param  array<string, mixed>  $tx
     */
    private function cumulativeCaptured(array $tx, string $currency): int
    {
        if ($currency === '') {
            return 0;
        }

        foreach (['captured_amount', 'captured'] as $key) {
            $value = $tx[$key] ?? null;
            if (is_scalar($value)) {
                $minor = $this->minorFromString((string) $value, $currency);
                if ($minor > 0) {
                    return $minor;
                }
            }
        }

        foreach (['captures', 'transactions'] as $key) {
            $list = $tx[$key] ?? null;
            if (! is_array($list)) {
                continue;
            }

            $sum = 0;
            foreach ($list as $entry) {
                if (is_array($entry)) {
                    $amount = $entry['cart_amount'] ?? $entry['amount'] ?? null;
                    if (is_scalar($amount)) {
                        $sum += $this->minorFromString((string) $amount, $currency);
                    }
                }
            }

            if ($sum > 0) {
                return $sum;
            }
        }

        return 0;
    }

    /**
     * POST /payment/query { profile_id, tran_ref } → the decoded transaction object.
     *
     * @return array<string, mixed>
     */
    private function query(string $tranRef, string $operation): array
    {
        return $this->post(
            '/payment/query',
            ['profile_id' => $this->config->profileId, 'tran_ref' => $tranRef],
            ['operation' => $operation.'_query', 'reference' => $tranRef],
        );
    }

    /**
     * §1 fast-fail: the region base URL is REQUIRED (no default). A missing host would
     * silently pair the profile_id + Server Key with the wrong region — a MISCONFIGURATION,
     * caught before any HTTP with the four documented region hosts listed.
     */
    private function assertConfigured(string $operation): void
    {
        if ($this->config->baseUrl === '') {
            throw new GatewayConfigurationException(
                sprintf(
                    'PayTabs base_url is REQUIRED (no default) — set PAYTABS_BASE_URL to your region host so the '.
                    'profile_id + server_key pair matches its region. Region hosts: %s.',
                    implode(' | ', PayTabsConfig::REGION_HOSTS),
                ),
                ['gateway' => 'paytabs', 'operation' => $operation],
            );
        }
    }

    /**
     * §6 fast-fail: a non-enabled currency is a MISCONFIGURATION, not a decline.
     */
    private function assertCurrencyEnabled(string $currency, string $operation): void
    {
        if (! $this->config->allowsCurrency($currency)) {
            throw new GatewayConfigurationException(
                sprintf(
                    'PayTabs is not enabled for currency [%s] — add it to payments.gateways.paytabs.currencies '.
                    '(it must match your profile\'s region; enabled: %s).',
                    $currency,
                    implode('/', $this->config->currencies),
                ),
                ['gateway' => 'paytabs', 'currency' => $currency, 'operation' => $operation],
            );
        }
    }

    /**
     * The 200-BODY DECLINE trap (design §3.8): a Direct op (capture/void/refund) can
     * return HTTP 200 whose payment_result.response_status is E/D. Branch on the BODY
     * after post() and route it EXPLICITLY to declineFromResult (never guessing a 200 is
     * a decline anywhere else).
     *
     * @param  array<string, mixed>  $tx
     * @param  array<string, mixed>  $context
     */
    private function assertNotDeclined(array $tx, array $context): void
    {
        $result = is_array($tx['payment_result'] ?? null) ? $tx['payment_result'] : [];
        $status = strtoupper(trim($this->scalar($result['response_status'] ?? ($tx['response_status'] ?? null))));

        if ($status === 'E' || $status === 'D') {
            throw $this->errors->declineFromResult($tx, $context);
        }
    }

    /**
     * A RAW-authorization POST → the decoded 2xx body, or the ErrorMapper's package
     * exception on a non-retryable 4xx (transport / 5xx / 429 already became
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
     * The integer minor units of a decimal amount STRING via brick/money. '' /
     * over-precise → 0.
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
