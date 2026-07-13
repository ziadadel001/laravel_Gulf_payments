<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\AuthorizeCaptureFlow;
use Gulf\Payments\Flows\HostedCheckoutFlow;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\Flows\SaveCardFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Gateways\PayPal\PayPalConfig;
use Gulf\Payments\Gateways\PayPal\PayPalErrorMapper;
use Gulf\Payments\Gateways\PayPal\PayPalGateway;
use Gulf\Payments\Gateways\PayPal\PayPalStatusMapper;
use Gulf\Payments\Gateways\PayPal\PayPalTokenProvider;
use Gulf\Payments\Gateways\PayPal\PayPalWebhookParser;
use Gulf\Payments\Gateways\PayPal\PayPalWebhookVerifier;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Support\ConfigValidator;
use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/**
 * v2.11.0 (PayPal) — the END-TO-END driver proof through the REAL package plumbing (facade →
 * HostedCheckoutFlow / AuthorizeCaptureFlow → PayPalGateway → WebhookController → the config-gated
 * queued capture/authorize reactor), entirely network-free via Http::fake().
 *
 * Make-or-break axes: (1) create → approve-link redirect → row keyed on the order id; (2) the
 * order-approved webhook → Processing → the REACTOR fires the PURE outbound capture (asserted via
 * Http history, NO ledger write); (3) CAPTURE.COMPLETED → Succeeded; (4) the capture-cumulative /
 * refund-increment asymmetry; (5) the AUTHORIZE flow → RequiresCapture → partial capture (cumulative
 * overlay) → void (Canceled); (6) the duplicate-webhook 200-no-op; (7) the return GET collapses onto
 * the webhook slot; (8) a forged return token → 400. To keep the asymmetric verify tractable the
 * transmission headers carry a NON-pinned cert URL so the offline path bails to the (faked-SUCCESS)
 * verify-webhook-signature fallback.
 *
 * Distinct const/function names (Pest single-process) — the `ppf*` prefix.
 */
const PPF_WEBHOOK_ID = 'WH-FLOW-000001';

beforeEach(function (): void {
    $config = PayPalConfig::fromArray([
        'client_id' => 'AY-flow-client',
        'client_secret' => 'EL-flow-secret',
        'webhook_id' => PPF_WEBHOOK_ID,
        'base_url' => 'https://api-m.sandbox.paypal.com',
        'currencies' => ['USD'],
    ]);
    $cache = $this->app->make(CacheRepository::class);
    $status = new PayPalStatusMapper;
    $tokens = new PayPalTokenProvider($config, $cache);

    $this->driver = new PayPalGateway(
        $config,
        $tokens,
        $status,
        new PayPalErrorMapper,
        new PayPalWebhookParser($status),
        new PayPalWebhookVerifier($config, $cache, $tokens),
    );

    config()->set('payments.gateways.paypal', ['driver' => PayPalGateway::class, 'auto_authorise' => true]);
    config()->set('payments.flows.pay_link_paypal', [
        'gateway' => 'paypal',
        'strategy' => 'hosted_checkout',
        'params' => ['mode' => 'payment'],
    ]);
    config()->set('payments.flows.pay_auth_paypal', [
        'gateway' => 'paypal',
        'strategy' => 'authorize_capture',
        'params' => ['capture' => 'manual'],
    ]);
    // The reactor is a QUEUED listener — run it synchronously so the seam is observable.
    config()->set('queue.default', 'sync');

    $driver = $this->driver;
    Payments::extend('paypal', fn () => $driver);

    $manager = $this->app->make(GatewayManager::class);
    $manager->registerFlow(HostedCheckoutFlow::name(), HostedCheckoutFlow::class);
    $manager->registerFlow(AuthorizeCaptureFlow::name(), AuthorizeCaptureFlow::class);
    $manager->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class);
    $manager->registerFlow(SaveCardFlow::name(), SaveCardFlow::class);

    Route::post('payments/webhook/{gateway}', WebhookController::class)
        ->middleware('api')->name('payments.webhook');
    Route::get('payments/webhook/{gateway}/return', [WebhookController::class, 'return'])
        ->middleware('api')->name('payments.webhook.return');
});

