<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\PaymentAuthorized;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\AuthorizeCaptureFlow;
use Gulf\Payments\Flows\HostedCheckoutFlow;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Gateways\Tamara\TamaraConfig;
use Gulf\Payments\Gateways\Tamara\TamaraErrorMapper;
use Gulf\Payments\Gateways\Tamara\TamaraGateway;
use Gulf\Payments\Gateways\Tamara\TamaraJwtVerifier;
use Gulf\Payments\Gateways\Tamara\TamaraServiceProvider;
use Gulf\Payments\Gateways\Tamara\TamaraStatusMapper;
use Gulf\Payments\Gateways\Tamara\TamaraWebhookParser;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Support\ConfigValidator;
use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/**
 * v2.5.0 (Tamara) — the END-TO-END driver proof through the REAL package plumbing
 * (facade → HostedCheckoutFlow → TamaraGateway → WebhookController → the config-gated
 * queued authorise reactor), entirely network-free via Http::fake() and genuinely-signed
 * tamaraToken JWTs (via TamaraJwtVerifier::sign — never a hand-pasted token).
 *
 * It exercises the SINGLE-AXIS reference model (order_id, never re-keyed), the
 * webhook-driven-authorise SEAM (order_approved → Processing → the reactor fires
 * POST /orders/{id}/authorise → order_authorised → RequiresCapture, with EXACTLY ONE
 * PaymentAuthorized), the manual-capture money lifecycle (capture cumulative / void /
 * refund increment), the cancel-in-approved 409 distinct decline, the retrieve-based
 * return collapse, the hostile-gatewayOptions guard, and the LOUD disclaim at boot.
 */
const TM_NOTIFICATION_TOKEN = 'tamara_feature_notification_token_000001';
const TM_API_TOKEN = 'tamara_api_feature';
const TM_ORDER_ID = 'ord_a1b2c3d4-0000-4000-8000-000000000009';

beforeEach(function (): void {
    $config = TamaraConfig::fromArray([
        'api_token' => TM_API_TOKEN,
        'notification_token' => TM_NOTIFICATION_TOKEN,
        'base_url' => 'https://api-sandbox.tamara.co',
        'currencies' => ['SAR', 'AED', 'BHD', 'KWD', 'OMR'],
    ]);
    $status = new TamaraStatusMapper;

    $this->driver = new TamaraGateway(
        $config,
        $status,
        new TamaraErrorMapper,
        new TamaraWebhookParser($config, $status),
    );

    // The auto_authorise flag must be TRUE so the reactor's shouldQueue() gate enqueues.
    config()->set('payments.gateways.tamara', [
        'driver' => TamaraGateway::class,
        'auto_authorise' => true,
    ]);
    config()->set('payments.flows.pay_link_tamara', [
        'gateway' => 'tamara',
        'strategy' => 'hosted_checkout',
        'params' => ['mode' => 'payment'],
    ]);
    // The reactor is a QUEUED listener — run it synchronously so the seam is observable.
    config()->set('queue.default', 'sync');

    $driver = $this->driver;
    Payments::extend('tamara', fn () => $driver);

    $manager = $this->app->make(GatewayManager::class);
    $manager->registerFlow(HostedCheckoutFlow::name(), HostedCheckoutFlow::class);
    $manager->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class);

    // Register the Tamara provider so its boot() wires the authorise-seam reactor
    // (Event::listen(PaymentProcessing → AuthorizeApprovedOrder)) — the sole sanctioned
    // registration. The extended driver still wins in the GatewayManager.
    $this->app->register(TamaraServiceProvider::class);

    Route::post('payments/webhook/{gateway}', WebhookController::class)
        ->middleware('api')->name('payments.webhook');
    Route::get('payments/webhook/{gateway}/return', [WebhookController::class, 'return'])
        ->middleware('api')->name('payments.webhook.return');
});

/** The faked POST /checkout 200 body (order_id is the single ledger key). */
function tmCheckout(): array
{
    return [
        'order_id' => TM_ORDER_ID,
        'checkout_id' => 'chk_feature',
        'checkout_url' => 'https://checkout.tamara.co/'.TM_ORDER_ID,
        'status' => 'new',
    ];
}

