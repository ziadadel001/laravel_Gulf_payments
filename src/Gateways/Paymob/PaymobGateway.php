<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Paymob;

use Gulf\Payments\Contracts\SupportsReturnConfirmation;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Enums\ActionType;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\AbstractGateway;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

/**
 * The Paymob (Egypt / MENA) driver — the package's SECOND real gateway and the
 * proof the config-driven, gateway-agnostic architecture generalizes beyond
 * Stripe (DESIGN §3, §10). It extends AbstractGateway (so the disclaimed
 * primitives inherit the capability-gated UnsupportedCapability throw for free)
 * and implements SupportsReturnConfirmation (so the browser Transaction-Response
 * callback lights up the return-URL ingress). The frozen GatewayDriver contract
 * is untouched.
 *
 * Posture: smallest-viable-first-driver — a solid hosted_checkout + refund/void/
 * capture + return-ingress driver, NOT every Stripe feature. Every disclaim is
 * LOUD (supports() honesty + AbstractGateway's gate + ConfigValidator boot check),
 * never silent.
 *
 * ── Auth (DESIGN §1) ─────────────────────────────────────────────────────────
 * The workhorse endpoints (intention + refund/void/capture) use the SECRET KEY
 * as `Authorization: Token {secret}`. retrieve()'s two legacy inquiry endpoints
 * use a short-lived BEARER auth-token from PaymobAuthTokenProvider. Because those
 * two schemes differ per-call — and Laravel's withHeaders() merges recursively
 * (a single http()-level Authorization cannot be cleanly overridden to Bearer) —
 * this driver attaches the auth header PER CALL (withSecret()/withBearer()) and
 * keeps http() to just base URL + timeout. Every call still rides
 * Concerns\SendsHttpRequests, so the retryable 5xx/429/transport →
 * GatewayUnavailableException split is shared with every other Paymob request.
 *
 * ── Reference model (DESIGN §4) ──────────────────────────────────────────────
 * At initiation the ledger key is the Paymob ORDER id (intention_order_id) — the
 * only correlation key present + HMAC-covered in BOTH callback channels. The
 * parser's canonical reference is the TRANSACTION id; the alternate-reference
 * seam re-keys the row order-id → txn-id on first confirmation, after which
 * refund()/void()/capture()/retrieve() receive the txn id straight off the row.
 */
final class PaymobGateway extends AbstractGateway implements SupportsReturnConfirmation
{
    public function __construct(
        private readonly PaymobConfig $config,
        private readonly PaymobStatusMapper $status,
        private readonly PaymobErrorMapper $errors,
        private readonly PaymobWebhookParser $parser,
        private readonly PaymobAuthTokenProvider $tokens,
    ) {}

    public function name(): string
    {
        return 'paymob';
    }

    /**
     * The HONEST capability table (DESIGN §2). Everything not listed here is
     * false — AbstractGateway's gate then throws UnsupportedCapability for the
     * disclaimed primitives, and ConfigValidator fails a flow at boot if it
     * requires one Paymob does not support (e.g. pay_now/payment_intent →
     * CreateIntent, book_pay_later/authorize_capture → Authorize).
     */
    public function supports(Capability $capability): bool
    {
        return match ($capability) {
            Capability::HostedCheckout,
            Capability::Capture,
            Capability::PartialCapture,
            Capability::Void,
            Capability::Refund,
            Capability::PartialRefund,
            Capability::ThreeDSecure,
            Capability::Webhooks => true,
            default => false,
        };
    }

    /**
     * The initiation primitive (DESIGN §3): POST {base}/v1/intention/ with the
     * secret key, then build the self-hosted Unified Checkout redirect URL from
     * the returned client_secret + the public key (no second API call). The
     * ledger row is keyed on the Paymob ORDER id (intention_order_id); the pi_ id
     * and client_secret ride losslessly in raw().
     */
    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        $this->requireCapability(Capability::HostedCheckout);

        $intention = $this->secretPost(
            '/v1/intention/',
            $this->intentionBody($ctx),
            ['operation' => 'create_checkout_session', 'reference' => $ctx->idempotencyKey],
        );