/**
 * Fake the token + verify-webhook-signature defaults plus the caller's per-phase stubs (specific
 * patterns FIRST — Http::fake is first-match-wins).
 *
 * @param  array<string, mixed>  $stubs
 */
function ppfFake(array $stubs = []): void
{
    Http::fake(array_merge($stubs, [
        '*/v1/oauth2/token' => Http::response(['access_token' => 'A21-flow-token', 'token_type' => 'Bearer', 'expires_in' => 32000], 200),
        '*/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS'], 200),
    ]));
}

/**
 * A create-order 201 body carrying an `approve` HATEOAS link.
 *
 * @return array<string, mixed>
 */
function ppfCreateBody(string $orderId): array
{
    return [
        'id' => $orderId,
        'status' => 'CREATED',
        'links' => [
            ['rel' => 'self', 'href' => 'https://api-m.sandbox.paypal.com/v2/checkout/orders/'.$orderId, 'method' => 'GET'],
            ['rel' => 'approve', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token='.$orderId, 'method' => 'GET'],
        ],
    ];
}

/**
 * A retrieved Orders v2 order object.
 *
 * @param  list<array<string, mixed>>  $captures
 * @param  list<array<string, mixed>>  $auths
 * @return array<string, mixed>
 */
function ppfOrder(string $orderId, string $intent, string $status, array $captures = [], array $auths = []): array
{
    $payments = [];
    if ($captures !== []) {
        $payments['captures'] = $captures;
    }
    if ($auths !== []) {
        $payments['authorizations'] = $auths;
    }

    return [
        'id' => $orderId,
        'intent' => $intent,
        'status' => $status,
        'update_time' => '2024-06-01T12:00:00Z',
        'purchase_units' => [[
            'amount' => ['currency_code' => 'USD', 'value' => '100.00'],
            'payments' => $payments,
        ]],
    ];
}

/**
 * @return array<string, mixed>
 */
function ppfCapture(string $status, string $value = '100.00'): array
{
    return ['id' => 'CAP-'.$status.'-'.$value, 'status' => $status, 'amount' => ['currency_code' => 'USD', 'value' => $value]];
}

/**
 * @return array<string, mixed>
 */
function ppfAuth(string $status): array
{
    return ['id' => 'AUTH-1', 'status' => $status, 'amount' => ['currency_code' => 'USD', 'value' => '100.00']];
}

/**
 * The five transmission headers — a NON-pinned cert URL forces the offline path to bail to the
 * (faked-SUCCESS) verify-webhook-signature fallback (keeping the flow test key-free).
 *
 * @return array<string, string>
 */
function ppfHeaders(): array
{
    return [
        'PAYPAL-TRANSMISSION-ID' => 'txn-flow-1',
        'PAYPAL-TRANSMISSION-TIME' => '2024-06-01T12:00:01Z',
        'PAYPAL-TRANSMISSION-SIG' => base64_encode('opaque-signature-bytes'),
        'PAYPAL-CERT-URL' => 'https://cert.example.com/not-pinned', // non-paypal → offline bails to fallback
        'PAYPAL-AUTH-ALGO' => 'SHA256withRSA',
    ];
}

/**
 * @return array<string, mixed>
 */
function ppfEvent(string $type, string $orderId, string $resourceId = ''): array
{
    if (str_starts_with($type, 'CHECKOUT.ORDER.')) {
        $resource = ['id' => $orderId];
    } else {
        $resource = ['id' => $resourceId !== '' ? $resourceId : 'CAP-1', 'supplementary_data' => ['related_ids' => ['order_id' => $orderId]]];
    }

    return ['id' => 'WH-'.$orderId.'-'.$type, 'event_type' => $type, 'resource' => $resource];
}

/** Create a hosted-checkout row (Created) via a faked create call. */
function ppfInitiate(string $idem, string $orderId): Payment
{
    ppfFake(['*/v2/checkout/orders' => Http::response(ppfCreateBody($orderId), 201)]);

    Payments::flow('pay_link_paypal')->charge(Money::of('100.00', 'USD'))->idempotencyKey($idem)->execute();

    return Payment::query()->where('idempotency_key', $idem)->firstOrFail();
}

/**
 * A SINGLE Http::fake for a whole multi-phase test (Http::fake ACCUMULATES stubs — first-match
 * wins — so re-faking the same pattern is a trap). The order GET is a closure over $state, which
 * the test MUTATES between phases; create/capture/authorize/void/refund + token/verify are stubbed
 * once. `&$state` must be reassigned (not replaced) so the closure sees the new order.
 *
 * @param  array<string, mixed>  $state  the mutable retrieved-order body (passed BY REFERENCE)
 */
function ppfStateful(string $orderId, array &$state): void
{
    Http::fake([
        // The reactor's order-capture / order-authorize (PURE — the response is ignored). NB a
        // regular closure with use (&$state) — an arrow fn would capture $state BY VALUE.
        '*/v2/checkout/orders/*/capture' => function () use (&$state) {
            return Http::response($state, 201);
        },
        '*/v2/checkout/orders/*/authorize' => function () use (&$state) {
            return Http::response($state, 201);
        },
        // The authorization-capture / void / refund sub-resources.
        '*/v2/payments/authorizations/*/capture' => Http::response(['id' => 'CAP-NEW', 'status' => 'COMPLETED'], 201),
        '*/v2/payments/authorizations/*/void' => Http::response('', 204),
        '*/v2/payments/captures/*/refund' => Http::response(['id' => 'RF-1', 'status' => 'COMPLETED'], 201),
        // The create POST (exact-ending pattern — never matches the GET-by-id below).
        '*/v2/checkout/orders' => Http::response(ppfCreateBody($orderId), 201),
        // Every GET /v2/checkout/orders/{id} serves the CURRENT $state (mutated between phases).
        '*/v2/checkout/orders/*' => function () use (&$state) {
            return Http::response($state, 200);
        },
        '*/v1/oauth2/token' => Http::response(['access_token' => 'A21-flow-token', 'expires_in' => 32000], 200),
        '*/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS'], 200),
    ]);
}