/**
 * A retrieved Tamara order object at a given status (GET /orders/{id} — the truth source).
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function tmOrder(string $status, array $overrides = []): array
{
    return array_merge([
        'order_id' => TM_ORDER_ID,
        'status' => $status,
        'total_amount' => ['amount' => '300.00', 'currency' => 'SAR'],
        'updated_at' => '2026-01-01T00:05:00Z',
        'created_at' => '2026-01-01T00:00:00Z',
    ], $overrides);
}

/**
 * The webhook SIGNAL body (order_id + event_type + a poisoned data[] the driver ignores).
 *
 * @return array<string, mixed>
 */
function tmWebhookBody(string $eventType): array
{
    return [
        'order_id' => TM_ORDER_ID,
        'order_reference_id' => 'feature',
        'event_type' => $eventType,
        'data' => [],
    ];
}

/**
 * A genuinely-signed tamaraToken bearer header (signed with the feature notification token).
 *
 * @return array<string, string>
 */
function tmSignedHeaders(): array
{
    $token = (new TamaraJwtVerifier(TM_NOTIFICATION_TOKEN))->sign([
        'order_id' => TM_ORDER_ID,
        'event_type' => 'order',
        'exp' => time() + 3600,
    ]);

    return ['Authorization' => 'Bearer '.$token];
}

function initiateTamaraCheckout(string $idem): Payment
{
    Http::fake(['*/checkout' => Http::response(tmCheckout(), 200)]);

    Payments::flow('pay_link_tamara')
        ->charge(Money::of('300.00', 'SAR'))
        ->idempotencyKey($idem)
        ->execute();

    return Payment::query()->where('idempotency_key', $idem)->firstOrFail();
}

it('initiates a hosted checkout redirect to the checkout_url and keys the row on order_id', function (): void {
    Http::fake(['*/checkout' => Http::response(tmCheckout(), 200)]);

    $pending = Payments::flow('pay_link_tamara')
        ->charge(Money::of('300.00', 'SAR'))
        ->idempotencyKey('tm-init')
        ->execute();

    expect($pending->requiresAction())->toBeTrue()
        ->and($pending->redirectUrl())->toContain('checkout.tamara.co/'.TM_ORDER_ID)
        ->and($pending->status())->toBe(PaymentStatus::Created);

    $row = Payment::query()->where('idempotency_key', 'tm-init')->firstOrFail();
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and($row->gatewayReference())->toBe(TM_ORDER_ID);

    // The checkout body carried the MAJOR-unit {amount, currency} object + the synthesized
    // order_reference_id (= idempotency key).
    Http::assertSent(function ($request): bool {
        $body = $request->data();

        return str_ends_with($request->url(), '/checkout')
            && (($body['total_amount']['amount'] ?? null) === '300.00')
            && (($body['total_amount']['currency'] ?? null) === 'SAR')
            && (($body['order_reference_id'] ?? null) === 'tm-init');
    });
});

it('DISCARDS hostile gatewayOptions overriding driver-owned keys, passing through Tier-3 overrides', function (): void {
    Http::fake(['*/checkout' => Http::response(tmCheckout(), 200)]);

    Payments::flow('pay_link_tamara')
        ->charge(Money::of('300.00', 'SAR'))
        ->idempotencyKey('tm-hostile')
        ->returnUrl('https://merchant.example/thanks')
        ->withGatewayOptions([
            // Hostile attempts at the PROTECTED driver-owned keys:
            'total_amount' => ['amount' => '0.01', 'currency' => 'USD'],
            'shipping_amount' => ['amount' => '99.00', 'currency' => 'USD'],
            'tax_amount' => ['amount' => '99.00', 'currency' => 'USD'],
            'order_reference_id' => 'attacker-ref',
            'merchant_url' => ['success' => 'https://evil.example/steal'],
            // Legitimate Tier-3 approval-rate overrides (never protected):
            'description' => 'Real per-charge description',
            'consumer' => ['first_name' => 'Real', 'last_name' => 'Buyer', 'email' => 'real@x.test', 'phone_number' => '500000001'],
        ])
        ->execute();

    Http::assertSent(function ($request): bool {
        if (! str_ends_with($request->url(), '/checkout')) {
            return false;
        }
        $body = $request->data();
        $merchantUrl = (string) json_encode($body['merchant_url'] ?? []);

        return
            // PROTECTED — the driver-owned values win over every hostile override.
            (($body['total_amount']['amount'] ?? null) === '300.00')
            && (($body['total_amount']['currency'] ?? null) === 'SAR')
            && (($body['shipping_amount']['amount'] ?? null) === '0.00')
            && (($body['tax_amount']['amount'] ?? null) === '0.00')
            && (($body['order_reference_id'] ?? null) === 'tm-hostile')
            && str_contains($merchantUrl, 'tamara_ref=tm-hostile')
            && ! str_contains($merchantUrl, 'evil.example')
            // PASSTHROUGH — the Tier-3 overrides landed as intended.
            && (($body['description'] ?? null) === 'Real per-charge description')
            && (($body['consumer']['first_name'] ?? null) === 'Real');
    });
});

