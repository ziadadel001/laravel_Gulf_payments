<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tamara;

use Gulf\Payments\Contracts\SupportsOrderAuthorization;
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
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * The Tamara (BNPL — KSA / UAE / Bahrain / Kuwait / Oman) driver — the package's
 * FIFTH and LAST gateway, and the ONLY one with a webhook-driven merchant-authorise
 * SEAM (design §2, §3). It extends AbstractGateway (so every disclaimed primitive
 * inherits the capability-gated UnsupportedCapability throw for free) and implements
 * BOTH SupportsReturnConfirmation (retrieve-confirmed browser return) AND the new
 * SupportsOrderAuthorization side-interface (the post-approval authorise command,
 * fired by Listeners\AuthorizeApprovedOrder). The frozen GatewayDriver contract is
 * UNTOUCHED.
 *
 * Posture: hosted_checkout → order_approved lands `Processing` → the config-gated
 * queued reactor fires POST /orders/{id}/authorise → order_authorised lands
 * `RequiresCapture` → explicit Payments::capture() on fulfillment (cumulative) →
 * cancel-as-void (full, 409-in-approved surfaced distinctly) → post-capture refund
 * (increment) → a retrieve-confirmed browser return. Every disclaim is LOUD.
 *
 * ── Auth (design §1) ──────────────────────────────────────────────────────────
 * ONE Bearer token on every call — `Authorization: Bearer {api_token}` — attached
 * once in http() (the MyFatoorah/Tabby single-scheme shape). ENVIRONMENT IS THE HOST:
 * sandbox api-sandbox.tamara.co (the DEFAULT) vs production api.tamara.co; there is
 * no test_mode flag. Every call rides Concerns\SendsHttpRequests (the shared retryable
 * 5xx/429/transport → GatewayUnavailableException split). No SDK — zero new deps.
 *
 * ── Reference model (design §4/§6.1) — single-axis order_id, no re-keying ─────
 * gatewayReference is ALWAYS the Tamara order_id, returned SYNCHRONOUSLY by
 * POST /checkout, so creation-time and confirmation-time keys are ONE axis. It
 * round-trips through every channel, so the row is never re-keyed, alternateReferences
 * is always [], and authorise/capture/void/refund/retrieve receive order_id straight
 * off the row. The driver-generated order_reference_id (= idempotencyKey ?: uuid) is
 * correlation metadata + the return-channel recovery input — NEVER a ledger key.
 *
 * ── The webhook-as-signal-then-retrieve rule (design §6.1) ────────────────────
 * Tamara's webhook body is a SIGNAL — its data[] amounts are documented-untrustworthy.
 * So parseWebhook() VERIFIES the tamaraToken JWT (in the parser), resolves order_id,
 * then this gateway does the OUTBOUND GET /orders/{id} and hands the RETRIEVED order
 * to the parser's single normalize owner (the MyFatoorah verify→retrieve→normalize
 * split). The read is safe because parseWebhook runs BEFORE the ingest transaction —
 * it holds no lock (exactly why a parser READ is fine while the authorise WRITE needs
 * the §3 post-commit reactor).
 *
 * ── Capture-cumulative vs refund-increment ASYMMETRY (design §7) ──────────────
 * capture() returns the CUMULATIVE captured_amount (from the follow-up GET) because
 * PaymentTransitioner::applyLedger OVERLAYS amountCaptured (SETs) and
 * PaymentManager::capture passes it straight through. refund() returns the INCREMENT
 * of THIS call because PaymentManager::refund accumulates cumulatively itself. Do NOT
 * confuse the two.
 */
final class TamaraGateway extends AbstractGateway implements SupportsOrderAuthorization, SupportsReturnConfirmation
{
    /**
     * The currency → ISO 3166-1 alpha-2 country map for Tamara's 5 GCC markets
     * (design §8.1). country_code is request data (never a config axis) — derived
     * from the charge currency when defaults.country_code is unset.
     *
     * @var array<string, string>
     */
    private const CURRENCY_COUNTRY = [
        'SAR' => 'SA',
        'AED' => 'AE',
        'BHD' => 'BH',
        'KWD' => 'KW',
        'OMR' => 'OM',
    ];

    public function __construct(
        private readonly TamaraConfig $config,
        private readonly TamaraStatusMapper $status,
        private readonly TamaraErrorMapper $errors,
        private readonly TamaraWebhookParser $parser,
    ) {}

    public function name(): string
    {
        return 'tamara';
    }