// ── create → approve-link redirect → row keyed on the order id ────────────────

it('creates an order and redirects to the approve link, keying the row on the order id', function (): void {
    ppfFake(['*/v2/checkout/orders' => Http::response(ppfCreateBody('ORDER-CREATE-1'), 201)]);

    $pending = Payments::flow('pay_link_paypal')
        ->charge(Money::of('100.00', 'USD'))
        ->idempotencyKey('pp-create-1')
        ->returnUrl('https://merchant.example/thanks')
        ->execute();

    expect($pending->requiresAction())->toBeTrue()
        ->and($pending->redirectUrl())->toContain('checkoutnow?token=ORDER-CREATE-1')
        ->and($pending->status())->toBe(PaymentStatus::Created);

    $row = Payment::query()->where('idempotency_key', 'pp-create-1')->firstOrFail();
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and($row->gatewayReference())->toBe('ORDER-CREATE-1');   // single-axis order id

    // The create body carried intent CAPTURE + the MAJOR-unit amount + the driver-baked return_url.
    Http::assertSent(function ($request): bool {
        if (! str_ends_with($request->url(), '/v2/checkout/orders')) {
            return false;
        }
        $body = $request->data();

        return ($body['intent'] ?? null) === 'CAPTURE'
            && (($body['purchase_units'][0]['amount']['value'] ?? null) === '100.00')
            && (($body['purchase_units'][0]['amount']['currency_code'] ?? null) === 'USD')
            && (($body['payment_source']['paypal']['experience_context']['return_url'] ?? null) === 'https://merchant.example/thanks');
    });
});

