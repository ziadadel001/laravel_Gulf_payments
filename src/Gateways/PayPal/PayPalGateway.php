<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\PayPal;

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
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\AbstractGateway;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The PayPal (global — Orders v2 hosted approve-redirect) driver — the package's TENTH and
 * FINAL gateway, and its FIRST truly global one (design §2, §5). It extends AbstractGateway
 * (so every disclaimed primitive inherits the capability-gated UnsupportedCapability throw) and
 * implements BOTH SupportsReturnConfirmation (the retrieve-confirmed browser return) AND the
 * SupportsOrderAuthorization side-interface (the post-approval merchant capture/authorize
 * COMMAND, REUSED from the shipped Tamara seam). The frozen GatewayDriver contract,
 * RedirectAction, ActionType, NormalizedEvent, PaymentStateMachine, and the WebhookController
 * ingress are all BYTE-IDENTICAL.
 *
 * ── Posture ────────────────────────────────────────────────────────────────────
 * create order → `approve` link redirect → buyer approves → order_approved lands `Processing`
 * → the config-gated queued reactor (Listeners\AuthorizeApprovedOrder, registered in the CORE
 * provider) fires authorizeOrder() → PAYMENT.CAPTURE.COMPLETED lands `Succeeded`. The AUTHORIZE
 * flow instead lands `RequiresCapture` and captures on fulfilment.
 *
 * ── Auth (design §1) — the package's FIRST OAuth Bearer credential ────────────
 * There is no static key: PayPalTokenProvider mints + caches a short-lived Bearer access token
 * from the client_id/secret. Every business call rides sendAuthed() — it attaches the Bearer and
 * retries ONCE on a 401 with a force-refreshed token (a second 401 is a config error). All calls
 * still ride Concerns\SendsHttpRequests (the retryable 5xx/429/transport → GatewayUnavailable
 * split). No SDK — zero new Composer dependencies.
 *
 * ── Reference model (design §0.7/§4.1) — single-axis order id, no re-keying ────
 * gatewayReference is ALWAYS the order id, returned SYNCHRONOUSLY by the create call and
 * carried on every channel. capture()/void()/refund() take the order id and resolve the nested
 * authorization/capture id from a GET /v2/checkout/orders/{id} at call time (the id ride in
 * `raw`, never the ledger key). alternateReferences is ALWAYS [] → byte-identical ingress.
 *
 * ── Amounts are MAJOR-unit decimal STRINGS (design §6.5) ──────────────────────
 * paypalMoney() emits {"currency_code","value"} where value is brick's exact-scale decimal
 * ("100.00" USD, "500" JPY), NEVER a float, NEVER minor ints. HUF/TWD are PayPal-zero-decimal
 * but ISO-2dp → excluded from the default allow-list; if enabled, a sub-unit amount fails LOUD.
 *
 * ── Capture-cumulative vs refund-increment ASYMMETRY (design §6.2/§6.4) ───────
 * capture() returns the CUMULATIVE captured total (from the REQUIRED follow-up GET) because
 * PaymentTransitioner::applyLedger OVERLAYS amountCaptured (SETs, never accumulates). refund()
 * returns the INCREMENT of THIS call because PaymentManager::refund accumulates. Do NOT confuse.
 */
final class PayPalGateway extends AbstractGateway implements SupportsOrderAuthorization, SupportsReturnConfirmation
{
    /**
     * Currencies PayPal treats as ZERO-decimal though ISO-4217 says 2dp (design §0.10/§6.5).
     * Excluded from the default allow-list; if a merchant enables one, paypalMoney() rejects a
     * sub-unit amount LOUD rather than silently mis-sending "100.00" for a whole-unit currency.
     *
     * @var list<string>
     */
    private const ZERO_DECIMAL_CURRENCIES = ['HUF', 'TWD'];

    public function __construct(
        private readonly PayPalConfig $config,
        private readonly PayPalTokenProvider $tokens,
        private readonly PayPalStatusMapper $status,
        private readonly PayPalErrorMapper $errors,
        private readonly PayPalWebhookParser $parser,
        private readonly PayPalWebhookVerifier $verifier,
    ) {}

    public function name(): string
    {
        return 'paypal';
    }

    /**
     * The HONEST capability table (design §2). Everything not listed is false — AbstractGateway's
     * gate then throws UnsupportedCapability for the disclaimed primitives (CreateIntent — no
     * client_secret/inline-confirm, and Orders-create ≡ createCheckoutSession; plus the disclaimed
     * OffSession / ManageCustomers / SetupIntent / NativeEventDedup), and ConfigValidator boot-
     * rejects a flow requiring one PayPal does not support. ThreeDSecure is a truthful declaration
     * (PayPal's SCA is folded into the hosted approval); it has no dedicated primitive to gate.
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
            Capability::ThreeDSecure,      // PayPal's own SCA folded into the hosted approval
            Capability::NativeIdempotency, // the PayPal-Request-Id header
            Capability::Webhooks => true,  // RSA/certificate verify (PayPalWebhookVerifier)
            default => false,
        };
    }

    /**
     * Hosted checkout (design §6.1): POST /v2/checkout/orders (intent CAPTURE) → the `approve`
     * link redirect. The row stays `Created` while the redirect is pending; the buyer approves,
     * and the queued reactor captures. A currency the merchant did not enable fails fast BEFORE
     * any HTTP (a MISCONFIGURATION, not a decline).
     */
    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        $this->requireCapability(Capability::HostedCheckout);