it('advances order_approved → Processing AND fires the queued authorise reactor', function (): void {
    $row = initiateTamaraCheckout('tm-approved');

    Http::fake([
        '*/orders/*/authorise' => Http::response(['order_id' => TM_ORDER_ID, 'status' => 'authorised'], 200),
        '*/orders/*' => Http::response(tmOrder('approved'), 200),
    ]);

    $this->postJson('payments/webhook/tamara', tmWebhookBody('order_approved'), tmSignedHeaders())->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Processing)
        ->and($row->gatewayReference())->toBe(TM_ORDER_ID)   // never re-keyed (single axis)
        ->and(WebhookEvent::query()->count())->toBe(1);

    // The reactor fired the PURE outbound authorise command (no ledger write).
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/orders/'.TM_ORDER_ID.'/authorise')
        && $request->method() === 'POST');
});

it('lands RequiresCapture via approved→authorised with EXACTLY ONE PaymentAuthorized (sole-writer)', function (): void {
    $row = initiateTamaraCheckout('tm-seam');

    $authorized = 0;
    Event::listen(PaymentAuthorized::class, function () use (&$authorized): void {
        $authorized++;
    });

    // ONE fake for the whole sequence: Http::fake ACCUMULATES stubs (first-match wins), so
    // a single '*/orders/*' Http::sequence must serve each webhook's retrieve in order —
    // the order_approved retrieve (approved), then the order_authorised retrieve (authorised).
    // The authorise sub-resource is a NON-overlapping flat stub the reactor's POST hits.
    Http::fake([
        '*/orders/*/authorise' => Http::response(['order_id' => TM_ORDER_ID, 'status' => 'authorised'], 200),
        '*/orders/'.TM_ORDER_ID => Http::sequence()
            ->push(tmOrder('approved'), 200)
            ->push(tmOrder('authorised'), 200),
    ]);

    // order_approved → Processing; the reactor authorises (NO ledger write → NO PaymentAuthorized).
    $this->postJson('payments/webhook/tamara', tmWebhookBody('order_approved'), tmSignedHeaders())->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Processing);
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/orders/'.TM_ORDER_ID.'/authorise'));

    // order_authorised → RequiresCapture; the webhook is the SOLE applier → PaymentAuthorized ONCE.
    $this->postJson('payments/webhook/tamara', tmWebhookBody('order_authorised'), tmSignedHeaders())->assertStatus(200);
    $row->refresh();

    expect($row->status())->toBe(PaymentStatus::RequiresCapture)
        ->and($authorized)->toBe(1)                          // exactly one, across the whole sequence
        ->and(WebhookEvent::query()->count())->toBe(2);      // two DISTINCT slots (approved ≠ authorised)
});

it('400s a bad-JWT webhook and leaves the row untouched', function (): void {
    $row = initiateTamaraCheckout('tm-badjwt');

    Http::fake(['*/orders/*' => Http::response(tmOrder('approved'), 200)]);

    // A forged bearer token (signed with the wrong secret) → WebhookSignatureException → 400.
    $forged = (new TamaraJwtVerifier('a-totally-different-secret'))->sign(['order_id' => TM_ORDER_ID]);
    $this->postJson('payments/webhook/tamara', tmWebhookBody('order_approved'), ['Authorization' => 'Bearer '.$forged])
        ->assertStatus(400);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and(WebhookEvent::query()->count())->toBe(0);
});

it('captures the full amount to Succeeded with the cumulative captured total', function (): void {
    $row = initiateTamaraCheckout('tm-capture-full');

    // ONE '*/orders/*' sequence for the whole test (Http::fake accumulates, first-match
    // wins): the order_authorised retrieve (authorised), then the capture's required
    // follow-up retrieve (fully_captured). '*/payments/capture' is a non-overlapping stub.
    Http::fake([
        '*/payments/capture' => Http::response(['order_id' => TM_ORDER_ID], 200),
        '*/orders/'.TM_ORDER_ID => Http::sequence()
            ->push(tmOrder('authorised'), 200)
            ->push(tmOrder('fully_captured', ['captured_amount' => ['amount' => '300.00', 'currency' => 'SAR']]), 200),
    ]);

    $this->postJson('payments/webhook/tamara', tmWebhookBody('order_authorised'), tmSignedHeaders())->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture);

    Payments::capture($row->uuid(), Money::of('300.00', 'SAR'));

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->amountCaptured()->minorUnits())->toBe(30000);
});