// ── the order-approved webhook fires the reactor's PURE capture ───────────────

it('advances order-approved → Processing AND fires the queued capture reactor (no ledger write)', function (): void {
    $row = ppfInitiate('pp-approve-1', 'ORDER-APPROVE-1');
    expect($row->status())->toBe(PaymentStatus::Created);

    ppfFake([
        '*/v2/checkout/orders/*/capture' => Http::response(ppfOrder('ORDER-APPROVE-1', 'CAPTURE', 'COMPLETED', [ppfCapture('COMPLETED')]), 201),
        '*/v2/checkout/orders/*' => Http::response(ppfOrder('ORDER-APPROVE-1', 'CAPTURE', 'APPROVED'), 200),
    ]);

    $this->postJson('payments/webhook/paypal', ppfEvent('CHECKOUT.ORDER.APPROVED', 'ORDER-APPROVE-1'), ppfHeaders())
        ->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Processing)
        ->and($row->gatewayReference())->toBe('ORDER-APPROVE-1')   // never re-keyed (single axis)
        ->and(WebhookEvent::query()->count())->toBe(1);

    // The reactor fired the PURE outbound capture command (no PaymentCaptured yet — it writes nothing).
    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/v2/checkout/orders/ORDER-APPROVE-1/capture')
        && $request->method() === 'POST');
});

// ── CAPTURE.COMPLETED → Succeeded (cumulative amountCaptured) ─────────────────

it('advances a CAPTURE.COMPLETED webhook to Succeeded with the cumulative amountCaptured', function (): void {
    $state = ppfOrder('ORDER-CAPTURE-1', 'CAPTURE', 'APPROVED');
    ppfStateful('ORDER-CAPTURE-1', $state);

    Payments::flow('pay_link_paypal')->charge(Money::of('100.00', 'USD'))->idempotencyKey('pp-capture-1')->execute();
    $row = Payment::query()->where('idempotency_key', 'pp-capture-1')->firstOrFail();

    // order-approved → Processing (+ reactor capture).
    $this->postJson('payments/webhook/paypal', ppfEvent('CHECKOUT.ORDER.APPROVED', 'ORDER-CAPTURE-1'), ppfHeaders())->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Processing);

    // Flip the retrieved order to COMPLETED, then the CAPTURE.COMPLETED webhook → Succeeded.
    $state = ppfOrder('ORDER-CAPTURE-1', 'CAPTURE', 'COMPLETED', [ppfCapture('COMPLETED')]);
    $this->postJson('payments/webhook/paypal', ppfEvent('PAYMENT.CAPTURE.COMPLETED', 'ORDER-CAPTURE-1', 'CAP-COMPLETED-100.00'), ppfHeaders())->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->amountCaptured()->minorUnits())->toBe(10000)
        ->and(WebhookEvent::query()->count())->toBe(2);
});

// ── duplicate webhook 200-no-op (the claimed dedupe slot) ─────────────────────

it('200-no-ops a duplicate order-approved webhook (one dedupe slot)', function (): void {
    $row = ppfInitiate('pp-dupe-1', 'ORDER-DUPE-1');

    ppfFake([
        '*/v2/checkout/orders/*/capture' => Http::response(ppfOrder('ORDER-DUPE-1', 'CAPTURE', 'COMPLETED', [ppfCapture('COMPLETED')]), 201),
        '*/v2/checkout/orders/*' => Http::response(ppfOrder('ORDER-DUPE-1', 'CAPTURE', 'APPROVED'), 200),
    ]);

    $this->postJson('payments/webhook/paypal', ppfEvent('CHECKOUT.ORDER.APPROVED', 'ORDER-DUPE-1'), ppfHeaders())->assertStatus(200);
    $this->postJson('payments/webhook/paypal', ppfEvent('CHECKOUT.ORDER.APPROVED', 'ORDER-DUPE-1'), ppfHeaders())->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Processing)
        ->and(WebhookEvent::query()->count())->toBe(1);   // applied at most once
});