    /**
     * The HONEST capability table (design §2). Everything not listed here is false —
     * AbstractGateway's gate then throws UnsupportedCapability for the disclaimed
     * primitives (Authorize / CreateIntent / OffSession / SetupIntent / ManageCustomers
     * — Tamara is hosted-only BNPL; its authorise is webhook-triggered and order-id-keyed,
     * a DIFFERENT shape expressed via the SupportsOrderAuthorization side-interface, NOT
     * the synchronous initiation-time authorize(FlowContext) primitive), and ConfigValidator
     * fails a flow at boot if it requires one Tamara does not support (e.g.
     * pay_now/payment_intent → CreateIntent, authorize_capture/book_pay_later → Authorize).
     */
    public function supports(Capability $capability): bool
    {
        return match ($capability) {
            Capability::HostedCheckout,
            Capability::Capture,
            Capability::PartialCapture,
            Capability::Void,            // POST /orders/{id}/cancel — legal ONLY while authorised
            Capability::Refund,
            Capability::PartialRefund,
            Capability::Webhooks => true,
            default => false,
        };
    }

    /**
     * The initiation primitive (design §3.1, §8.2): POST {base}/checkout, then redirect
     * the customer to the returned hosted checkout page (checkout_url). A currency the
     * merchant did not enable fails fast as a config error BEFORE any HTTP (§8.1). The
     * ledger row is keyed on the returned order_id (the single axis); checkout_id rides
     * losslessly in raw().
     *
     * Eligibility declines are ASYNC on Tamara (surfaced as order status `declined` via
     * webhook/GET — research §2), so unlike Tabby there is NO 200-decline branch here; a
     * 400 Unsupported Country/Currency is a config error (§10), mostly pre-empted by the
     * currencies fast-fail.
     */
    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        $this->requireCapability(Capability::HostedCheckout);

        // §8.1 fast-fail: a non-enabled currency is a MISCONFIGURATION, not a decline.
        $currency = $ctx->amount->currency();
        if (! $this->config->allowsCurrency($currency)) {
            throw new GatewayConfigurationException(
                sprintf(
                    'Tamara is not enabled for currency [%s] — add it to payments.gateways.tamara.currencies (documented enum: %s).',
                    $currency,
                    implode('/', $this->config->currencies),
                ),
                ['gateway' => 'tamara', 'currency' => $currency, 'operation' => 'create_checkout_session'],
            );
        }

        $referenceId = $ctx->idempotencyKey !== '' ? $ctx->idempotencyKey : (string) Str::uuid();

        $response = $this->postJson('/checkout', $this->checkoutBody($ctx, $referenceId));

        if (! $response->successful()) {
            throw $this->errors->map(
                $response->status(),
                $this->body($response),
                ['operation' => 'checkout', 'reference' => $referenceId],
            );
        }

        $body = $this->body($response);