it('accumulates two sequential partial captures to the cumulative total (the capture-direction MyFatoorah-analogue)', function (): void {
    // capture() returns the CUMULATIVE captured_amount from the follow-up GET and
    // applyLedger OVERLAYS it, so 100+100 must land 200.00 (20000), NOT the last
    // increment (10000) and NOT stuck at the first. The retrieve sequence serves the
    // growing snapshot to each capture's follow-up GET (a single flat stub would serve
    // the stale first snapshot to both — the Http::fake first-match-wins trap).
    $row = initiateTamaraCheckout('tm-capture-accumulate');

    Http::fake([
        '*/payments/capture' => Http::response(['order_id' => TM_ORDER_ID], 200),
        '*/orders/'.TM_ORDER_ID => Http::sequence()
            ->push(tmOrder('authorised'), 200)
            ->push(tmOrder('partially_captured', ['captured_amount' => ['amount' => '100.00', 'currency' => 'SAR']]), 200)
            ->push(tmOrder('partially_captured', ['captured_amount' => ['amount' => '200.00', 'currency' => 'SAR']]), 200),
    ]);

    $this->postJson('payments/webhook/tamara', tmWebhookBody('order_authorised'), tmSignedHeaders())->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture);

    Payments::capture($row->uuid(), Money::of('100.00', 'SAR'));
    $row->refresh();
    expect($row->amountCaptured()->minorUnits())->toBe(10000)
        ->and($row->status())->toBe(PaymentStatus::RequiresCapture);

    Payments::capture($row->uuid(), Money::of('100.00', 'SAR'));
    $row->refresh();
    expect($row->amountCaptured()->minorUnits())->toBe(20000)          // CUMULATIVE, not the 10000 increment
        ->and($row->status())->toBe(PaymentStatus::RequiresCapture);   // 200 of 300 → still capturable
});

it('keeps a partial capture at RequiresCapture (same-state) with the cumulative captured overlay', function (): void {
    $row = initiateTamaraCheckout('tm-capture-partial');

    Http::fake([
        '*/payments/capture' => Http::response(['order_id' => TM_ORDER_ID], 200),
        '*/orders/'.TM_ORDER_ID => Http::sequence()
            ->push(tmOrder('authorised'), 200)
            ->push(tmOrder('partially_captured', ['captured_amount' => ['amount' => '100.00', 'currency' => 'SAR']]), 200),
    ]);

    $this->postJson('payments/webhook/tamara', tmWebhookBody('order_authorised'), tmSignedHeaders())->assertStatus(200);

    Payments::capture($row->uuid(), Money::of('100.00', 'SAR'));

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture)   // same-state, still capturable
        ->and($row->amountCaptured()->minorUnits())->toBe(10000);   // cumulative overlay
});

it('voids an authorised order to Canceled via cancel', function (): void {
    $row = initiateTamaraCheckout('tm-void');

    // The '*/orders/*' sequence serves: the webhook retrieve (authorised), the void's
    // pre-retrieve for the cancel amount (authorised), then the post-cancel retrieve
    // (canceled). '*/orders/*/cancel' is a non-overlapping stub the cancel POST hits.
    Http::fake([
        '*/orders/*/cancel' => Http::response([], 200),
        '*/orders/'.TM_ORDER_ID => Http::sequence()
            ->push(tmOrder('authorised'), 200)
            ->push(tmOrder('authorised'), 200)
            ->push(tmOrder('canceled', ['canceled_amount' => ['amount' => '300.00', 'currency' => 'SAR']]), 200),
    ]);

    $this->postJson('payments/webhook/tamara', tmWebhookBody('order_authorised'), tmSignedHeaders())->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture);

    Payments::void($row->uuid());

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Canceled);
});