// ── refund (partial → PartiallyRefunded, then remainder → Refunded; INCREMENT ledger) ──

it('refunds a Succeeded order — partial then remainder, accumulating the increment', function (): void {
    $state = ppfOrder('ORDER-REFUND-1', 'CAPTURE', 'APPROVED');
    ppfStateful('ORDER-REFUND-1', $state);

    Payments::flow('pay_link_paypal')->charge(Money::of('100.00', 'USD'))->idempotencyKey('pp-refund-1')->execute();
    $row = Payment::query()->where('idempotency_key', 'pp-refund-1')->firstOrFail();

    $this->postJson('payments/webhook/paypal', ppfEvent('CHECKOUT.ORDER.APPROVED', 'ORDER-REFUND-1'), ppfHeaders())->assertStatus(200);

    $state = ppfOrder('ORDER-REFUND-1', 'CAPTURE', 'COMPLETED', [ppfCapture('COMPLETED')]);
    $this->postJson('payments/webhook/paypal', ppfEvent('PAYMENT.CAPTURE.COMPLETED', 'ORDER-REFUND-1', 'CAP-COMPLETED-100.00'), ppfHeaders())->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded);

    // A 40.00 partial refund → the driver returns the INCREMENT; the manager accumulates.
    Payments::refund($row->uuid(), Money::of('40.00', 'USD'), 'customer_request');
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::PartiallyRefunded)
        ->and($row->amountRefunded()->minorUnits())->toBe(4000);

    // The remaining 60.00 → cumulative 100.00 → Refunded (the capture now reads PARTIALLY_REFUNDED).
    $state = ppfOrder('ORDER-REFUND-1', 'CAPTURE', 'COMPLETED', [ppfCapture('PARTIALLY_REFUNDED')]);
    Payments::refund($row->uuid(), Money::of('60.00', 'USD'));
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Refunded)
        ->and($row->amountRefunded()->minorUnits())->toBe(10000);

    // The refund targeted the RESOLVED capture id, not the order id.
    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/v2/payments/captures/')
        && str_contains($request->url(), '/refund'));
});

// ── the AUTHORIZE flow: RequiresCapture → partial capture (cumulative) → void ──

it('drives the AUTHORIZE flow through RequiresCapture, partial capture, and void', function (): void {
    // Create an AUTHORIZE-intent order (authorize_capture flow).
    $state = ppfOrder('ORDER-AUTH-1', 'AUTHORIZE', 'APPROVED');
    ppfStateful('ORDER-AUTH-1', $state);

    Payments::flow('pay_auth_paypal')->charge(Money::of('100.00', 'USD'))->idempotencyKey('pp-auth-1')->execute();
    $row = Payment::query()->where('idempotency_key', 'pp-auth-1')->firstOrFail();
    expect($row->status())->toBe(PaymentStatus::Created);

    // order-approved → Processing; the reactor authorizes (POST /orders/{id}/authorize).
    $this->postJson('payments/webhook/paypal', ppfEvent('CHECKOUT.ORDER.APPROVED', 'ORDER-AUTH-1'), ppfHeaders())->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Processing);
    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/v2/checkout/orders/ORDER-AUTH-1/authorize') && $request->method() === 'POST');

    // PAYMENT.AUTHORIZATION.CREATED → the truth-GET shows an active hold → RequiresCapture.
    $state = ppfOrder('ORDER-AUTH-1', 'AUTHORIZE', 'COMPLETED', [], [ppfAuth('CREATED')]);
    $this->postJson('payments/webhook/paypal', ppfEvent('PAYMENT.AUTHORIZATION.CREATED', 'ORDER-AUTH-1', 'AUTH-1'), ppfHeaders())->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture);

    // Partial capture 40.00 via the authorization → the pre-retrieve resolves the auth id, the
    // follow-up shows the cumulative captured (40) with the hold still partially captured.
    $state = ppfOrder('ORDER-AUTH-1', 'AUTHORIZE', 'COMPLETED', [ppfCapture('COMPLETED', '40.00')], [ppfAuth('CREATED')]);
    Payments::capture($row->uuid(), Money::of('40.00', 'USD'));
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture)   // same-state, still capturable
        ->and($row->amountCaptured()->minorUnits())->toBe(4000);   // cumulative overlay
    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/v2/payments/authorizations/AUTH-1/capture'));

    // Void the remaining hold → Canceled.
    $state = ppfOrder('ORDER-AUTH-1', 'AUTHORIZE', 'COMPLETED', [ppfCapture('COMPLETED', '40.00')], [ppfAuth('PARTIALLY_CAPTURED')]);
    Payments::void($row->uuid());
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Canceled);
    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/v2/payments/authorizations/AUTH-1/void'));
});