        return new GatewayResponse(
            gatewayReference: $this->scalar($body['order_id'] ?? null),
            status: PaymentStatus::Created,
            action: new RedirectAction(
                url: $this->scalar($body['checkout_url'] ?? null),
                method: 'GET',
                type: ActionType::Redirect,
            ),
            // Lossless: order_id + checkout_id + status ride here.
            raw: $body,
        );
    }

    /**
     * The post-approval merchant-authorise COMMAND (design §3, SupportsOrderAuthorization):
     * POST /orders/{order_id}/authorise (no body). Fired by the config-gated queued
     * reactor Listeners\AuthorizeApprovedOrder in reaction to the order_approved webhook.
     *
     * PURE outbound — it writes NOTHING to the local ledger; the LATER order_authorised
     * webhook (or a reconcile retrieve()) is the sole applier of Processing →
     * RequiresCapture. Idempotent-tolerant: an already-authorised / no-longer-authorisable
     * order 4xxes at Tamara → the ErrorMapper (operation='authorise') returns a
     * NON-retryable PaymentDeclinedException (`order_not_authorisable`) the reactor treats
     * as benign-final; a transport/5xx surfaces as a retryable GatewayUnavailableException
     * (the queue retries).
     */
    public function authorizeOrder(string $gatewayReference): GatewayResponse
    {
        $body = $this->post(
            '/orders/'.rawurlencode($gatewayReference).'/authorise',
            [],
            ['operation' => 'authorise', 'reference' => $gatewayReference],
        );

        // Informational only — the reactor NEVER applies this. State lands via the
        // order_authorised webhook.
        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            raw: $body,
        );
    }

    /**
     * Capture an authorised order (design §7.2): POST /payments/capture (order_id in the
     * BODY) THEN a REQUIRED follow-up GET /orders/{id}. The follow-up is not optional —
     * the capture response alone cannot say partial-vs-full, and applyLedger OVERLAYS
     * amountCaptured, so the driver MUST return the CUMULATIVE captured_amount (the order's
     * first-class field), never the increment.
     *
     *   - fully_captured      → Succeeded (PaymentManager emits PaymentCaptured);
     *   - partially_captured  → RequiresCapture (same-state; the row stays capturable).
     *
     * $amount null (full) → the remaining is resolved from a pre-retrieve
     * (total_amount − captured_amount). Gating is Tamara-side: a capture at `approved`
     * 4xxes → the ErrorMapper's capture_not_authorised decline (the machine does not
     * pre-block processing→succeeded — the gateway is the gate).
     */
    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        $this->requireCapability(Capability::Capture);

        $currency = $amount?->currency() ?? '';
        $captureAmount = $amount ?? $this->remainingCaptureAmount($gatewayReference);

        $captureResponse = $this->post(
            '/payments/capture',
            [
                'order_id' => $gatewayReference,
                'total_amount' => $this->majorMoneyPayload($captureAmount),
                // shipping_info is documented-required with an unrecovered shape (Open
                // Decision 2) — pinned to {shipped_at, shipping_company} from config.
                'shipping_info' => $this->shippingInfoPayload(),
            ],
            ['operation' => 'capture', 'reference' => $gatewayReference],
        );

        // The REQUIRED follow-up retrieve — the sole truth source for the CUMULATIVE
        // captured total AND the partial-vs-full outcome (design §7.2).
        $order = $this->retrieveOrder($gatewayReference);
        $orderCurrency = $this->orderCurrency($order);
        if ($orderCurrency !== '') {
            $currency = $orderCurrency;
        }

        $status = $this->status->fromOrderStatus(
            $this->scalar($order['status'] ?? null),
            ['gateway_reference' => $gatewayReference, 'operation' => 'capture'],
        );

        $raw = $order;
        $raw['capture'] = $captureResponse;

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: $status,
            amountCaptured: $this->amountObjectMoney($order, 'captured_amount', $currency),
            raw: $raw,
        );
    }

    /**
     * Release an authorised order (design §7.3): POST /orders/{id}/cancel with the FULL
     * remaining amount, THEN a follow-up GET /orders/{id}. The frozen no-amount signature
     * means void() is ALWAYS a full cancel → `canceled` → Canceled. The partial-cancel
     * `updated` outcome is UNREACHABLE through void() — it exists only via webhook/retrieve
     * observation of a merchant-portal partial cancel.
     *
     * A void at `approved` (before authorise) 4xxes at Tamara ("Cannot cancel orders in
     * approved state") → the ErrorMapper's SPECIFIC non-retryable cancel_not_authorised
     * decline ("authorise first / wait for the auto-authorise reactor"), never a generic
     * error (the machine allows processing→canceled — the gateway is the gate).
     */
    public function void(string $gatewayReference): GatewayResponse
    {
        $this->requireCapability(Capability::Void);

        $cancelResponse = $this->post(
            '/orders/'.rawurlencode($gatewayReference).'/cancel',
            ['total_amount' => $this->majorMoneyPayload($this->remainingCancelAmount($gatewayReference))],
            ['operation' => 'void', 'reference' => $gatewayReference],
        );

        $order = $this->retrieveOrder($gatewayReference);

        $status = $this->status->fromOrderStatus(
            $this->scalar($order['status'] ?? null),
            ['gateway_reference' => $gatewayReference, 'operation' => 'void'],
        );

        $raw = $order;
        $raw['cancel'] = $cancelResponse;

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: $status,
            raw: $raw,
        );
    }

    /**
     * Refund a captured order (design §7.4): POST /payments/simplified-refund/{id} —
     * POST-CAPTURE only, `comment` REQUIRED. Returns the INCREMENT of THIS call
     * (PaymentManager::refund accumulates cumulatively itself — contrast capture()'s
     * cumulative). $amount null (full) → the increment is captured_amount −
     * refunded_amount from one pre-retrieve.
     *
     * Gating is DOUBLE: the machine forbids requires_capture → refunded AND Tamara 4xxes
     * a pre-capture refund → the ErrorMapper's refund_not_captured decline.
     */
    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        $this->requireCapability(Capability::Refund);

        $increment = $amount ?? $this->remainingRefundAmount($gatewayReference);

        $refundResponse = $this->post(
            '/payments/simplified-refund/'.rawurlencode($gatewayReference),
            [
                'total_amount' => $this->majorMoneyPayload($increment),
                // comment is REQUIRED by Tamara; $reason is nullable → the driver default.
                'comment' => $reason ?? $this->refundComment($gatewayReference),
                // Correlation only — Tamara documents no idempotent behavior for it (honest
                // weaker claim). Deterministic so a retry of the same logical op is stable.
                'merchant_refund_id' => $this->derivedRefundId($gatewayReference, $amount),
            ],
            ['operation' => 'refund', 'reference' => $gatewayReference],
        );

        return new GatewayResponse(
            // The ORIGINAL order_id — the row key never changes (design §4).
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Refunded,
            amountRefunded: $increment,
            raw: $refundResponse,
        );
    }

    /**
     * The reconciliation primitive (design §6): GET {base}/orders/{id}, projected over
     * the order vocabulary. Queried by order_id (the single axis — no try-then-fallback).
     * A still-`new` order returns status null (a clean reconcile no-op, not a loud throw)
     * so an abandoned-but-not-yet-expired checkout is simply re-polled next sweep.
     */
    public function retrieve(string $gatewayReference): GatewayResponse
    {
        $order = $this->retrieveOrder($gatewayReference);

        return $this->projectOrder($order, $gatewayReference);
    }

    /**
     * Verify + retrieve + normalize a Tamara webhook delivery (design §6.1). The parser
     * VERIFIES the tamaraToken JWT and resolves order_id (a bad/absent JWT throws
     * WebhookSignatureException → ingress 400, state untouched); this gateway then does
     * the OUTBOUND GET /orders/{id} and hands the retrieved order to the parser's single
     * normalize owner. Returns ?NormalizedEvent — a `new` order is 200-ignored (null).
     *
     * @param  array<string, mixed>  $headers
     */
    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        $this->requireCapability(Capability::Webhooks);

        // Verify the JWT + resolve the GET key (throws WebhookSignatureException on
        // any verify failure — the security boundary, BEFORE any outbound call).
        $orderId = $this->parser->resolveWebhookOrderId($payload, $headers);

        // The retrieve is the truth source (the webhook body is only a signal). This
        // runs BEFORE the ingest transaction, so the outbound read holds no lock.
        $order = $this->retrieveOrder($orderId);

        return $this->parser->fromOrder($order);
    }

    /**
     * Confirm a payment from the browser return (design §6.3) — RETRIEVE-BASED, no JWT,
     * no repository coupling (Tamara has a first-class by-reference GET). Tamara does not
     * sign redirects, so the integrity signal is the server-side retrieve.
     *
     *   - ?order_id (any casing) present → GET /orders/{order_id};
     *   - else the baked ?tamara_ref → GET /merchants/orders/reference-id/{ref};
     *   - else null (unconfirmable → ingress 200-ignore);
     *   - a Tamara "not found" 4xx → WebhookSignatureException (a forged id must not 200
     *     → ingress 400); a transport failure → GatewayUnavailableException propagates
     *     (the webhook remains authoritative);
     *   - normalized via the SAME parser owner as the webhook → the return collapses onto
     *     the webhook's dedupe slot.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function parseReturn(array $query, array $headers): ?NormalizedEvent
    {
        $orderId = $this->queryValue($query, ['order_id', 'orderid']);
        $reference = $this->queryValue($query, ['tamara_ref']);

        if ($orderId === '' && $reference === '') {
            return null;
        }

        try {
            $order = $orderId !== ''
                ? $this->retrieveOrder($orderId)
                : $this->retrieveOrderByReference($reference);
        } catch (GatewayUnavailableException $e) {
            // Transport / 5xx — the webhook remains authoritative; let it propagate.
            throw $e;
        } catch (PaymentException $e) {
            // Not found / invalid id: an unconfirmable (or forged) id must never 200 —
            // surface it as a signature-class failure (ingress 400).
            throw WebhookSignatureException::for('tamara', 'unconfirmable_return', [], $e);
        }

        return $this->parser->fromOrder($order);
    }

    /**
     * The Create-Checkout request body (design §8.2 — the 3-tier zero-code builder).
     * Tier 1: synthesized defaults; Tier 2: the one-time tamara.defaults config block
     * fills placeholders the FlowContext does not carry (phone_number, shipping_address,
     * …); Tier 3: per-charge gatewayOptions merged shallowly, with the PROTECTED
     * driver-owned keys re-asserted AFTER the merge (money + order_reference_id +
     * merchant_url can never be hijacked).
     *
     * @return array<string, mixed>
     */
    private function checkoutBody(FlowContext $ctx, string $referenceId): array
    {
        $defaults = $this->config->defaults;
        $currency = $ctx->amount->currency();
        $amountObject = $this->majorMoneyPayload($ctx->amount);
        // Zero shipping/tax through the SAME serialization owner so every amount on the
        // wire carries the exact-scale string ("0.00" SAR/AED, "0.000" BHD/KWD/OMR) —
        // never a scale-inconsistent bare "0" (one money owner; no float).
        $zero = $this->majorMoneyPayload(Money::ofMinor(0, $currency));
        $countryCode = $this->countryCode($defaults, $currency);
        [$firstName, $lastName] = $this->consumerName($ctx, $defaults);

        // Tier 1 synthesized (Tier 2 config defaults fill blanks).
        $body = [
            'total_amount' => $amountObject,
            'shipping_amount' => $zero,
            'tax_amount' => $zero,
            'order_reference_id' => $referenceId,
            'country_code' => $countryCode,
            'description' => $this->stringDefault($defaults, 'description', 'Order payment'),
            'locale' => $this->stringDefault($defaults, 'locale', 'en_US'),
            'consumer' => [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $this->consumerEmail($ctx, $defaults),
                'phone_number' => $this->stringDefault($defaults, 'phone_number'),
            ],
            'items' => [[
                'name' => $this->stringDefault($defaults, 'item_name', 'Order'),
                'type' => $this->stringDefault($defaults, 'item_type', 'Physical'),
                'reference_id' => $referenceId,
                'sku' => $referenceId,
                'quantity' => 1,
                'unit_price' => $amountObject,
                'total_amount' => $amountObject,
            ]],
            'shipping_address' => $this->shippingAddress($defaults, $countryCode),
        ];

        // Tier 3 merge: every gatewayOptions key shallow-replaces its synthesized node
        // (real consumer / address / items / payment_type / instalments / risk_assessment
        // for production approval rates).
        foreach ($ctx->gatewayOptions as $key => $value) {
            $body[$key] = $value;
        }

        // PROTECTED driver-owned keys — re-asserted AFTER the merge so no override wins.
        $body['total_amount'] = $amountObject;
        $body['shipping_amount'] = $zero;
        $body['tax_amount'] = $zero;
        $body['order_reference_id'] = $referenceId;
        $body['merchant_url'] = $this->merchantUrls($ctx, $referenceId);

        return $body;
    }

    /**
     * Split the customer name on the first space → [first, last]; fall back to
     * defaults.first_name/last_name, then 'Customer'/'.' (Tamara requires both — design
     * §8.2 Tier 1/2).
     *
     * @param  array<string, mixed>  $defaults
     * @return array{0: string, 1: string}
     */
    private function consumerName(FlowContext $ctx, array $defaults): array
    {
        $customer = $ctx->customer;
        $name = $customer !== null ? trim((string) $customer->name) : '';

        if ($name !== '') {
            $parts = preg_split('/\s+/', $name, 2) ?: [];
            $first = $parts[0] ?? '';
            $last = $parts[1] ?? '';

            if ($first !== '') {
                return [$first, $last !== '' ? $last : $this->stringDefault($defaults, 'last_name', '.')];
            }
        }

        return [
            $this->stringDefault($defaults, 'first_name', 'Customer'),
            $this->stringDefault($defaults, 'last_name', '.'),
        ];
    }

    /**
     * consumer.email ← customer.email ?? defaults.consumer_email (design §8.2).
     *
     * @param  array<string, mixed>  $defaults
     */
    private function consumerEmail(FlowContext $ctx, array $defaults): string
    {
        $customer = $ctx->customer;
        if ($customer !== null && $customer->email !== null && $customer->email !== '') {
            return $customer->email;
        }

        return $this->stringDefault($defaults, 'consumer_email');
    }

    /**
     * country_code ← defaults.country_code ?? the currency→country map (design §8.1).
     *
     * @param  array<string, mixed>  $defaults
     */
    private function countryCode(array $defaults, string $currency): string
    {
        $configured = $this->stringDefault($defaults, 'country_code');
        if ($configured !== '') {
            return strtoupper($configured);
        }

        return self::CURRENCY_COUNTRY[strtoupper($currency)] ?? '';
    }

    /**
     * shipping_address ← defaults.shipping_address (line1/line2/city/region/postal_code),
     * with country_code defaulting to the derived country (design §8.1/§8.2).
     *
     * @param  array<string, mixed>  $defaults
     * @return array<string, string>
     */
    private function shippingAddress(array $defaults, string $countryCode): array
    {
        $shipping = is_array($defaults['shipping_address'] ?? null) ? $defaults['shipping_address'] : [];

        $addressCountry = $this->stringDefault($shipping, 'country_code');

        return [
            'first_name' => $this->stringDefault($shipping, 'first_name'),
            'last_name' => $this->stringDefault($shipping, 'last_name'),
            'line1' => $this->stringDefault($shipping, 'line1'),
            'line2' => $this->stringDefault($shipping, 'line2'),
            'city' => $this->stringDefault($shipping, 'city'),
            'region' => $this->stringDefault($shipping, 'region'),
            'postal_code' => $this->stringDefault($shipping, 'postal_code'),
            'country_code' => $addressCountry !== '' ? strtoupper($addressCountry) : $countryCode,
        ];
    }

    /**
     * The driver-OWNED merchant_url block (design §8.2): success = returnUrl;
     * failure/cancel = cancelUrl ?? returnUrl; notification = defaults.notification_url ??
     * {app}/{webhooks.prefix}/tamara. Every browser URL carries a baked
     * `tamara_ref={order_reference_id}` so parseReturn() can recover the order by
     * reference (belt-and-braces beside whatever Tamara appends).
     *
     * @return array<string, string>
     */
    private function merchantUrls(FlowContext $ctx, string $referenceId): array
    {
        $success = $ctx->returnUrl ?? '';
        $cancelFailure = $ctx->cancelUrl ?? $ctx->returnUrl ?? '';

        return [
            'success' => $success !== '' ? $this->bakeRef($success, $referenceId) : '',
            'failure' => $cancelFailure !== '' ? $this->bakeRef($cancelFailure, $referenceId) : '',
            'cancel' => $cancelFailure !== '' ? $this->bakeRef($cancelFailure, $referenceId) : '',
            'notification' => $this->notificationUrl(),
        ];
    }

    /**
     * The absolute webhook URL Tamara POSTs to — defaults.notification_url ?? the package
     * webhook route for this driver, built from the configured prefix.
     */
    private function notificationUrl(): string
    {
        $configured = $this->stringDefault($this->config->defaults, 'notification_url');
        if ($configured !== '') {
            return $configured;
        }

        $prefix = trim((string) config('payments.webhooks.prefix', 'payments/webhook'), '/');

        return URL::to($prefix.'/tamara');
    }

    /**
     * Append `tamara_ref={order_reference_id}` to a URL, query-string-aware (the Tabby
     * bakeRef precedent).
     */
    private function bakeRef(string $url, string $referenceId): string
    {
        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.'tamara_ref='.rawurlencode($referenceId);
    }

    /**
     * The capture shipping_info block (Open Decision 2): {shipped_at, shipping_company}
     * from config — the minimal documented-required shape.
     *
     * @return array<string, string>
     */
    private function shippingInfoPayload(): array
    {
        return [
            'shipped_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
            'shipping_company' => $this->stringDefault($this->config->defaults, 'shipping_company', 'N/A'),
        ];
    }

    /**
     * The default refund comment when the caller passes no $reason (design §7.4):
     * defaults.refund_comment ?? "Refund for order {order_id}".
     */
    private function refundComment(string $gatewayReference): string
    {
        $configured = $this->stringDefault($this->config->defaults, 'refund_comment');

        return $configured !== '' ? $configured : 'Refund for order '.$gatewayReference;
    }

    /**
     * A deterministic merchant_refund_id (design §7.4) — correlation only. The amount
     * component is the minor units, or 'full' for a null (full) refund so a retry of the
     * same logical op stays stable.
     */
    private function derivedRefundId(string $gatewayReference, ?Money $amount): string
    {
        $component = $amount?->minorUnits() ?? 'full';

        return 'gp_'.hash('sha256', 'refund:'.$gatewayReference.':'.$component);
    }

    /**
     * The full-capture remaining amount (design §7.2): one pre-retrieve resolves
     * total_amount − captured_amount as an exact-scale Money; falls back to the order
     * total when the subtraction is unresolvable.
     */
    private function remainingCaptureAmount(string $gatewayReference): Money
    {
        $order = $this->retrieveOrder($gatewayReference);
        $currency = $this->orderCurrency($order);
        $total = $this->amountObjectMoney($order, 'total_amount', $currency);

        if ($total === null) {
            throw new GatewayConfigurationException(
                'Tamara: cannot resolve the full-capture amount — the order carries no total_amount.',
                ['gateway' => 'tamara', 'operation' => 'capture', 'reference' => $gatewayReference],
            );
        }

        $captured = $this->amountObjectMoney($order, 'captured_amount', $currency);

        return $captured !== null ? $this->nonNegative($total, $captured) : $total;
    }

    /**
     * The full-cancel remaining amount (design §7.3): total_amount − captured_amount −
     * canceled_amount (the still-authorised amount). Falls back to the order total.
     */
    private function remainingCancelAmount(string $gatewayReference): Money
    {
        $order = $this->retrieveOrder($gatewayReference);
        $currency = $this->orderCurrency($order);
        $total = $this->amountObjectMoney($order, 'total_amount', $currency);

        if ($total === null) {
            throw new GatewayConfigurationException(
                'Tamara: cannot resolve the cancel amount — the order carries no total_amount.',
                ['gateway' => 'tamara', 'operation' => 'void', 'reference' => $gatewayReference],
            );
        }

        $captured = $this->amountObjectMoney($order, 'captured_amount', $currency);
        $canceled = $this->amountObjectMoney($order, 'canceled_amount', $currency);

        $remaining = $total;
        if ($captured !== null) {
            $remaining = $this->nonNegative($remaining, $captured);
        }
        if ($canceled !== null) {
            $remaining = $this->nonNegative($remaining, $canceled);
        }

        return $remaining;
    }

    /**
     * The full-refund INCREMENT (design §7.4): captured_amount − refunded_amount from one
     * retrieve. Contrast capture's cumulative — the manager accumulates this increment.
     */
    private function remainingRefundAmount(string $gatewayReference): Money
    {
        $order = $this->retrieveOrder($gatewayReference);
        $currency = $this->orderCurrency($order);
        $captured = $this->amountObjectMoney($order, 'captured_amount', $currency);

        if ($captured === null) {
            throw new GatewayConfigurationException(
                'Tamara: cannot resolve the full-refund amount — the order carries no captured_amount.',
                ['gateway' => 'tamara', 'operation' => 'refund', 'reference' => $gatewayReference],
            );
        }

        $refunded = $this->amountObjectMoney($order, 'refunded_amount', $currency);

        return $refunded !== null ? $this->nonNegative($captured, $refunded) : $captured;
    }

    /**
     * $a − $b, floored at zero (never a negative amount on the wire).
     */
    private function nonNegative(Money $a, Money $b): Money
    {
        $remaining = $a->minus($b);

        return $remaining->minorUnits() < 0 ? Money::ofMinor(0, $a->currency()) : $remaining;
    }

    /**
     * Project a retrieved order onto a GatewayResponse for reconciliation (design §6) —
     * the ONE owner of the retrieve status + amount ledger. A still-`new` order yields a
     * null status so the reconcile sweep cleanly no-ops it.
     *
     * @param  array<string, mixed>  $order
     */
    private function projectOrder(array $order, string $fallbackReference): GatewayResponse
    {
        $reference = $this->scalar($order['order_id'] ?? null);
        if ($reference === '') {
            $reference = $fallbackReference;
        }

        $rawStatus = $this->scalar($order['status'] ?? null);
        $currency = $this->orderCurrency($order);

        if ($this->status->isIgnorableStatus($rawStatus)) {
            // A still-`new` order carries nothing to apply — reconcile no-ops on null.
            return new GatewayResponse(gatewayReference: $reference, raw: $order);
        }

        $status = $this->status->fromOrderStatus($rawStatus, [
            'gateway_reference' => $reference,
            'operation' => 'retrieve',
        ]);

        $captured = $this->amountObjectMoney($order, 'captured_amount', $currency);
        $refunded = $this->amountObjectMoney($order, 'refunded_amount', $currency);

        return new GatewayResponse(
            gatewayReference: $reference,
            status: $status,
            amountAuthorized: $status === PaymentStatus::RequiresCapture
                ? $this->authorizedMoney($order, $currency)
                : null,
            amountCaptured: $captured,
            amountRefunded: $refunded,
            raw: $order,
        );
    }

    /**
     * The currently-held (authorised) amount = total_amount − canceled_amount, for the
     * RequiresCapture projection. Null when total is unresolvable.
     *
     * @param  array<string, mixed>  $order
     */
    private function authorizedMoney(array $order, string $currency): ?Money
    {
        $total = $this->amountObjectMoney($order, 'total_amount', $currency);
        if ($total === null) {
            return null;
        }

        $canceled = $this->amountObjectMoney($order, 'canceled_amount', $currency);

        return $canceled !== null ? $this->nonNegative($total, $canceled) : $total;
    }

    /**
     * GET {base}/orders/{id} → the decoded order, or the ErrorMapper's package exception
     * on a non-retryable 4xx (transport / 5xx / 429 already became
     * GatewayUnavailableException inside SendsHttpRequests).
     *
     * @return array<string, mixed>
     */
    private function retrieveOrder(string $orderId): array
    {
        $response = $this->get('/orders/'.rawurlencode($orderId));

        if (! $response->successful()) {
            throw $this->errors->map(
                $response->status(),
                $this->body($response),
                ['operation' => 'retrieve', 'reference' => $orderId],
            );
        }

        return $this->body($response);
    }

    /**
     * GET {base}/merchants/orders/reference-id/{ref} → the decoded order (the
     * by-reference return-channel recovery, design §6.3).
     *
     * @return array<string, mixed>
     */
    private function retrieveOrderByReference(string $reference): array
    {
        $response = $this->get('/merchants/orders/reference-id/'.rawurlencode($reference));

        if (! $response->successful()) {
            throw $this->errors->map(
                $response->status(),
                $this->body($response),
                ['operation' => 'retrieve', 'reference' => $reference],
            );
        }

        return $this->body($response);
    }

    /**
     * A Bearer POST (checkout / authorise / capture / cancel / refund) → the decoded 2xx
     * body, or the ErrorMapper's package exception on a non-retryable 4xx. NOT used by the
     * createCheckoutSession() body path (which needs the raw Response to branch).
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
     * base URL + single-scheme Bearer auth + timeout (design §1). Every call still rides
     * SendsHttpRequests (the retryable 5xx/429/transport split).
     */
    protected function http(): PendingRequest
    {
        return Http::asJson()
            ->acceptJson()
            ->baseUrl($this->config->baseUrl)
            ->withToken($this->config->apiToken)
            ->timeout($this->config->timeout);
    }

    /**
     * The upper-cased order currency — total_amount.currency first, then a top-level
     * `currency`. '' when unresolvable.
     *
     * @param  array<string, mixed>  $order
     */
    private function orderCurrency(array $order): string
    {
        $total = $order['total_amount'] ?? null;
        if (is_array($total)) {
            $currency = $this->scalar($total['currency'] ?? null);
            if ($currency !== '') {
                return strtoupper($currency);
            }
        }

        return strtoupper($this->scalar($order['currency'] ?? null));
    }

    /**
     * Money::of a first-class {amount, currency} order field (captured_amount /
     * refunded_amount / total_amount / canceled_amount). Null when absent / non-object /
     * currency-less / over-precise (reconcile then supplies truth).
     *
     * @param  array<string, mixed>  $order
     */
    private function amountObjectMoney(array $order, string $key, string $currency): ?Money
    {
        $node = $order[$key] ?? null;
        if (! is_array($node) || $currency === '') {
            return null;
        }

        $amount = $node['amount'] ?? null;
        if (! is_scalar($amount)) {
            return null;
        }

        try {
            return Money::of((string) $amount, $currency);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Read a query value case-insensitively across a set of candidate keys. '' when
     * absent/non-scalar.
     *
     * @param  array<string, mixed>  $query
     * @param  list<string>  $keys  lower-cased candidate names
     */
    private function queryValue(array $query, array $keys): string
    {
        foreach ($query as $key => $value) {
            if (in_array(strtolower((string) $key), $keys, true)) {
                return is_scalar($value) ? (string) $value : '';
            }
        }

        return '';
    }

    /**
     * A config-defaults string with a fallback (design §8.2 Tier 2).
     *
     * @param  array<string, mixed>  $defaults
     */
    private function stringDefault(array $defaults, string $key, string $fallback = ''): string
    {
        $value = $defaults[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : $fallback;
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