        $orderId = $this->scalar($intention['intention_order_id'] ?? null);
        $status = $this->status->fromIntentionStatus(
            $this->scalar($intention['status'] ?? 'intended') ?: 'intended',
            ['gateway_reference' => $orderId, 'operation' => 'create_checkout_session'],
        );

        return new GatewayResponse(
            gatewayReference: $orderId,
            status: $status,
            action: new RedirectAction(
                url: $this->checkoutUrl($this->scalar($intention['client_secret'] ?? null)),
                method: 'GET',
                type: ActionType::Redirect,
            ),
            raw: $intention,
        );
    }

    /**
     * Capture a held (Auth/Cap) authorization (DESIGN §3). Paymob REQUIRES
     * amount_cents, so a null (full) capture first resolves the authorized
     * remainder via retrieve() (one legacy-token inquiry; capture is rare, not
     * hot-path). The response is a NEW child transaction; the row keeps the
     * PARENT reference it was called with.
     */
    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        $this->requireCapability(Capability::Capture);

        $minor = $amount?->minorUnits() ?? $this->remainingCaptureMinor($gatewayReference);

        $child = $this->secretPost(
            '/api/acceptance/capture',
            ['transaction_id' => $gatewayReference, 'amount_cents' => $minor],
            ['operation' => 'capture', 'reference' => $gatewayReference],
        );

        $currency = strtoupper($this->scalar($child['currency'] ?? ($amount?->currency() ?? '')));
        $capturedMinor = $this->intOrNull($child['amount_cents'] ?? null) ?? $minor;

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Succeeded,
            amountCaptured: $currency !== '' ? Money::ofMinor($capturedMinor, $currency) : null,
            raw: $child,
        );
    }

    /**
     * Release an uncaptured authorization (DESIGN §3): POST void by transaction
     * id → a child txn with is_void true. Same-day/pre-settlement is a Paymob
     * business rule surfaced by the ErrorMapper (never modeled here).
     */
    public function void(string $gatewayReference): GatewayResponse
    {
        $this->requireCapability(Capability::Void);

        $child = $this->secretPost(
            '/api/acceptance/void_refund/void',
            ['transaction_id' => $gatewayReference],
            ['operation' => 'void', 'reference' => $gatewayReference],
        );

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Canceled,
            raw: $child,
        );
    }

    /**
     * Refund a captured payment (DESIGN §3): POST refund by transaction id. A
     * null (full) refund resolves amount_cents − refunded_amount_cents via
     * retrieve() first. $reason has no Paymob field — it is recorded in the
     * package ledger only. Partial + multiple sequential partials are supported.
     */
    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        $this->requireCapability(Capability::Refund);

        $minor = $amount?->minorUnits() ?? $this->remainingRefundMinor($gatewayReference);

        $child = $this->secretPost(
            '/api/acceptance/void_refund/refund',
            ['transaction_id' => $gatewayReference, 'amount_cents' => $minor],
            ['operation' => 'refund', 'reference' => $gatewayReference],
        );

        $currency = strtoupper($this->scalar($child['currency'] ?? ($amount?->currency() ?? '')));
        $refundedMinor = $this->intOrNull($child['amount_cents'] ?? null) ?? $minor;

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Refunded,
            amountRefunded: $currency !== '' ? Money::ofMinor($refundedMinor, $currency) : null,
            raw: $child,
        );
    }

    /**
     * The reconciliation primitive (DESIGN §3). The ledger reference is EITHER
     * the Paymob order id (pre-confirmation) or the transaction id (post-upgrade)
     * and the driver cannot always tell them apart lexically, so it:
     *   1. tries GET /api/acceptance/transactions/{ref} (the common txn-id case);
     *   2. on a 404 falls back to POST .../transaction_inquiry {order_id: ref}
     *      (the pre-confirmation case — exactly what a stuck reconcile row needs);
     *   3. if the resolved transaction is a refund/void/capture CHILD, follows
     *      parent_transaction once so the projected status is the PAYMENT's.
     * Both inquiry endpoints use the legacy BEARER auth-token; if PAYMOB_API_KEY
     * is unconfigured the token provider throws a clear config error (the rest of
     * the driver keeps working — reconcile polling is the only consumer).
     */
    public function retrieve(string $gatewayReference): GatewayResponse
    {
        $txn = $this->inquireTransaction($gatewayReference);

        $parent = $this->scalar($txn['parent_transaction'] ?? null);
        if ($this->flag($txn['has_parent_transaction'] ?? null) && $parent !== '') {
            $txn = $this->inquireTransaction($parent);
        }

        return $this->wrapTransaction($txn, $gatewayReference);
    }

    /**
     * Verify + normalize the server-to-server Transaction Processed callback
     * (POST, JSON) — delegated to the shared parser (DESIGN §5). Paymob only ever
     * sends transaction callbacks, so the parser ALWAYS yields a NormalizedEvent
     * (or throws WebhookSignatureException on a bad/absent HMAC → ingress 400) —
     * the return type is narrowed to non-null accordingly (covariant with the
     * frozen GatewayDriver::parseWebhook, whose consumers still see ?NormalizedEvent).
     *
     * @param  array<string, mixed>  $headers
     */
    public function parseWebhook(string $payload, array $headers): NormalizedEvent
    {
        $event = $this->parser->fromWebhook($payload, $headers);

        // Layer 2 of the child-callback hardening (DESIGN §10c): corroborate the
        // UNSIGNED parent_transaction on a child (refund/void/capture) callback
        // against Paymob's own record. No-op for a normal payment webhook.
        $this->corroborateChildParent($event);

        return $event;
    }

    /**
     * Corroborate a CHILD callback's UNSIGNED parent_transaction pointer against
     * Paymob's authoritative transaction record (DESIGN §10c, Layer 2). Because
     * parent_transaction is NOT among the HMAC-covered fields, a genuinely-signed
     * child callback could re-point the canonical reference at an UNRELATED payment
     * row (e.g. mark payment B Refunded using payment A's signed refund callback).
     * Layer 1 (the parser) has already rejected an empty parent / empty signed
     * order_id; here the pointer is verified by fetching the record for the SIGNED
     * child txn id (obj.id) and asserting BOTH the authoritative parent_transaction
     * and the authoritative order.id match the callback's (the latter cross-checked
     * against the callback's SIGNED order_id). A mismatch is a rejection
     * (WebhookSignatureException → ingress 400, state untouched); a transport/5xx
     * failure propagates as GatewayUnavailableException (Paymob redelivers).
     *
     * When PAYMOB_API_KEY is unset the legacy inquiry credential does not exist, so
     * the cross-check is SKIPPED with a loud warning — rejecting would break refund
     * webhooks for every merchant honoring the ratified "api_key optional" contract
     * (DESIGN Open Decision 7). Layer 1 still applies; the residual trust is
     * documented in docs/gateways/paymob.md and surfaced by payments:doctor. Child
     * events are rare, so the one extra inquiry is not a hot-path cost.
     */
    private function corroborateChildParent(NormalizedEvent $event): void
    {
        if (! $this->flag($event->raw['has_parent_transaction'] ?? null)) {
            return; // a normal payment webhook — nothing to corroborate
        }

        $childId = $this->scalar($event->raw['id'] ?? null);
        $claimedParent = $this->scalar($event->raw['parent_transaction'] ?? null);
        $signedOrderId = $this->scalar($event->raw['order_id'] ?? null);

        if ($this->config->apiKey === null || $this->config->apiKey === '') {
            Log::warning('payments.webhook.paymob_child_parent_unverified', [
                'gateway' => 'paymob',
                'child_transaction' => $childId,
                'claimed_parent' => $claimedParent,
            ]);

            return;
        }

        $authoritative = $this->body($this->bearerGet('/api/acceptance/transactions/'.rawurlencode($childId)));

        $actualParent = $this->scalar($authoritative['parent_transaction'] ?? null);
        $order = is_array($authoritative['order'] ?? null) ? $authoritative['order'] : [];
        $actualOrderId = $this->scalar($order['id'] ?? null);

        if ($actualParent !== $claimedParent || $actualOrderId !== $signedOrderId) {
            Log::warning('payments.webhook.paymob_child_parent_mismatch', [
                'gateway' => 'paymob',
                'child_transaction' => $childId,
                'claimed_parent' => $claimedParent,
                'authoritative_parent' => $actualParent,
                'signed_order_id' => $signedOrderId,
                'authoritative_order_id' => $actualOrderId,
            ]);

            throw WebhookSignatureException::for('paymob', 'child_parent_mismatch');
        }
    }

    /**
     * Verify + normalize the browser Transaction Response callback (GET, flat
     * query) — the return-URL analogue of parseWebhook(), delegated to the SAME
     * parser so a return and its later webhook collapse onto ONE dedupe slot
     * (DESIGN §4, §5). Non-null for the same reason as parseWebhook() (covariant
     * with SupportsReturnConfirmation::parseReturn's ?NormalizedEvent).
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function parseReturn(array $query, array $headers): NormalizedEvent
    {
        $event = $this->parser->fromReturn($query, $headers);

        // Layer 2 of the child-callback hardening (DESIGN §10c), symmetric with
        // parseWebhook(): the return channel commits state through the SAME
        // transitioner (WebhookController::return -> ingest), so a genuinely-signed
        // child (refund/void/capture) callback REPLAYED as a browser return must be
        // corroborated too — otherwise its UNSIGNED parent_transaction could steer
        // the transition onto an unrelated row. No-op for a normal payment return.
        $this->corroborateChildParent($event);

        return $event;
    }

    /**
     * The Create-Intention request body (DESIGN §3). payment_methods defaults to
     * the configured Integration IDs but is overridable per call via
     * gatewayOptions['payment_methods'] (the documented-unportable escape hatch);
     * any other gatewayOptions keys (e.g. items) are merged verbatim (additive,
     * never overriding an explicitly-set key — the package's passthrough
     * convention).
     *
     * @return array<string, mixed>
     */
    private function intentionBody(FlowContext $ctx): array
    {
        /** @var mixed $override */
        $override = $ctx->gatewayOptions['payment_methods'] ?? null;
        $paymentMethods = is_array($override) ? array_values($override) : $this->config->enabledIntegrationIds();

        $body = array_filter([
            'amount' => $ctx->amount->minorUnits(),
            'currency' => $ctx->amount->currency(),
            'payment_methods' => $paymentMethods,
            'special_reference' => $ctx->idempotencyKey !== '' ? $ctx->idempotencyKey : null,
            'billing_data' => $this->billingData($ctx),
            'notification_url' => $this->notificationUrl(),
            'redirection_url' => $ctx->returnUrl,
            'extras' => $ctx->metadata !== [] ? $ctx->metadata : null,
            'expiration' => $this->expirationSeconds($ctx),
        ], static fn (mixed $value): bool => $value !== null);

        // gatewayOptions is additive (items, etc.) — explicit keys above win.
        return $body + array_diff_key($ctx->gatewayOptions, ['payment_methods' => true]);
    }

    /**
     * Paymob's billing_data from the FlowContext customer. Paymob treats several
     * of these as required-ish, so absent fields are filled with the documented
     * "NA" placeholder convention (DESIGN §3).
     *
     * @return array<string, string>
     */
    private function billingData(FlowContext $ctx): array
    {
        $customer = $ctx->customer;
        [$first, $last] = $this->splitName($customer?->name);

        $email = 'NA';
        if ($customer !== null && $customer->email !== null && $customer->email !== '') {
            $email = $customer->email;
        }

        return [
            'first_name' => $first,
            'last_name' => $last,
            'email' => $email,
            'phone_number' => 'NA',
            'apartment' => 'NA',
            'floor' => 'NA',
            'street' => 'NA',
            'building' => 'NA',
            'city' => 'NA',
            'state' => 'NA',
            'country' => 'NA',
        ];
    }

    /**
     * Split a full name into [first, last], each defaulting to "NA" (Paymob
     * requires both). The last name is everything after the first token.
     *
     * @return array{0: string, 1: string}
     */
    private function splitName(?string $name): array
    {
        $name = trim((string) $name);
        if ($name === '') {
            return ['NA', 'NA'];
        }

        $parts = preg_split('/\s+/', $name) ?: [];
        $first = $parts[0] ?? 'NA';
        $last = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : 'NA';

        return [$first !== '' ? $first : 'NA', $last !== '' ? $last : 'NA'];
    }

    /**
     * Seconds until the intention expires, from FlowContext::$expiresAt; null
     * when unset or already past (Paymob then applies its own default).
     */
    private function expirationSeconds(FlowContext $ctx): ?int
    {
        if ($ctx->expiresAt === null) {
            return null;
        }

        $seconds = $ctx->expiresAt->getTimestamp() - time();

        return $seconds > 0 ? $seconds : null;
    }

    /**
     * The absolute Transaction Processed callback URL Paymob POSTs to — the
     * package webhook route for this driver. Built from the configured prefix so
     * it tracks a custom webhooks.prefix.
     */
    private function notificationUrl(): string
    {
        $prefix = trim((string) config('payments.webhooks.prefix', 'payments/webhook'), '/');

        return URL::to($prefix.'/paymob');
    }

    /**
     * The self-built Unified Checkout redirect URL (DESIGN §1, §3): no API call —
     * pure templating of the region base URL + public key + the intention's
     * client_secret.
     */
    private function checkoutUrl(string $clientSecret): string
    {
        return $this->config->baseUrl.'/unifiedcheckout/?'.http_build_query([
            'publicKey' => (string) $this->config->publicKey,
            'clientSecret' => $clientSecret,
        ]);
    }

    /**
     * Resolve the authorized remainder for a full capture: amount_cents −
     * captured_amount from retrieve(), falling back to the full authorized amount.
     */
    private function remainingCaptureMinor(string $ref): int
    {
        $txn = $this->retrieve($ref)->raw();
        $total = $this->intOrNull($txn['amount_cents'] ?? null) ?? 0;
        $captured = $this->intOrNull($txn['captured_amount'] ?? null) ?? 0;
        $remaining = $total - $captured;

        return $remaining > 0 ? $remaining : $total;
    }

    /**
     * Resolve the refundable remainder for a full refund: amount_cents −
     * refunded_amount_cents from retrieve(), falling back to the full amount.
     */
    private function remainingRefundMinor(string $ref): int
    {
        $txn = $this->retrieve($ref)->raw();
        $total = $this->intOrNull($txn['amount_cents'] ?? null) ?? 0;
        $refunded = $this->intOrNull($txn['refunded_amount_cents'] ?? null) ?? 0;
        $remaining = $total - $refunded;

        return $remaining > 0 ? $remaining : $total;
    }

    /**
     * Inquire ONE transaction by reference: by-transaction-id first, falling back
     * to by-order-id on a 404 (DESIGN §3). Non-2xx (other than the handled 404 →
     * fallback) is mapped by the ErrorMapper.
     *
     * @return array<string, mixed>
     */
    private function inquireTransaction(string $ref): array
    {
        $response = $this->bearerGet('/api/acceptance/transactions/'.rawurlencode($ref));

        if ($response->status() === 404) {
            $response = $this->orderInquiry($ref);
        }

        if (! $response->successful()) {
            throw $this->errors->map(
                $response->status(),
                $this->body($response),
                ['operation' => 'retrieve', 'reference' => $ref],
            );
        }

        return $this->body($response);
    }

    /**
     * Project a resolved Paymob transaction object onto a GatewayResponse for
     * reconciliation — mapped status + amounts, keyed on the transaction id, with
     * the raw txn (incl. reconciliation extras like is_settled/paid_at) preserved.
     *
     * @param  array<string, mixed>  $txn
     */
    private function wrapTransaction(array $txn, string $fallbackReference): GatewayResponse
    {
        $status = $this->status->fromCallback(
            success: $this->flag($txn['success'] ?? null),
            pending: $this->flag($txn['pending'] ?? null),
            isAuth: $this->flag($txn['is_auth'] ?? null),
            isCapture: $this->flag($txn['is_capture'] ?? null),
            isRefunded: $this->flag($txn['is_refunded'] ?? null),
            isVoided: $this->flag($txn['is_voided'] ?? null),
            context: ['operation' => 'retrieve', 'reference' => $fallbackReference],
        );

        $reference = $this->scalar($txn['id'] ?? null);
        if ($reference === '') {
            $reference = $fallbackReference;
        }

        $currency = strtoupper($this->scalar($txn['currency'] ?? null));
        $amountCents = $this->intOrNull($txn['amount_cents'] ?? null);
        $money = ($currency !== '' && $amountCents !== null)
            ? Money::ofMinor($amountCents, $currency)
            : null;

        $refundedMinor = $this->intOrNull($txn['refunded_amount_cents'] ?? null);

        return new GatewayResponse(
            gatewayReference: $reference,
            status: $status,
            amountAuthorized: $status === PaymentStatus::RequiresCapture ? $money : null,
            amountCaptured: $status === PaymentStatus::Succeeded ? $money : null,
            amountRefunded: ($status === PaymentStatus::Refunded && $currency !== '' && $refundedMinor !== null)
                ? Money::ofMinor($refundedMinor, $currency)
                : null,
            raw: $txn,
        );
    }

    /**
     * A secret-key POST (intention + refund/void/capture) → decoded 2xx body, or
     * the ErrorMapper's package exception on a non-retryable 4xx (transport /
     * 5xx / 429 already became GatewayUnavailableException inside the trait).
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function secretPost(string $url, array $body, array $context = []): array
    {
        $response = $this->postJson($url, $body, $this->withSecret());

        if (! $response->successful()) {
            throw $this->errors->map($response->status(), $this->body($response), $context);
        }

        return $this->body($response);
    }

    /**
     * A BEARER GET (by-transaction-id inquiry) with a single transparent retry on
     * 401 (an expired/revoked legacy token) after force-refreshing it (DESIGN §1a).
     */
    private function bearerGet(string $url): Response
    {
        $response = $this->get($url, [], $this->withBearer($this->tokens->token()));

        if ($response->status() === 401) {
            $response = $this->get($url, [], $this->withBearer($this->tokens->token(forceRefresh: true)));
        }

        return $response;
    }

    /**
     * The by-order-id inquiry (POST transaction_inquiry). The legacy auth-token
     * travels in the BODY (auth_token) AND as a Bearer header; a single 401 retry
     * force-refreshes the token (DESIGN §1a, §3).
     */
    private function orderInquiry(string $orderId): Response
    {
        $token = $this->tokens->token();
        $response = $this->postJson(
            '/api/ecommerce/orders/transaction_inquiry',
            ['auth_token' => $token, 'order_id' => $orderId],
            $this->withBearer($token),
        );

        if ($response->status() === 401) {
            $token = $this->tokens->token(forceRefresh: true);
            $response = $this->postJson(
                '/api/ecommerce/orders/transaction_inquiry',
                ['auth_token' => $token, 'order_id' => $orderId],
                $this->withBearer($token),
            );
        }

        return $response;
    }

    /**
     * base URL + timeout only. Auth is attached PER CALL (withSecret/withBearer)
     * because retrieve() must swap the Token scheme for the legacy Bearer one and
     * a single http()-level Authorization cannot be cleanly overridden given
     * withHeaders()' recursive merge (see the class doc).
     */
    protected function http(): PendingRequest
    {
        return Http::asJson()
            ->acceptJson()
            ->baseUrl($this->config->baseUrl)
            ->timeout($this->config->timeout);
    }

    /**
     * @return array<string, string>
     */
    private function withSecret(): array
    {
        return ['Authorization' => 'Token '.$this->config->secretKey];
    }

    /**
     * @return array<string, string>
     */
    private function withBearer(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    /**
     * The decoded JSON body of a response, or [] when the body is not a JSON
     * object.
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

    private function flag(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            return $value === 'true' || $value === '1';
        }

        return $value === 1;
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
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