        return $this->createOrder($ctx, 'CAPTURE', 'create_checkout_session');
    }

    /**
     * Authorize (design §2/§6.1): the same create with intent AUTHORIZE → the approve redirect.
     * The 29-day hold is created post-approval by the §5 reactor (POST /orders/{id}/authorize).
     */
    public function authorize(FlowContext $ctx): GatewayResponse
    {
        $this->requireCapability(Capability::Authorize);

        return $this->createOrder($ctx, 'AUTHORIZE', 'authorize');
    }

    /**
     * Capture (design §6.2) — intent-branched, with a REQUIRED follow-up GET. A CAPTURE-intent
     * order captures FULL only (POST /orders/{id}/capture; a non-null $amount ≠ the order total
     * is a loud config error — partial capture is the AUTHORIZE path's feature). An AUTHORIZE-
     * intent order resolves the authorization id and captures it (partial via {amount,
     * final_capture:false}, full via {final_capture:true}). The follow-up GET is not optional:
     * applyLedger OVERLAYS amountCaptured, so the driver returns the CUMULATIVE captured total.
     *
     * @param  string  $gatewayReference  the order id (UNCHANGED — never re-keyed)
     */
    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        $this->requireCapability(Capability::Capture);
        $ctx = ['operation' => 'capture', 'reference' => $gatewayReference];

        $order = $this->getOrder($gatewayReference, $ctx);
        $intent = $this->intent($order);

        if ($intent === 'AUTHORIZE') {
            $authId = $this->authorizationId($order);
            if ($authId === '') {
                throw new PaymentDeclinedException(
                    'PayPal has no authorization to capture — the order is not yet approved/authorized.',
                    declineCode: 'capture_not_authorized',
                    context: $ctx + ['gateway' => 'paypal'],
                );
            }

            $body = $amount !== null
                ? ['amount' => $this->paypalMoney($amount), 'final_capture' => false]
                : ['final_capture' => true];

            $captureResponse = $this->postAuthed(
                '/v2/payments/authorizations/'.rawurlencode($authId).'/capture',
                $body,
                $this->derivedIdempotencyHeader('capture', $gatewayReference, $amount),
                $ctx,
            );
        } else {
            // CAPTURE intent — the order-capture is FULL only (it takes no amount).
            if ($amount !== null && $amount->minorUnits() !== $this->orderTotalMinor($order)) {
                throw new GatewayConfigurationException(
                    'PayPal cannot partially capture a CAPTURE-intent order; partial capture is only '
                    .'available on the AUTHORIZE flow (create the order with authorize(), not '
                    .'createCheckoutSession()).',
                    $ctx + ['gateway' => 'paypal'],
                );
            }

            $captureResponse = $this->postAuthed(
                '/v2/checkout/orders/'.rawurlencode($gatewayReference).'/capture',
                new \stdClass, // an empty JSON body {} — the order-capture takes no fields
                $this->derivedIdempotencyHeader('capture', $gatewayReference, $amount),
                $ctx,
            );
        }

        // The REQUIRED follow-up — the SOLE truth source for the CUMULATIVE captured total AND
        // the fully-vs-partially-captured outcome (design §6.2).
        $refreshed = $this->getOrder($gatewayReference, $ctx);
        $status = $this->status->fromOrder($refreshed, $ctx) ?? PaymentStatus::Processing;
        $currency = $this->orderCurrency($refreshed);
        $cumulativeMinor = $this->status->cumulativeCapturedMinor($refreshed);

        $raw = $refreshed;
        $raw['capture'] = $captureResponse;
        $captureId = $this->extractCaptureId($captureResponse);
        if ($captureId !== '') {
            $raw['capture_id'] = $captureId; // the nested capture id, for observability (§4.1)
        }

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: $status,
            amountCaptured: $currency !== '' ? Money::ofMinor($cumulativeMinor, $currency) : null,
            raw: $raw,
        );
    }

    /**
     * Void (design §6.3): release an un-captured AUTHORIZE hold via POST
     * /v2/payments/authorizations/{auth}/void (204) → Canceled. A CAPTURE-intent order (nothing
     * held — PayPal has no order-cancel) or an already-captured authorization is a DISTINCT
     * non-retryable decline: a captured payment is reversed via refund(), not void().
     *
     * @param  string  $gatewayReference  the order id
     */
    public function void(string $gatewayReference): GatewayResponse
    {
        $this->requireCapability(Capability::Void);
        $ctx = ['operation' => 'void', 'reference' => $gatewayReference];

        $order = $this->getOrder($gatewayReference, $ctx);

        if ($this->intent($order) !== 'AUTHORIZE') {
            throw new PaymentDeclinedException(
                'PayPal cannot void a CAPTURE-intent order — nothing is held. Reverse a captured '
                .'payment via refund().',
                declineCode: 'void_requires_authorization',
                context: $ctx + ['gateway' => 'paypal'],
            );
        }

        $authId = $this->voidableAuthorizationId($order);
        if ($authId === '') {
            throw new PaymentDeclinedException(
                'PayPal authorization is not voidable (already captured, voided, or none held). '
                .'Reverse a captured payment via refund().',
                declineCode: 'void_already_captured',
                context: $ctx + ['gateway' => 'paypal'],
            );
        }

        $response = $this->sendAuthed('POST', '/v2/payments/authorizations/'.rawurlencode($authId).'/void', [
            'headers' => $this->derivedIdempotencyHeader('void', $gatewayReference, null),
        ]);

        if (! $response->successful()) {
            throw $this->errors->map($response->status(), $this->body($response), $ctx);
        }

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Canceled,
            raw: $this->body($response),
        );
    }

    /**
     * Refund (design §6.4): resolve the refundable capture id, then POST
     * /v2/payments/captures/{cap}/refund — an empty body for a full refund, {amount,
     * note_to_payer} for a partial. Returns the INCREMENT of THIS call ($amount ?? the resolved
     * full remaining) — PaymentManager::refund accumulates and re-derives Refunded-vs-
     * PartiallyRefunded (contrast capture()'s CUMULATIVE). gatewayReference stays the input order
     * id (the refund id rides in raw).
     *
     * @param  string  $gatewayReference  the order id
     */
    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        $this->requireCapability(Capability::Refund);
        $ctx = ['operation' => 'refund', 'reference' => $gatewayReference];

        $order = $this->getOrder($gatewayReference, $ctx);
        $captureId = $this->refundableCaptureId($order);
        if ($captureId === '') {
            throw new PaymentDeclinedException(
                'PayPal has no captured payment to refund on this order.',
                declineCode: 'refund_not_captured',
                context: $ctx + ['gateway' => 'paypal'],
            );
        }

        $currency = $this->orderCurrency($order);

        if ($amount !== null) {
            $body = ['amount' => $this->paypalMoney($amount)];
            $note = $reason ?? $this->stringDefault('note_to_payer');
            if ($note !== '') {
                $body['note_to_payer'] = $note;
            }
            $increment = $amount;
        } else {
            // Full refund: an EMPTY payload ({}). The increment is the still-unrefunded total.
            $body = [];
            $capturedMinor = $this->status->cumulativeCapturedMinor($order);
            $refundedMinor = $this->status->cumulativeRefundedMinor($order) ?? 0;
            $remainingMinor = max(0, $capturedMinor - $refundedMinor);
            $increment = $currency !== '' ? Money::ofMinor($remainingMinor, $currency) : null;
        }

        $refundResponse = $this->postAuthed(
            '/v2/payments/captures/'.rawurlencode($captureId).'/refund',
            $body === [] ? new \stdClass : $body,
            $this->derivedIdempotencyHeader('refund', $gatewayReference, $amount),
            $ctx,
        );

        return new GatewayResponse(
            gatewayReference: $gatewayReference, // the INPUT order id — the row key never changes
            status: PaymentStatus::Refunded,
            amountRefunded: $increment,          // the INCREMENT of THIS call (§6.4)
            raw: $refundResponse,
        );
    }

    /**
     * Retrieve (design §6.5): GET /v2/checkout/orders/{id}, projected through the same mapper —
     * status, cumulative captured, cumulative refunded (when resolvable). Not capability-gated
     * (the base default throws). A still-initiating order projects a null status (a clean
     * reconcile no-op, not a loud throw).
     */
    public function retrieve(string $gatewayReference): GatewayResponse
    {
        $this->assertConfigured('retrieve');

        return $this->projectOrder($this->getOrder($gatewayReference, ['operation' => 'retrieve', 'reference' => $gatewayReference]), $gatewayReference);
    }

    /**
     * The post-approval merchant COMMAND (design §5.2, SupportsOrderAuthorization): GET the order
     * and branch on ITS OWN intent — CAPTURE → POST /orders/{id}/capture; AUTHORIZE → POST
     * /orders/{id}/authorize. Fired by the config-gated queued reactor in reaction to
     * order_approved.
     *
     * PURE outbound — it writes NOTHING to the local ledger; the LATER PAYMENT.CAPTURE.COMPLETED
     * / PAYMENT.AUTHORIZATION.CREATED webhook (or a reconcile retrieve()) is the sole applier, so
     * PaymentCaptured/PaymentAuthorized fires exactly once. Idempotent-tolerant: an
     * ORDER_ALREADY_CAPTURED / ORDER_NOT_APPROVED / already-authorized 4xx → the ErrorMapper's
     * non-retryable PaymentDeclinedException (the reactor catches it benignly); transport/5xx →
     * a retryable GatewayUnavailableException (the queue retries). A DERIVED PayPal-Request-Id
     * collapses repeated reactor invocations inside PayPal's native idempotency window too.
     */
    public function authorizeOrder(string $gatewayReference): GatewayResponse
    {
        $ctx = ['operation' => 'authorize_order', 'reference' => $gatewayReference];

        $order = $this->getOrder($gatewayReference, $ctx);

        $path = $this->intent($order) === 'AUTHORIZE'
            ? '/v2/checkout/orders/'.rawurlencode($gatewayReference).'/authorize'
            : '/v2/checkout/orders/'.rawurlencode($gatewayReference).'/capture';

        // A DERIVED PayPal-Request-Id so repeated reactor invocations collapse natively (§5.2/§6.6).
        $headers = ['PayPal-Request-Id' => 'gp_'.substr(hash('sha256', 'order_authorization:'.$gatewayReference), 0, 40)];

        // PURE outbound command — NO ledger write. The reactor NEVER applies this result; state
        // lands via the later webhook / reconcile retrieve().
        $body = $this->postAuthed($path, new \stdClass, $headers, $ctx);

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            raw: $body,
        );
    }

    /**
     * Verify + resolve + retrieve + normalize a PayPal webhook delivery (design §4.2). The
     * verifier throws WebhookSignatureException on any verification failure (the security
     * boundary, BEFORE any outbound call → ingress 400). The parser resolves the order id (an
     * unresolvable / uninteresting type → null → 200-ignore); this gateway then does the OUTBOUND
     * GET /orders/{id} (the truth source) and hands the retrieved order to the parser's single
     * normalize owner. The read is safe because parseWebhook runs BEFORE the ingest transaction —
     * it holds no lock (the shipped Tamara precedent).
     *
     * @param  array<string, mixed>  $headers
     */
    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        $this->requireCapability(Capability::Webhooks);

        // §3 — throws WebhookSignatureException → 400 (state untouched).
        $this->verifier->verify($payload, $headers);

        /** @var mixed $decoded */
        $decoded = json_decode($payload, true);
        $event = is_array($decoded) ? $decoded : [];

        $orderId = $this->parser->resolveOrderId($event);
        if ($orderId === null || $orderId === '') {
            return null; // 200-ignore; the reconcile sweep self-heals
        }

        $order = $this->getOrder($orderId, ['operation' => 'webhook', 'reference' => $orderId]);

        return $this->parser->fromOrder($order);
    }

    /**
     * Confirm a payment from the browser return (design §4.4) — RETRIEVE-CONFIRMED, gateway-side
     * id, no repository coupling. PayPal redirects to return_url?token={order id}&PayerID=… (the
     * return is UNSIGNED — the server-side GET IS the integrity check). PayerID is never trusted.
     *
     *   - no `token` (case-insensitive; `orderId`/`orderID` fallback) → null (200-ignore);
     *   - transport / 5xx → GatewayUnavailableException propagates (the webhook stays authoritative);
     *   - a PayPal 404 / invalid id → WebhookSignatureException (a forged token must not 200 → 400);
     *   - normalized via the SAME parser owner as the webhook → the return collapses onto its slot.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function parseReturn(array $query, array $headers): ?NormalizedEvent
    {
        $token = $this->queryValue($query, ['token', 'orderid']);
        if ($token === '') {
            return null;
        }

        // Transport / 5xx → GatewayUnavailableException propagates (SendsHttpRequests).
        $response = $this->sendAuthed('GET', '/v2/checkout/orders/'.rawurlencode($token));

        if (! $response->successful()) {
            // A forged / unknown token must NEVER 200 — surface as a signature-class failure (400).
            throw WebhookSignatureException::for('paypal', 'unconfirmable_return', ['reference' => $token]);
        }

        return $this->parser->fromOrder($this->body($response));
    }

    /**
     * base URL + JSON accept + timeout ONLY (design §1.3). The Bearer token is attached per-call
     * by sendAuthed() (with the 401-refresh-retry), never here. Every call rides SendsHttpRequests.
     */
    protected function http(): PendingRequest
    {
        return Http::acceptJson()
            ->baseUrl($this->config->baseUrl)
            ->timeout($this->config->timeout);
    }

    /**
     * POST /v2/checkout/orders with the §9.1 3-tier body, then find the approve link (design §6.1).
     */
    private function createOrder(FlowContext $ctx, string $intent, string $operation): GatewayResponse
    {
        $this->assertCurrencyEnabled($ctx->amount->currency(), $operation);
        $this->assertConfigured($operation);

        $response = $this->sendAuthed('POST', '/v2/checkout/orders', [
            'json' => $this->createBody($ctx, $intent),
            'headers' => $this->idempotencyHeader($ctx->idempotencyKey, 'PayPal-Request-Id'),
        ]);

        if (! $response->successful()) {
            throw $this->errors->map($response->status(), $this->body($response), ['operation' => $operation, 'reference' => $ctx->idempotencyKey]);
        }

        $body = $this->body($response);
        $orderId = $this->str($body['id'] ?? null);
        $approve = $this->approveLink($body);

        if ($orderId === '' || $approve === '') {
            throw new GatewayConfigurationException(
                'PayPal created an order without an `approve` link — cannot start the hosted approval. '
                .'Check the create-order request (return_url_enabled experience_context).',
                ['gateway' => 'paypal', 'operation' => $operation, 'order_id' => $orderId],
            );
        }

        return new GatewayResponse(
            gatewayReference: $orderId,          // the order id — the single axis, never re-keyed
            status: PaymentStatus::Created,
            action: new RedirectAction(url: $approve, method: 'GET', type: ActionType::Redirect),
            raw: $body,
        );
    }

    /**
     * The Create-Order body (design §9.1 — the 3-tier zero-code builder). Tier 1 synthesizes
     * intent + purchase_units[0] + payment_source.paypal.experience_context; Tier 2 the one-time
     * paypal.defaults block fills brand/locale/user_action/shipping/description; Tier 3 per-charge
     * gatewayOptions shallow-merge in, with the PROTECTED driver-owned keys re-asserted AFTER the
     * merge (intent, purchase_units[0].amount, experience_context.return_url/cancel_url can never
     * be overridden; payer, items, description, invoice_id, soft_descriptor ARE).
     *
     * @return array<string, mixed>
     */
    private function createBody(FlowContext $ctx, string $intent): array
    {
        $money = $this->paypalMoney($ctx->amount);
        $key = $ctx->idempotencyKey;

        $purchaseUnit = array_filter([
            'reference_id' => 'default',
            'custom_id' => $key !== '' ? $key : null,
            'invoice_id' => $key !== '' ? $key : null,
            'description' => $this->stringDefault('description', 'Order payment'),
        ], static fn ($v): bool => $v !== null && $v !== '');
        $purchaseUnit['amount'] = $money;

        $experience = $this->experienceContext($ctx);

        $body = [
            'intent' => $intent,
            'purchase_units' => [$purchaseUnit],
            'payment_source' => ['paypal' => ['experience_context' => $experience]],
        ];

        // Tier 3 — per-charge gatewayOptions shallow-merge (top-level).
        foreach ($ctx->gatewayOptions as $optionKey => $value) {
            $body[(string) $optionKey] = $value;
        }

        // PROTECTED driver-owned keys — re-asserted AFTER the merge so no override wins.
        $body['intent'] = $intent;

        $mergedUnit = is_array($body['purchase_units'][0] ?? null) ? $body['purchase_units'][0] : [];
        $mergedUnit['amount'] = $money;
        if (! isset($mergedUnit['reference_id'])) {
            $mergedUnit['reference_id'] = 'default';
        }
        $body['purchase_units'] = [$mergedUnit];

        $body['payment_source'] = $this->reassertExperienceContext($body['payment_source'] ?? null, $experience);

        return $body;
    }

    /**
     * The Tier-1/2 experience_context (brand/locale/user_action/shipping + the driver-baked
     * return/cancel URLs). PayPal appends ?token&PayerID itself, so the return_url needs no
     * ref-baking (the token IS the order id).
     *
     * @return array<string, mixed>
     */
    private function experienceContext(FlowContext $ctx): array
    {
        $experience = array_filter([
            'brand_name' => $this->stringDefault('brand_name'),
            'locale' => $this->stringDefault('locale'),
            'user_action' => $this->stringDefault('user_action', 'PAY_NOW'),
            'shipping_preference' => $this->stringDefault('shipping_preference', 'NO_SHIPPING'),
        ], static fn (string $v): bool => $v !== '');

        $returnUrl = is_string($ctx->returnUrl) ? trim($ctx->returnUrl) : '';
        $cancelUrl = is_string($ctx->cancelUrl) && trim($ctx->cancelUrl) !== '' ? trim($ctx->cancelUrl) : $returnUrl;

        if ($returnUrl !== '') {
            $experience['return_url'] = $returnUrl;
        }
        if ($cancelUrl !== '') {
            $experience['cancel_url'] = $cancelUrl;
        }

        return $experience;
    }

    /**
     * Re-assert the PROTECTED experience_context.return_url/cancel_url AFTER a Tier-3 merge,
     * preserving whatever overridable sub-fields (brand_name, locale, …) the merge produced.
     *
     * @param  array<string, mixed>  $experience  the driver's experience_context (with the URLs)
     * @return array<string, mixed>
     */
    private function reassertExperienceContext(mixed $paymentSource, array $experience): array
    {
        $source = is_array($paymentSource) ? $paymentSource : [];
        $paypal = is_array($source['paypal'] ?? null) ? $source['paypal'] : [];
        $context = is_array($paypal['experience_context'] ?? null) ? $paypal['experience_context'] : $experience;

        foreach (['return_url', 'cancel_url'] as $protected) {
            if (isset($experience[$protected])) {
                $context[$protected] = $experience[$protected];
            }
        }

        $paypal['experience_context'] = $context;
        $source['paypal'] = $paypal;

        return $source;
    }

    /**
     * Project a retrieved order onto a GatewayResponse for reconciliation (design §6.5). A
     * still-initiating order (null status) yields a bare response so reconcile cleanly no-ops.
     *
     * @param  array<string, mixed>  $order
     */
    private function projectOrder(array $order, string $fallbackReference): GatewayResponse
    {
        $reference = $this->str($order['id'] ?? null);
        if ($reference === '') {
            $reference = $fallbackReference;
        }

        $status = $this->status->fromOrder($order, ['gateway_reference' => $reference, 'operation' => 'retrieve']);
        if ($status === null) {
            return new GatewayResponse(gatewayReference: $reference, raw: $order);
        }

        $currency = $this->orderCurrency($order);
        $capturedMinor = $this->status->cumulativeCapturedMinor($order);
        $refundedMinor = $this->status->cumulativeRefundedMinor($order);

        return new GatewayResponse(
            gatewayReference: $reference,
            status: $status,
            amountCaptured: $capturedMinor > 0 && $currency !== '' ? Money::ofMinor($capturedMinor, $currency) : null,
            amountRefunded: $refundedMinor !== null && $currency !== '' ? Money::ofMinor($refundedMinor, $currency) : null,
            raw: $order,
        );
    }

    /**
     * GET /v2/checkout/orders/{id} → the decoded order, or the ErrorMapper's package exception on
     * a non-retryable 4xx (transport / 5xx / 429 already became GatewayUnavailableException).
     *
     * @param  array<string, mixed>  $ctx
     * @return array<string, mixed>
     */
    private function getOrder(string $orderRef, array $ctx): array
    {
        $response = $this->sendAuthed('GET', '/v2/checkout/orders/'.rawurlencode($orderRef));

        if (! $response->successful()) {
            throw $this->errors->map($response->status(), $this->body($response), $ctx);
        }

        return $this->body($response);
    }

    /**
     * An authed POST → the decoded 2xx body, or the ErrorMapper's package exception on a
     * non-retryable 4xx. $body is an array (JSON object) or a stdClass for an empty {} payload.
     *
     * @param  array<string, mixed>|\stdClass  $body
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $ctx
     * @return array<string, mixed>
     */
    private function postAuthed(string $url, array|\stdClass $body, array $headers, array $ctx): array
    {
        $response = $this->sendAuthed('POST', $url, ['json' => $body, 'headers' => $headers]);

        if (! $response->successful()) {
            throw $this->errors->map($response->status(), $this->body($response), $ctx);
        }

        return $this->body($response);
    }

    /**
     * Attach the Bearer token and send; on a 401 retry ONCE with a force-refreshed token; a
     * second 401 is a credential config error (design §1.3). Every authenticated surface — the
     * business calls, parseReturn's GET, authorizeOrder — rides this one refresh discipline.
     *
     * @param  array<string, mixed>  $options  the Laravel HTTP option bag (json/query/headers)
     */
    private function sendAuthed(string $method, string $url, array $options = []): Response
    {
        $response = $this->send($method, $url, $this->withBearer($options, $this->tokens->token()));

        if ($response->status() === 401) {
            $response = $this->send($method, $url, $this->withBearer($options, $this->tokens->token(forceRefresh: true)));

            if ($response->status() === 401) {
                throw new GatewayConfigurationException(
                    'PayPal rejected the OAuth token twice (HTTP 401) — check PAYPAL_CLIENT_ID / '
                    .'PAYPAL_CLIENT_SECRET and that they belong to the same environment as '
                    .'PAYPAL_BASE_URL (sandbox credentials only work on the sandbox host).',
                    ['gateway' => 'paypal', 'http_status' => 401],
                );
            }
        }

        return $response;
    }

    /**
     * Merge an Authorization: Bearer header into an option bag's headers (without clobbering a
     * caller-supplied header like PayPal-Request-Id).
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function withBearer(array $options, string $token): array
    {
        $headers = is_array($options['headers'] ?? null) ? $options['headers'] : [];
        $headers['Authorization'] = 'Bearer '.$token;
        $options['headers'] = $headers;

        return $options;
    }

    /**
     * A PayPal money object: {"currency_code","value"} where value is brick's exact-scale decimal
     * STRING (design §6.5) — NEVER a float, NEVER minor ints. For a PayPal-zero-decimal currency
     * (HUF/TWD) a sub-unit amount fails LOUD (the package never silently rounds); a whole amount
     * is emitted without decimals.
     *
     * @return array{currency_code: string, value: string}
     */
    private function paypalMoney(Money $money): array
    {
        $currency = $this->currencyCode($money);
        $value = $this->toMajorUnits($money);

        if (in_array($currency, self::ZERO_DECIMAL_CURRENCIES, true)) {
            $dot = strpos($value, '.');
            $fraction = $dot === false ? '' : rtrim(substr($value, $dot + 1), '0');

            if ($fraction !== '') {
                throw new GatewayConfigurationException(
                    sprintf(
                        'PayPal treats %s as a ZERO-decimal currency, but the amount %s carries sub-unit '
                        .'precision. PayPal would reject it and the package never silently rounds — pass a '
                        .'whole-unit amount, or remove %s from payments.gateways.paypal.currencies.',
                        $currency,
                        $value,
                        $currency,
                    ),
                    ['gateway' => 'paypal', 'currency' => $currency, 'value' => $value],
                );
            }

            $value = $dot === false ? $value : substr($value, 0, $dot); // whole-unit form
        }

        return ['currency_code' => $currency, 'value' => $value];
    }

    /**
     * A derived PayPal-Request-Id for the amount-less frozen ops (design §6.6): the Tabby
     * Refinement-B key so a retry of the same logical op dedupes natively.
     *
     * @return array<string, string>
     */
    private function derivedIdempotencyHeader(string $operation, string $orderRef, ?Money $amount): array
    {
        $component = $amount?->minorUnits() ?? 'full';

        return ['PayPal-Request-Id' => 'gp_'.substr(hash('sha256', $operation.':'.$orderRef.':'.$component), 0, 40)];
    }

    /**
     * The approve (fallback payer-action) HATEOAS link href from a create-order body. '' when
     * neither is present.
     *
     * @param  array<string, mixed>  $body
     */
    private function approveLink(array $body): string
    {
        $links = $body['links'] ?? null;
        if (! is_array($links)) {
            return '';
        }

        $fallback = '';
        foreach ($links as $link) {
            if (! is_array($link)) {
                continue;
            }
            $rel = strtolower($this->str($link['rel'] ?? null));
            $href = $this->str($link['href'] ?? null);
            if ($href === '') {
                continue;
            }
            if ($rel === 'approve') {
                return $href;
            }
            if ($rel === 'payer-action') {
                $fallback = $href;
            }
        }

        return $fallback;
    }

    /**
     * The order intent (CAPTURE / AUTHORIZE), upper-cased. '' when absent.
     *
     * @param  array<string, mixed>  $order
     */
    private function intent(array $order): string
    {
        return strtoupper($this->str($order['intent'] ?? null));
    }

    /**
     * The order total in minor units (from purchase_units[0].amount). 0 when unresolvable.
     *
     * @param  array<string, mixed>  $order
     */
    private function orderTotalMinor(array $order): int
    {
        return $this->amountMinor($this->purchaseUnit($order)['amount'] ?? null);
    }

    /**
     * The order currency, resolved from the first available amount object. '' when unresolvable.
     *
     * @param  array<string, mixed>  $order
     */
    private function orderCurrency(array $order): string
    {
        $unit = $this->purchaseUnit($order);
        $candidates = [
            $unit['amount'] ?? null,
            $this->firstAmount($this->paymentsList($order, 'captures')),
            $this->firstAmount($this->paymentsList($order, 'authorizations')),
            $this->firstAmount($this->paymentsList($order, 'refunds')),
        ];

        foreach ($candidates as $amount) {
            if (is_array($amount)) {
                $currency = $this->str($amount['currency_code'] ?? null);
                if ($currency !== '') {
                    return strtoupper($currency);
                }
            }
        }

        return '';
    }

    /**
     * The first AUTHORIZE-flow authorization id (design §6.2). '' when none.
     *
     * @param  array<string, mixed>  $order
     */
    private function authorizationId(array $order): string
    {
        foreach ($this->paymentsList($order, 'authorizations') as $authorization) {
            if (is_array($authorization)) {
                $id = $this->str($authorization['id'] ?? null);
                if ($id !== '') {
                    return $id;
                }
            }
        }

        return '';
    }

    /**
     * The first VOIDABLE authorization id — one still holding funds (CREATED / PENDING /
     * PARTIALLY_CAPTURED). '' when none is voidable (design §6.3).
     *
     * @param  array<string, mixed>  $order
     */
    private function voidableAuthorizationId(array $order): string
    {
        foreach ($this->paymentsList($order, 'authorizations') as $authorization) {
            if (! is_array($authorization)) {
                continue;
            }
            $status = strtoupper($this->str($authorization['status'] ?? null));
            if (in_array($status, ['CREATED', 'PENDING', 'PARTIALLY_CAPTURED'], true)) {
                $id = $this->str($authorization['id'] ?? null);
                if ($id !== '') {
                    return $id;
                }
            }
        }

        return '';
    }

    /**
     * The refundable capture id — the most recent COMPLETED / PARTIALLY_REFUNDED capture (design
     * §6.4). '' when none.
     *
     * @param  array<string, mixed>  $order
     */
    private function refundableCaptureId(array $order): string
    {
        $found = '';
        foreach ($this->paymentsList($order, 'captures') as $capture) {
            if (! is_array($capture)) {
                continue;
            }
            $status = strtoupper($this->str($capture['status'] ?? null));
            if (in_array($status, ['COMPLETED', 'PARTIALLY_REFUNDED'], true)) {
                $id = $this->str($capture['id'] ?? null);
                if ($id !== '') {
                    $found = $id; // keep the most recent
                }
            }
        }

        return $found;
    }

    /**
     * The new capture id from a capture response — nested (order-shaped) first, then a top-level
     * id (a bare capture object). '' when absent.
     *
     * @param  array<string, mixed>  $response
     */
    private function extractCaptureId(array $response): string
    {
        foreach ($this->paymentsList($response, 'captures') as $capture) {
            if (is_array($capture)) {
                $id = $this->str($capture['id'] ?? null);
                if ($id !== '') {
                    return $id;
                }
            }
        }

        return $this->str($response['id'] ?? null);
    }

    /**
     * The first `amount` object across a list of capture/authorization/refund nodes.
     *
     * @param  list<mixed>  $nodes
     * @return array<string, mixed>|null
     */
    private function firstAmount(array $nodes): ?array
    {
        foreach ($nodes as $node) {
            if (is_array($node) && is_array($node['amount'] ?? null)) {
                /** @var array<string, mixed> $amount */
                $amount = $node['amount'];

                return $amount;
            }
        }

        return null;
    }

    /**
     * A named list under purchase_units[0].payments, or [] when absent.
     *
     * @param  array<string, mixed>  $order
     * @return list<mixed>
     */
    private function paymentsList(array $order, string $key): array
    {
        $payments = $this->purchaseUnit($order)['payments'] ?? null;
        if (! is_array($payments)) {
            return [];
        }

        $list = $payments[$key] ?? null;

        return is_array($list) ? array_values($list) : [];
    }

    /**
     * The first purchase unit, or [] when absent.
     *
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private function purchaseUnit(array $order): array
    {
        $units = $order['purchase_units'] ?? null;
        if (! is_array($units) || $units === []) {
            return [];
        }

        $first = array_values($units)[0] ?? null;

        return is_array($first) ? $first : [];
    }

    /**
     * A PayPal amount object ({currency_code, value}) as integer minor units via brick. 0 for a
     * missing/unshaped/over-precise amount.
     */
    private function amountMinor(mixed $amount): int
    {
        if (! is_array($amount)) {
            return 0;
        }

        $value = $amount['value'] ?? null;
        $currency = $amount['currency_code'] ?? null;
        if (! is_scalar($value) || ! is_string($currency) || $currency === '') {
            return 0;
        }

        try {
            return Money::of((string) $value, $currency)->minorUnits();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * A paypal.defaults string with a fallback (design §9.1 Tier 2).
     */
    private function stringDefault(string $key, string $fallback = ''): string
    {
        $value = $this->config->defaults[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : $fallback;
    }

    /**
     * §6.5 fast-fail: a non-enabled currency is a MISCONFIGURATION, not a decline.
     */
    private function assertCurrencyEnabled(string $currency, string $operation): void
    {
        if (! $this->config->allowsCurrency($currency)) {
            throw new GatewayConfigurationException(
                sprintf(
                    'PayPal is not enabled for currency [%s] — add it to payments.gateways.paypal.currencies '
                    .'(enabled: %s). NB HUF/TWD are excluded by default: PayPal treats them as zero-decimal '
                    .'while ISO-4217 says 2dp.',
                    $currency,
                    implode('/', $this->config->currencies),
                ),
                ['gateway' => 'paypal', 'currency' => $currency, 'operation' => $operation],
            );
        }
    }

    /**
     * §1 fast-fail: the OAuth credentials are REQUIRED before any build/HTTP (the token provider
     * would otherwise throw on the first mint; caught pre-HTTP for a clearer misconfiguration).
     */
    private function assertConfigured(string $operation): void
    {
        $missing = [];
        if ($this->config->clientId === '') {
            $missing[] = 'PAYPAL_CLIENT_ID';
        }
        if ($this->config->clientSecret === '') {
            $missing[] = 'PAYPAL_CLIENT_SECRET';
        }

        if ($missing !== []) {
            throw new GatewayConfigurationException(
                sprintf(
                    'PayPal is not configured — set: %s. The OAuth client_id/secret are exchanged for a '
                    .'cached Bearer token (there is no static key).',
                    implode(', ', $missing),
                ),
                ['gateway' => 'paypal', 'operation' => $operation, 'missing' => $missing],
            );
        }
    }

    /**
     * Read a query value case-insensitively across candidate keys, IN ORDER (token wins over an
     * orderId fallback). '' when absent/non-scalar.
     *
     * @param  array<string, mixed>  $query
     * @param  list<string>  $keys  lower-cased candidate names, highest priority first
     */
    private function queryValue(array $query, array $keys): string
    {
        foreach ($keys as $candidate) {
            foreach ($query as $key => $value) {
                if (strtolower((string) $key) === $candidate) {
                    return is_scalar($value) ? (string) $value : '';
                }
            }
        }

        return '';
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

    private function str(mixed $value): string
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
