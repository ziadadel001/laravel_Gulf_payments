<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tabby;

use Gulf\Payments\Contracts\PaymentRepository;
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
 * The Tabby (BNPL — KSA / UAE / Kuwait) driver — the package's FOURTH real gateway
 * and the first honest manual-capture BNPL driver (DESIGN §2, §3). It extends
 * AbstractGateway (so every disclaimed primitive inherits the capability-gated
 * UnsupportedCapability throw for free) and implements SupportsReturnConfirmation
 * (so the browser return lights up the return-URL ingress). The frozen GatewayDriver
 * contract is untouched.
 *
 * Posture: hosted_checkout + webhook-landed RequiresCapture + explicit
 * Payments::capture() on fulfillment + close-as-void + refund-post-close + a
 * retrieve-confirmed browser return. Every disclaim is LOUD (supports() honesty +
 * AbstractGateway's gate + a boot-time ConfigValidator failure), never silent.
 *
 * ── Auth (DESIGN §1) ─────────────────────────────────────────────────────────
 * ONE Bearer token on every call — `Authorization: Bearer {secret_key}` — attached
 * once in http() via withToken (single-scheme, like MyFatoorah, unlike Paymob's
 * two-scheme dance). Environment is the KEY PREFIX (sk_test_ / sk_live_), NOT a flag,
 * on the SAME host either way; region IS the base URL (api.tabby.ai UAE/KWT vs
 * api.tabby.sa KSA). Every call rides Concerns\SendsHttpRequests (the shared retryable
 * 5xx/429/transport → GatewayUnavailableException split). No SDK — zero new deps.
 *
 * ── Reference model (DESIGN §4) — single-axis payment.id, no re-keying ────────
 * The stored gatewayReference is ALWAYS `payment.id` (the checkout response carries a
 * SESSION id AND a payment.id — the session id rides losslessly in raw() and is never
 * a ledger key). It round-trips through every channel (webhook payload top-level `id`;
 * the return's baked tabby_ref → ledger row → payment.id → GET /payments/{id}), so the
 * row is never re-keyed, alternateReferences is always [], and capture/void/refund/
 * retrieve receive payment.id straight off the row.
 *
 * ── Capture-cumulative vs refund-increment ASYMMETRY (DESIGN §3.2/§3.4) ───────
 * capture() returns the CUMULATIVE captured total (Σ captures from the follow-up
 * retrieve) because PaymentTransitioner::applyLedger OVERLAYS amountCaptured (SETs,
 * never accumulates) and PaymentManager::capture passes the figure straight through.
 * refund() returns the INCREMENT of THIS call because PaymentManager::refund
 * accumulates cumulatively itself. Do NOT confuse the two.
 */
final class TabbyGateway extends AbstractGateway implements SupportsReturnConfirmation
{
    public function __construct(
        private readonly TabbyConfig $config,
        private readonly TabbyStatusMapper $status,
        private readonly TabbyErrorMapper $errors,
        private readonly TabbyWebhookParser $parser,
        // The ONE novel coupling in this driver (DESIGN §3.7 Design A): a READ-ONLY
        // ledger lookup so parseReturn() can recover payment.id from the baked
        // tabby_ref. Driver-internal — no frozen-contract / ingress change.
        private readonly PaymentRepository $repository,
    ) {}

    public function name(): string
    {
        return 'tabby';
    }

    /**
     * The HONEST capability table (DESIGN §2). Everything not listed here is
     * false — AbstractGateway's gate then throws UnsupportedCapability for the
     * disclaimed primitives (Authorize/CreateIntent/OffSession/... — Tabby has no
     * server authorize()/intent primitive; the AUTHORIZED landing is a transitioner
     * concern the webhook reports, orthogonal to the capability), and ConfigValidator
     * fails a flow at boot if it requires one Tabby does not support (e.g.
     * pay_now/payment_intent → CreateIntent, book_pay_later/authorize_capture →
     * Authorize).
     */
    public function supports(Capability $capability): bool
    {
        return match ($capability) {
            Capability::HostedCheckout,
            Capability::Capture,
            Capability::PartialCapture,
            Capability::Void,            // via POST /payments/{id}/close (zero-capture)
            Capability::Refund,
            Capability::PartialRefund,
            Capability::Webhooks => true,
            default => false,
        };
    }

    /**
     * The initiation primitive (DESIGN §3.1): POST {base}/api/v2/checkout, then branch
     * on the response BODY `status` (NEVER the HTTP code alone — a 200 can be a clean
     * eligibility decline). A currency the merchant did not enable fails fast as a
     * config error BEFORE any HTTP (DESIGN §6). The ledger row is keyed on payment.id;
     * the session id + rejection_reason ride losslessly in raw().
     *
     *   - created + is_available + usable web_url → Created + RedirectAction(web_url);
     *   - rejected (or created without is_available / web_url) → GatewayResponse(Failed,
     *     action null) — a CLEAN decline, NO exception (the human-readable
     *     rejection_reason is read synchronously off raw());
     *   - expired / approved (tokenized/mobile-SDK statuses) → UnmappedGatewayStatus (loud);
     *   - 4xx → TabbyErrorMapper; 5xx/429/transport → GatewayUnavailableException.
     */
    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        $this->requireCapability(Capability::HostedCheckout);

        // §6 fast-fail: a non-enabled currency is a MISCONFIGURATION, not a decline.
        $currency = $ctx->amount->currency();
        if (! $this->config->allowsCurrency($currency)) {
            throw new GatewayConfigurationException(
                sprintf(
                    'Tabby is not enabled for currency [%s] — add it to payments.gateways.tabby.currencies (documented enum: %s).',
                    $currency,
                    implode('/', $this->config->currencies),
                ),
                ['gateway' => 'tabby', 'currency' => $currency, 'operation' => 'create_checkout_session'],
            );
        }

        $referenceId = $ctx->idempotencyKey !== '' ? $ctx->idempotencyKey : (string) Str::uuid();

        $response = $this->postJson('/api/v2/checkout', $this->checkoutBody($ctx, $referenceId));

        if (! $response->successful()) {
            throw $this->errors->map(
                $response->status(),
                $this->body($response),
                ['operation' => 'create_checkout_session', 'reference' => $referenceId],
            );
        }

        $session = $this->body($response);
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];
        $paymentId = $this->scalar($payment['id'] ?? null);

        $sessionStatus = strtolower($this->scalar($session['status'] ?? ''));

        // fromCreateSession maps created→Created / rejected→Failed and throws LOUD on
        // the tokenized-only expired/approved statuses (DESIGN §3.1/§3.8).
        $status = $this->status->fromCreateSession($sessionStatus, [
            'gateway_reference' => $paymentId,
            'operation' => 'create_checkout_session',
        ]);

        $webUrl = $this->webUrl($session);

        // Eligible: created + installments available + a usable web_url → redirect.
        if ($status === PaymentStatus::Created && $this->installmentsAvailable($session) && $webUrl !== '') {
            return new GatewayResponse(
                gatewayReference: $paymentId,
                status: PaymentStatus::Created,
                action: new RedirectAction(url: $webUrl, method: 'GET', type: ActionType::Redirect),
                raw: $session,
            );
        }

        // Not eligible: `rejected`, OR `created` with is_available !== true / no
        // web_url (DESIGN §3.1, RESEARCH §10 — check BOTH). A CLEAN decline: row
        // Failed, NO exception; the rejection_reason stays readable in raw().
        return new GatewayResponse(
            gatewayReference: $paymentId,
            status: PaymentStatus::Failed,
            action: null,
            raw: $session,
        );
    }

    /**
     * Capture a webhook-landed authorization (DESIGN §3.2): POST /captures THEN a
     * REQUIRED follow-up GET /payments/{id}. The follow-up is not optional — the
     * capture response alone cannot say whether the payment auto-CLOSED (full) or
     * stayed AUTHORIZED (partial), and PaymentTransitioner::applyLedger OVERLAYS
     * amountCaptured, so the driver MUST return the CUMULATIVE captured total (Σ
     * captures), never the increment.
     *
     *   - full  → Tabby auto-CLOSED → Succeeded (PaymentManager emits PaymentCaptured);
     *   - part  → still AUTHORIZED   → RequiresCapture (same-state; the row stays
     *             capturable while amountCaptured climbs).
     *
     * $amount null (full capture) → the remaining is resolved from a pre-retrieve
     * (amount − Σ captures); the reference_id uses the stable 'full' component so a
     * retry is idempotent regardless of the re-resolved remainder.
     */
    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        $this->requireCapability(Capability::Capture);

        $amountString = $amount !== null
            ? $this->toMajorUnits($amount)
            : $this->remainingCaptureAmount($gatewayReference);

        $captureResponse = $this->post(
            '/api/v2/payments/'.rawurlencode($gatewayReference).'/captures',
            [
                'amount' => $amountString,
                // Driver-DERIVED idempotency key (DESIGN §6, Refinement B) — the frozen
                // signature carries no caller key. 'full' keeps a null-amount retry
                // stable even after a lost-response success.
                'reference_id' => $this->derivedReference('capture', $gatewayReference, $amount),
            ],
            ['operation' => 'capture', 'reference' => $gatewayReference],
        );

        // The REQUIRED follow-up retrieve — the sole truth source for the cumulative
        // captured total AND the CLOSED-vs-AUTHORIZED outcome (DESIGN §3.2, §10.5).
        $payment = $this->retrievePayment($gatewayReference);

        $status = $this->status->fromPayment($payment, [
            'gateway_reference' => $gatewayReference,
            'operation' => 'capture',
        ]);

        $currency = strtoupper($this->scalar($payment['currency'] ?? ''));
        $capturedMinor = $this->sumMinorUnits($payment['captures'] ?? null, $currency);

        $raw = $payment;
        // The capture response nested under a `capture` key (lossless).
        $raw['capture'] = $captureResponse;

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: $status,
            amountCaptured: $this->moneyMinor($capturedMinor, $currency),
            raw: $raw,
        );
    }

    /**
     * Release an uncaptured authorization (DESIGN §3.3): POST /close THEN a follow-up
     * GET /payments/{id} to disambiguate close()'s three semantics:
     *   - zero captures → the close was a VOID → Canceled;
     *   - captures > 0  → partial-capture-then-close ("the rest won't ship") →
     *     Succeeded (money DID move; Canceled is reserved for the zero-capture close).
     * The ledger already holds the cumulative captured from the prior capture() call(s)
     * (overlay semantics), so void's FlowResult carries no amountCaptured — harmless.
     */
    public function void(string $gatewayReference): GatewayResponse
    {
        $this->requireCapability(Capability::Void);

        $closeResponse = $this->post(
            '/api/v2/payments/'.rawurlencode($gatewayReference).'/close',
            [],
            ['operation' => 'void', 'reference' => $gatewayReference],
        );

        $payment = $this->retrievePayment($gatewayReference);
        $currency = strtoupper($this->scalar($payment['currency'] ?? ''));
        $capturedMinor = $this->sumMinorUnits($payment['captures'] ?? null, $currency);

        $raw = $payment;
        $raw['close'] = $closeResponse;

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: $capturedMinor > 0 ? PaymentStatus::Succeeded : PaymentStatus::Canceled,
            raw: $raw,
        );
    }

    /**
     * Refund a CLOSED payment (DESIGN §3.4): POST /refunds. In this design a refund is
     * issued against a Succeeded (== CLOSED) row so Tabby's "only once CLOSED"
     * precondition is naturally satisfied; a premature attempt surfaces Tabby's 4xx via
     * TabbyErrorMapper (refund_not_closed), and the frozen machine independently forbids
     * requires_capture → refunded — no PaymentManager change.
     *
     * Returns the INCREMENT of THIS call (PaymentManager::refund accumulates cumulatively
     * itself — contrast capture()'s cumulative). $amount null → full: resolved from one
     * retrieve (Σ captures − Σ refunds); the reference_id uses the stable 'full'
     * component. A 409 (disputed conflict) → PaymentDeclinedException, MUST-NOT-retry.
     */
    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        $this->requireCapability(Capability::Refund);

        if ($amount !== null) {
            $amountString = $this->toMajorUnits($amount);
            $increment = $amount;
        } else {
            [$amountString, $increment] = $this->remainingRefund($gatewayReference);
        }

        $refundResponse = $this->post(
            '/api/v2/payments/'.rawurlencode($gatewayReference).'/refunds',
            array_filter([
                'amount' => $amountString,
                'reference_id' => $this->derivedReference('refund', $gatewayReference, $amount),
                // reason is free text (EXCLUDED from the idempotency key); omitted when null.
                'reason' => $reason,
            ], static fn (mixed $value): bool => $value !== null),
            ['operation' => 'refund', 'reference' => $gatewayReference],
        );

        return new GatewayResponse(
            // The ORIGINAL payment.id — the row key never changes (DESIGN §4).
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Refunded,
            amountRefunded: $increment,
            raw: $refundResponse,
        );
    }

    /**
     * The reconciliation primitive (DESIGN §3.5): GET {base}/api/v2/payments/{id}.
     * The shared projection used by capture/void/return too. Queried by payment.id
     * (the single axis — no try-then-fallback). Tabby 404 ("incorrect ID") →
     * TabbyErrorMapper → GatewayConfigurationException.
     */
    public function retrieve(string $gatewayReference): GatewayResponse
    {
        return $this->projectPayment($this->retrievePayment($gatewayReference), $gatewayReference);
    }

    /**
     * Verify + normalize a Tabby webhook delivery (POST, JSON) — delegated to the
     * shared parser (DESIGN §3.9). The return type stays ?NormalizedEvent: a `created`
     * delivery is 200-ignored (null); a bad/absent static-header secret throws
     * WebhookSignatureException → ingress 400.
     *
     * @param  array<string, mixed>  $headers
     */
    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        return $this->parser->fromWebhook($payload, $headers);
    }

    /**
     * Confirm a payment from the browser return (DESIGN §3.7) — RETRIEVE-BASED,
     * Design A (ledger-lookup). Tabby's own rule is to NEVER trust the redirect/query
     * params; the integrity signal is the server-side retrieve, which the
     * SupportsReturnConfirmation contract explicitly sanctions.
     *
     *   - no `tabby_ref` (case-insensitive) → null (unconfirmable → ingress 200-ignore);
     *   - the baked ref finds no ledger row (forged/unknown), or the row carries no
     *     gatewayReference → null (harmless — the webhook stays authoritative);
     *   - GET /payments/{payment.id}: transport → GatewayUnavailableException propagates
     *     (return ingress 500s; webhook authoritative); Tabby "incorrect ID" →
     *     WebhookSignatureException (a forged id must not 200 → ingress 400);
     *   - normalized via TabbyWebhookParser::fromRetrieve — the SAME owner as the
     *     webhook → the return collapses onto the webhook's dedupe slot.
     *
     * Degrades to Design B (webhook-authoritative) automatically when the ref is absent
     * (Tabby stripped the query param — Open Decision 1) or the idempotency key was
     * empty at initiation.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function parseReturn(array $query, array $headers): ?NormalizedEvent
    {
        $reference = $this->tabbyRefFrom($query);
        if ($reference === '') {
            return null;
        }

        $record = $this->repository->findByIdempotencyKey($reference);
        if ($record === null) {
            return null;
        }

        $paymentId = $record->gatewayReference();
        if ($paymentId === null || $paymentId === '') {
            return null;
        }

        try {
            $payment = $this->retrievePayment($paymentId);
        } catch (GatewayUnavailableException $e) {
            // Transport / 5xx — the webhook remains authoritative; let it propagate.
            throw $e;
        } catch (PaymentException $e) {
            // Not found / invalid id: an unconfirmable (or forged) id must never 200 —
            // surface it as a signature-class failure (ingress 400).
            throw WebhookSignatureException::for('tabby', 'unconfirmable_return', [], $e);
        }

        return $this->parser->fromRetrieve($payment);
    }

    /**
     * The Create-Checkout request body (DESIGN §3.1, §7a — the 3-tier zero-code
     * builder). Tier 1: synthesized defaults; Tier 2: the one-time tabby.defaults
     * config block fills the placeholders; Tier 3: per-charge gatewayOptions.
     *
     * Merge-site ruling (DESIGN §7a): reserved top-level keys `lang`/`token` are honored
     * from gatewayOptions; every OTHER gatewayOptions key targets the `payment` node and
     * REPLACES the entire synthesized sub-object shallowly. PROTECTED, never overridable:
     * payment.amount, payment.currency, payment.order.reference_id (re-asserted after the
     * merge), merchant_code, merchant_urls.
     *
     * @return array<string, mixed>
     */
    private function checkoutBody(FlowContext $ctx, string $referenceId): array
    {
        $defaults = $this->config->defaults;
        // Decimal MAJOR-unit STRING ("300.00" AED/SAR, "12.500" KWD) — never a float,
        // never minor units (DESIGN §6).
        $amount = $this->toMajorUnits($ctx->amount);
        $currency = $ctx->amount->currency();

        // Tier 1 synthesized payment sub-objects (Tier 2 config defaults fill blanks).
        $payment = [
            'amount' => $amount,
            'currency' => $currency,
            'buyer' => [
                'name' => $this->buyerName($ctx),
                'email' => $this->buyerEmail($ctx, $defaults),
                'phone' => $this->stringDefault($defaults, 'buyer_phone'),
            ],
            'order' => [
                'reference_id' => $referenceId,
                'items' => [[
                    'title' => $this->stringDefault($defaults, 'item_title', 'Order'),
                    'quantity' => 1,
                    'unit_price' => $amount,
                    'category' => $this->stringDefault($defaults, 'item_category', 'general'),
                ]],
            ],
            'buyer_history' => [
                'registered_since' => $this->registeredSince($defaults),
                'loyalty_level' => $this->intDefault($defaults, 'loyalty_level'),
            ],
            'order_history' => [],
            'shipping_address' => $this->shippingAddress($defaults),
        ];

        // Tier 3 merge: every non-reserved gatewayOptions key shallow-replaces its
        // synthesized payment sub-object; lang/token are reserved for the top level.
        foreach ($ctx->gatewayOptions as $key => $value) {
            if ($key === 'lang' || $key === 'token') {
                continue;
            }
            $payment[$key] = $value;
        }

        // PROTECTED driver-owned keys — re-asserted AFTER the merge so no override wins.
        $payment['amount'] = $amount;
        $payment['currency'] = $currency;
        $order = is_array($payment['order'] ?? null) ? $payment['order'] : [];
        $order['reference_id'] = $referenceId;
        $payment['order'] = $order;

        return array_filter([
            'payment' => $payment,
            'lang' => $this->lang($ctx, $defaults),
            'merchant_code' => $this->config->merchantCode,
            'merchant_urls' => $this->merchantUrls($ctx, $referenceId),
            'token' => $this->tokenOption($ctx),
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /**
     * Tabby requires buyer.name; fall back to a neutral placeholder when the
     * FlowContext carries no customer name (DESIGN §7a Tier 1).
     */
    private function buyerName(FlowContext $ctx): string
    {
        $customer = $ctx->customer;
        $name = $customer !== null ? trim((string) $customer->name) : '';

        return $name !== '' ? $name : 'Customer';
    }

    /**
     * buyer.email ← customer.email ?? defaults.buyer_email (DESIGN §7a Tier 1/2).
     *
     * @param  array<string, mixed>  $defaults
     */
    private function buyerEmail(FlowContext $ctx, array $defaults): string
    {
        $customer = $ctx->customer;
        if ($customer !== null && $customer->email !== null && $customer->email !== '') {
            return $customer->email;
        }

        return $this->stringDefault($defaults, 'buyer_email');
    }

    /**
     * buyer_history.registered_since ← defaults.registered_since ?? now-ISO (DESIGN §7a).
     *
     * @param  array<string, mixed>  $defaults
     */
    private function registeredSince(array $defaults): string
    {
        $configured = $defaults['registered_since'] ?? null;
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
    }

    /**
     * shipping_address ← defaults.shipping (city/address/zip), each defaulting to ''
     * (DESIGN §7a Tier 1/2).
     *
     * @param  array<string, mixed>  $defaults
     * @return array<string, string>
     */
    private function shippingAddress(array $defaults): array
    {
        $shipping = is_array($defaults['shipping'] ?? null) ? $defaults['shipping'] : [];

        return [
            'city' => $this->scalar($shipping['city'] ?? null),
            'address' => $this->scalar($shipping['address'] ?? null),
            'zip' => $this->scalar($shipping['zip'] ?? null),
        ];
    }

    /**
     * The launch language: gatewayOptions.lang wins, then defaults.lang, then 'en'
     * (DESIGN §3.1, §7a).
     *
     * @param  array<string, mixed>  $defaults
     */
    private function lang(FlowContext $ctx, array $defaults): string
    {
        $override = $ctx->gatewayOptions['lang'] ?? null;
        if (is_string($override) && $override !== '') {
            return $override;
        }

        $configured = $defaults['lang'] ?? null;

        return is_string($configured) && $configured !== '' ? $configured : 'en';
    }

    /**
     * The optional tokenized re-checkout token, passthrough from gatewayOptions only.
     */
    private function tokenOption(FlowContext $ctx): ?string
    {
        $token = $ctx->gatewayOptions['token'] ?? null;

        return is_string($token) && $token !== '' ? $token : null;
    }

    /**
     * The driver-OWNED merchant_urls (DESIGN §3.7): success = returnUrl; cancel/failure
     * = cancelUrl ?? returnUrl. Every entry carries a baked `tabby_ref={reference_id}`
     * so the browser return can recover payment.id from the ledger (Design A). Null when
     * no return/cancel URL is set (the return channel then degrades to Design B).
     *
     * @return array<string, string>|null
     */
    private function merchantUrls(FlowContext $ctx, string $referenceId): ?array
    {
        $success = $ctx->returnUrl;
        $cancelFailure = $ctx->cancelUrl ?? $ctx->returnUrl;

        if ($success === null && $cancelFailure === null) {
            return null;
        }

        $urls = [];
        if ($success !== null) {
            $urls['success'] = $this->bakeRef($success, $referenceId);
        }
        if ($cancelFailure !== null) {
            $urls['cancel'] = $this->bakeRef($cancelFailure, $referenceId);
            $urls['failure'] = $this->bakeRef($cancelFailure, $referenceId);
        }

        return $urls;
    }

    /**
     * Append `tabby_ref={reference_id}` to a URL, query-string-aware (DESIGN §3.7).
     */
    private function bakeRef(string $url, string $referenceId): string
    {
        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.'tabby_ref='.rawurlencode($referenceId);
    }

    /**
     * A config-defaults string with a fallback (DESIGN §7a Tier 2).
     *
     * @param  array<string, mixed>  $defaults
     */
    private function stringDefault(array $defaults, string $key, string $fallback = ''): string
    {
        $value = $defaults[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : $fallback;
    }

    /**
     * A config-defaults int with a fallback (DESIGN §7a Tier 2).
     *
     * @param  array<string, mixed>  $defaults
     */
    private function intDefault(array $defaults, string $key, int $fallback = 0): int
    {
        $value = $defaults[$key] ?? null;

        return is_int($value) || (is_string($value) && is_numeric($value)) ? (int) $value : $fallback;
    }

    /**
     * The full-capture remaining amount (DESIGN §3.2): one pre-retrieve resolves
     * amount − Σ captures as the exact decimal string; falls back to the full amount.
     */
    private function remainingCaptureAmount(string $gatewayReference): string
    {
        $payment = $this->retrievePayment($gatewayReference);
        $currency = strtoupper($this->scalar($payment['currency'] ?? ''));
        $total = $this->scalar($payment['amount'] ?? null);

        if ($currency === '' || $total === '') {
            return $total !== '' ? $total : '0';
        }

        $capturedMinor = $this->sumMinorUnits($payment['captures'] ?? null, $currency);

        try {
            return Money::of($total, $currency)->minus(Money::ofMinor($capturedMinor, $currency))->amount();
        } catch (\Throwable) {
            return $total;
        }
    }

    /**
     * The full-refund remaining amount + its Money increment (DESIGN §3.4): one
     * retrieve resolves Σ captures − Σ refunds. Returns [decimal string, ?Money] — the
     * Money is the increment PaymentManager::refund accumulates (null when the currency
     * is unresolvable, letting the manager fall back to the record's captured ledger).
     *
     * @return array{0: string, 1: ?Money}
     */
    private function remainingRefund(string $gatewayReference): array
    {
        $payment = $this->retrievePayment($gatewayReference);
        $currency = strtoupper($this->scalar($payment['currency'] ?? ''));

        if ($currency === '') {
            return ['0', null];
        }

        $capturedMinor = $this->sumMinorUnits($payment['captures'] ?? null, $currency);
        $refundedMinor = $this->sumMinorUnits($payment['refunds'] ?? null, $currency);
        $remainingMinor = max(0, $capturedMinor - $refundedMinor);

        $money = Money::ofMinor($remainingMinor, $currency);

        return [$money->amount(), $money];
    }

    /**
     * Derive a deterministic reference_id for a capture/refund (DESIGN §6, Refinement
     * B) — the frozen signatures carry no caller key, so the driver derives one.
     * $amountComponent = the amount's minor units, or 'full' for a null (full) op so a
     * retry stays stable even after a lost-response success. Retry of the same logical
     * op → identical reference_id → Tabby dedups. (Documented edge: two INTENTIONALLY-
     * distinct partial ops of the IDENTICAL amount collide; the escape is a different
     * amount or one combined op.)
     */
    private function derivedReference(string $operation, string $gatewayReference, ?Money $amount): string
    {
        $amountComponent = $amount?->minorUnits() ?? 'full';

        return 'gp_'.substr(hash('sha256', $operation.':'.$gatewayReference.':'.$amountComponent), 0, 40);
    }

    /**
     * Project a retrieved payment object onto a GatewayResponse for reconciliation
     * (DESIGN §3.5) — the ONE owner of the CLOSED disambiguation (via the status
     * mapper) and the amount ledger. Keyed on payment.id.
     *
     * @param  array<string, mixed>  $payment
     */
    private function projectPayment(array $payment, string $fallbackReference): GatewayResponse
    {
        $reference = $this->scalar($payment['id'] ?? null);
        if ($reference === '') {
            $reference = $fallbackReference;
        }

        $status = $this->status->fromPayment($payment, [
            'gateway_reference' => $reference,
            'operation' => 'retrieve',
        ]);

        $currency = strtoupper($this->scalar($payment['currency'] ?? ''));
        $capturedMinor = $this->sumMinorUnits($payment['captures'] ?? null, $currency);
        $refundedMinor = $this->sumMinorUnits($payment['refunds'] ?? null, $currency);

        return new GatewayResponse(
            gatewayReference: $reference,
            status: $status,
            amountAuthorized: $status === PaymentStatus::RequiresCapture
                ? $this->money($this->scalar($payment['amount'] ?? null), $currency)
                : null,
            amountCaptured: $capturedMinor > 0 ? $this->moneyMinor($capturedMinor, $currency) : null,
            amountRefunded: $refundedMinor > 0 ? $this->moneyMinor($refundedMinor, $currency) : null,
            raw: $payment,
        );
    }

    /**
     * GET {base}/api/v2/payments/{id} → the decoded payment object, or the ErrorMapper's
     * package exception on a non-retryable 4xx (transport / 5xx / 429 already became
     * GatewayUnavailableException inside SendsHttpRequests).
     *
     * @return array<string, mixed>
     */
    private function retrievePayment(string $paymentId): array
    {
        $response = $this->get('/api/v2/payments/'.rawurlencode($paymentId));

        if (! $response->successful()) {
            throw $this->errors->map(
                $response->status(),
                $this->body($response),
                ['operation' => 'retrieve', 'reference' => $paymentId],
            );
        }

        return $this->body($response);
    }

    /**
     * A Bearer POST (capture/refund/close) → the decoded 2xx body, or the ErrorMapper's
     * package exception on a non-retryable 4xx. NOT used by createCheckoutSession() —
     * its 200+rejected eligibility decline is a clean body branch, never an error.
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
     * base URL + single-scheme Bearer auth + timeout (DESIGN §1). Tabby is one auth
     * scheme for every call, so the token is attached here once (the MyFatoorah shape).
     * Every call still rides SendsHttpRequests.
     */
    protected function http(): PendingRequest
    {
        return Http::asJson()
            ->acceptJson()
            ->baseUrl($this->config->baseUrl)
            ->withToken($this->config->secretKey)
            ->timeout($this->config->timeout);
    }

    /**
     * The web_url from configuration.available_products.installments[0], or '' when
     * absent (DESIGN §3.1). Tabby returns the full hosted-page URL — the driver never
     * templates the domain (unlike Paymob).
     *
     * @param  array<string, mixed>  $session
     */
    private function webUrl(array $session): string
    {
        $config = is_array($session['configuration'] ?? null) ? $session['configuration'] : [];
        $available = is_array($config['available_products'] ?? null) ? $config['available_products'] : [];
        $installments = is_array($available['installments'] ?? null) ? $available['installments'] : [];
        $first = is_array($installments[0] ?? null) ? $installments[0] : [];

        return $this->scalar($first['web_url'] ?? null);
    }

    /**
     * Whether configuration.products.installments.is_available is explicitly true
     * (DESIGN §3.1, RESEARCH §10 — a `created` status alone is not enough; a product can
     * independently report is_available:false with a rejection_reason).
     *
     * @param  array<string, mixed>  $session
     */
    private function installmentsAvailable(array $session): bool
    {
        $config = is_array($session['configuration'] ?? null) ? $session['configuration'] : [];
        $products = is_array($config['products'] ?? null) ? $config['products'] : [];
        $installments = is_array($products['installments'] ?? null) ? $products['installments'] : [];

        return ($installments['is_available'] ?? null) === true;
    }

    /**
     * Read `tabby_ref` from the return query CASE-INSENSITIVELY (DESIGN §3.7). '' when
     * absent/non-scalar.
     *
     * @param  array<string, mixed>  $query
     */
    private function tabbyRefFrom(array $query): string
    {
        foreach ($query as $key => $value) {
            if (strtolower((string) $key) === 'tabby_ref') {
                return is_scalar($value) ? (string) $value : '';
            }
        }

        return '';
    }

    /**
     * Sum a captures[]/refunds[] sub-array's `amount` fields as integer minor units via
     * brick/money — deterministic scale, never a float. Empty/absent/non-array → 0
     * without touching the currency. Mirrors TabbyStatusMapper + TabbyWebhookParser so
     * all three agree.
     */
    private function sumMinorUnits(mixed $entries, string $currency): int
    {
        if (! is_array($entries)) {
            return 0;
        }

        $total = 0;
        foreach ($entries as $entry) {
            if (is_array($entry) && isset($entry['amount'])) {
                $total += Money::of((string) $entry['amount'], $currency)->minorUnits();
            }
        }

        return $total;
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