// ── the retrieve-confirmed browser return collapses onto the webhook slot ─────

it('collapses the retrieve-confirmed browser return onto the webhook dedupe slot (no double-apply)', function (): void {
    $state = ppfOrder('ORDER-COLLAPSE-1', 'CAPTURE', 'APPROVED');
    ppfStateful('ORDER-COLLAPSE-1', $state);

    Payments::flow('pay_link_paypal')->charge(Money::of('100.00', 'USD'))->idempotencyKey('pp-collapse-1')->execute();
    $row = Payment::query()->where('idempotency_key', 'pp-collapse-1')->firstOrFail();

    $this->postJson('payments/webhook/paypal', ppfEvent('CHECKOUT.ORDER.APPROVED', 'ORDER-COLLAPSE-1'), ppfHeaders())->assertStatus(200);

    $state = ppfOrder('ORDER-COLLAPSE-1', 'CAPTURE', 'COMPLETED', [ppfCapture('COMPLETED')]);
    $this->postJson('payments/webhook/paypal', ppfEvent('PAYMENT.CAPTURE.COMPLETED', 'ORDER-COLLAPSE-1', 'CAP-COMPLETED-100.00'), ppfHeaders())->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and(WebhookEvent::query()->count())->toBe(2);

    // The UNSIGNED browser return performs a server-side GET of the SAME COMPLETED order → the
    // IDENTICAL eventId (fixed sentinel) → a clean duplicate no-op (200), NOT a second apply.
    $this->get('payments/webhook/paypal/return?token=ORDER-COLLAPSE-1')->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and(WebhookEvent::query()->count())->toBe(2);   // still TWO slots — the return collapsed
});

// ── a forged return token → 400 ───────────────────────────────────────────────

it('400s a forged return token (PayPal 404) and leaves the row untouched', function (): void {
    $row = ppfInitiate('pp-forged-1', 'ORDER-FORGED-1');

    // A bogus token → the server-side order GET 404s → WebhookSignatureException → 400.
    ppfFake(['*/v2/checkout/orders/*' => Http::response(['name' => 'RESOURCE_NOT_FOUND'], 404)]);
    $this->get('payments/webhook/paypal/return?token=NOT-A-REAL-ORDER')->assertStatus(400);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and(WebhookEvent::query()->count())->toBe(0);
});

// ── boot: both flows light; disclaimed CreateIntent boot-rejects ──────────────

it('boots BOTH the hosted_checkout AND authorize_capture flows on paypal', function (): void {
    $this->app->make(ConfigValidator::class)->validate();

    expect(true)->toBeTrue();
});

it('fails a disclaimed-capability flow on paypal LOUDLY at ConfigValidator boot', function (): void {
    config()->set('payments.flows.pay_disclaimed', [
        'gateway' => 'paypal',
        'strategy' => 'payment_intent',   // requires Capability::CreateIntent — honestly disclaimed
        'params' => [],
    ]);

    $validator = $this->app->make(ConfigValidator::class);

    expect(fn () => $validator->validate())->toThrow(UnsupportedCapability::class);
});