it('maps a cancel-in-approved 409 to a non-retryable cancel_not_authorised decline', function (): void {
    // The pre-retrieve succeeds (approved order carries total_amount); the cancel POST 409s.
    Http::fake([
        '*/orders/*/cancel' => Http::response(['message' => 'Cannot cancel orders in approved state'], 409),
        '*/orders/*' => Http::response(tmOrder('approved'), 200),
    ]);

    expect(fn () => $this->driver->void(TM_ORDER_ID))->toThrow(PaymentDeclinedException::class);

    try {
        $this->driver->void(TM_ORDER_ID);
    } catch (PaymentDeclinedException $e) {
        expect($e->declineCode())->toBe('cancel_not_authorised');
    }
});

it('refunds a Succeeded row — partial → PartiallyRefunded, then remainder → Refunded', function (): void {
    $row = initiateTamaraCheckout('tm-refund');

    // ONE '*/orders/*' sequence: the webhook retrieve (authorised), then the capture's
    // follow-up retrieve (fully_captured). The two POST-only refunds (explicit amounts, no
    // pre-retrieve) ride a NON-overlapping '*/payments/simplified-refund/*' sequence — GENUINE
    // per-call responses (the non-masking Tabby lesson); the capture POST is separate again.
    Http::fake([
        '*/payments/capture' => Http::response(['order_id' => TM_ORDER_ID], 200),
        '*/payments/simplified-refund/*' => Http::sequence()
            ->push(['id' => 're_1', 'status' => 'partially_refunded'], 200)
            ->push(['id' => 're_2', 'status' => 'fully_refunded'], 200),
        '*/orders/'.TM_ORDER_ID => Http::sequence()
            ->push(tmOrder('authorised'), 200)
            ->push(tmOrder('fully_captured', ['captured_amount' => ['amount' => '300.00', 'currency' => 'SAR']]), 200),
    ]);

    $this->postJson('payments/webhook/tamara', tmWebhookBody('order_authorised'), tmSignedHeaders())->assertStatus(200);

    // Capture the full amount → Succeeded (the post-capture refund precondition).
    Payments::capture($row->uuid(), Money::of('300.00', 'SAR'));
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded);

    // A 100.00 partial refund → the driver returns the INCREMENT; the manager accumulates.
    Payments::refund($row->uuid(), Money::of('100.00', 'SAR'), 'customer_request');
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::PartiallyRefunded)
        ->and($row->amountRefunded()->minorUnits())->toBe(10000);

    // The remaining 200.00 → cumulative 300.00 → Refunded.
    Payments::refund($row->uuid(), Money::of('200.00', 'SAR'));
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Refunded)
        ->and($row->amountRefunded()->minorUnits())->toBe(30000);
});

it('collapses the retrieve-confirmed browser return onto the webhook dedupe slot (no double-apply)', function (): void {
    $row = initiateTamaraCheckout('tm-collapse');

    // ONE '*/orders/*' sequence serves BOTH channels' retrieves of the SAME authorised order:
    // the webhook first (claims the slot → RequiresCapture), then the browser return.
    Http::fake([
        '*/orders/'.TM_ORDER_ID => Http::sequence()
            ->push(tmOrder('authorised'), 200)
            ->push(tmOrder('authorised'), 200),
    ]);

    $this->postJson('payments/webhook/tamara', tmWebhookBody('order_authorised'), tmSignedHeaders())->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture)
        ->and(WebhookEvent::query()->count())->toBe(1);

    // The UNSIGNED browser return performs a SERVER-SIDE GET /orders/{id} of the SAME order
    // → the IDENTICAL eventId (fixed sentinel) → a clean duplicate no-op (200), NOT a second apply.
    $this->get('payments/webhook/tamara/return?order_id='.TM_ORDER_ID)->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture)
        ->and(WebhookEvent::query()->count())->toBe(1);   // still ONE slot — collapsed
});

it('fails a disclaimed-capability flow on tamara LOUDLY at ConfigValidator boot', function (string $strategy): void {
    // payment_intent requires Capability::CreateIntent and authorize_capture requires
    // Capability::Authorize — BOTH honestly disclaimed by Tamara (hosted-only BNPL; its
    // authorise is the webhook-driven side-interface, NOT the sync authorize() primitive).
    $this->app->make(GatewayManager::class)
        ->registerFlow(AuthorizeCaptureFlow::name(), AuthorizeCaptureFlow::class);

    config()->set('payments.flows.pay_disclaimed', [
        'gateway' => 'tamara',
        'strategy' => $strategy,
        'params' => [],
    ]);

    $validator = $this->app->make(ConfigValidator::class);

    expect(fn () => $validator->validate())->toThrow(UnsupportedCapability::class);
})->with(['payment_intent', 'authorize_capture']);
