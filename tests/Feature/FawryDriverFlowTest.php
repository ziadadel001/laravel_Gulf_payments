<?php

declare(strict_types=1);

use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\ActionType;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\AuthorizeCaptureFlow;
use Gulf\Payments\Flows\HostedCheckoutFlow;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\Flows\SaveCardFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Gateways\Fawry\FawryConfig;
use Gulf\Payments\Gateways\Fawry\FawryErrorMapper;
use Gulf\Payments\Gateways\Fawry\FawryGateway;
use Gulf\Payments\Gateways\Fawry\FawrySignature;
use Gulf\Payments\Gateways\Fawry\FawryStatusMapper;
use Gulf\Payments\Gateways\Fawry\FawryWebhookParser;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Support\ConfigValidator;
use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/**
 * v2.10.0 (Fawry) — the END-TO-END driver proof through the REAL package plumbing (facade →
 * HostedCheckoutFlow / AuthorizeCaptureFlow → FawryGateway → WebhookController), network-free.
 *
 * Its make-or-break axes: (1) THE PayAtFawry PENDING MODEL — a checkout that returns NO redirect,
 * a row that sits at `processing` (for DAYS) with the cash `referenceNumber` in raw, resolved by
 * a signed PAID webhook; (2) the CARD branch returns a RedirectPost (NO HTTP); (3) the plain-SHA-
 * not-HMAC webhook verify (a BODY messageSignature); (4) the single-axis merchantRefNum ledger;
 * (5) the routed void (unpaid reference vs card hold); (6) the capture-cumulative / refund-
 * increment asymmetry with the required Status V2 follow-up; and (7) the retrieve-confirmed return
 * collapse. MAJOR-unit 2dp EGP amounts throughout.
 */
const FAWRY_FLOW_MERCHANT_CODE = '770000017462';
const FAWRY_FLOW_SECRET = 'flowsecret';
const FAWRY_FLOW_REFERENCE_NUMBER = '9008137355';

beforeEach(function (): void {
    $config = FawryConfig::fromArray([
        'merchant_code' => FAWRY_FLOW_MERCHANT_CODE,
        'secure_key' => FAWRY_FLOW_SECRET,
        'base_url' => 'https://atfawry.fawrystaging.com',
        'currencies' => ['EGP'],
    ]);
    $status = new FawryStatusMapper;

    $this->driver = new FawryGateway(
        $config,
        $status,
        new FawryErrorMapper,
        new FawryWebhookParser($config, $status),
    );

    config()->set('payments.gateways.fawry', ['driver' => FawryGateway::class]);
    config()->set('payments.flows.pay_link_fawry', [
        'gateway' => 'fawry',
        'strategy' => 'hosted_checkout',
        'params' => ['mode' => 'payment'],
    ]);
    config()->set('payments.flows.pay_auth_fawry', [
        'gateway' => 'fawry',
        'strategy' => 'authorize_capture',
        'params' => ['capture' => 'manual'],
    ]);

    $driver = $this->driver;
    Payments::extend('fawry', fn () => $driver);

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
 * A signed Fawry Notification V2 body (the messageSignature is a BODY FIELD, plain SHA-256).
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function fawryWebhookBody(string $merchantRef, array $overrides = []): array
{
    $fields = array_merge([
        'fawryRefNumber' => FAWRY_FLOW_REFERENCE_NUMBER,
        'merchantRefNumber' => $merchantRef,
        'paymentAmount' => '250.00',
        'orderAmount' => '250.00',
        'orderStatus' => 'PAID',
        'paymentMethod' => 'PayAtFawry',
        'paymentRefrenceNumber' => 'PMT-'.$merchantRef,
        'paymentTime' => 1704067200000,
    ], $overrides);

    $fields['messageSignature'] = (new FawrySignature(FAWRY_FLOW_SECRET))->signNotification($fields);

    return $fields;
}

/** POST a genuinely-signed Fawry Notification V2 (the signature is a BODY FIELD, not a header). */
function fawryPostWebhook(object $test, array $body, ?string $signature = null): TestResponse
{
    if ($signature !== null) {
        $body['messageSignature'] = $signature;
    }
    $raw = (string) json_encode($body);

    return $test->call('POST', 'payments/webhook/fawry', [], [], [], ['CONTENT_TYPE' => 'application/json'], $raw);
}

/** Initiate a PayAtFawry pending sale over a faked charge → the row sits at `processing`. */
function initiateFawryPending(string $idem): Payment
{
    Http::fake(['*payments/charge*' => Http::response([
        'statusCode' => 200,
        'statusDescription' => 'Operation done successfully',
        'referenceNumber' => FAWRY_FLOW_REFERENCE_NUMBER,
        'merchantRefNumber' => $idem,
        'orderStatus' => 'NEW',
    ], 200)]);

    Payments::flow('pay_link_fawry')->charge(Money::of('250.00', 'EGP'))->idempotencyKey($idem)->execute();

    return Payment::query()->where('idempotency_key', $idem)->firstOrFail();
}

// ── THE HEADLINE: the PayAtFawry pending-reference model (§0.1) ────────────────

it('initiates a PayAtFawry charge to a pending Processing row with NO action and the referenceNumber in raw', function (): void {
    Http::fake(['*payments/charge*' => Http::response([
        'statusCode' => 200,
        'referenceNumber' => FAWRY_FLOW_REFERENCE_NUMBER,
        'merchantRefNumber' => 'fawry-pending-0001',
        'orderStatus' => 'NEW',
    ], 200)]);

    $pending = Payments::flow('pay_link_fawry')
        ->charge(Money::of('250.00', 'EGP'))
        ->idempotencyKey('fawry-pending-0001')
        ->execute();

    // NO redirect — the customer pays cash against the referenceNumber; the row sits Processing.
    expect($pending->requiresAction())->toBeFalse()
        ->and($pending->status())->toBe(PaymentStatus::Processing)
        ->and($pending->result()->raw->get('referenceNumber'))->toBe(FAWRY_FLOW_REFERENCE_NUMBER);

    $row = Payment::query()->where('idempotency_key', 'fawry-pending-0001')->firstOrFail();
    expect($row->status())->toBe(PaymentStatus::Processing)
        ->and($row->gatewayReference())->toBe('fawry-pending-0001');   // single-axis merchantRefNum
});

it('advances a pending PayAtFawry row to Succeeded on a signed PAID webhook (ledger = orderAmount)', function (): void {
    $row = initiateFawryPending('fawry-sale-0001');
    expect($row->status())->toBe(PaymentStatus::Processing);

    fawryPostWebhook($this, fawryWebhookBody('fawry-sale-0001'))->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->amountCaptured()->minorUnits())->toBe(25000)   // orderAmount 250.00, NOT paymentAmount
        ->and(WebhookEvent::query()->count())->toBe(1);
});

it('200-no-ops a duplicate PAID webhook (the claimed dedupe slot)', function (): void {
    $row = initiateFawryPending('fawry-dupe-0001');

    fawryPostWebhook($this, fawryWebhookBody('fawry-dupe-0001'))->assertStatus(200);
    fawryPostWebhook($this, fawryWebhookBody('fawry-dupe-0001'))->assertStatus(200);   // redelivery

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and(WebhookEvent::query()->count())->toBe(1);   // applied at most once
});

it('closes a pending row to Expired on a signed EXPIRED webhook (the reference lapsed)', function (): void {
    $row = initiateFawryPending('fawry-expire-0001');

    fawryPostWebhook($this, fawryWebhookBody('fawry-expire-0001', ['orderStatus' => 'EXPIRED']))->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Expired);
});

it('200-IGNORES a NEW order-creation notification (the pending row stays Processing)', function (): void {
    $row = initiateFawryPending('fawry-new-0001');

    fawryPostWebhook($this, fawryWebhookBody('fawry-new-0001', ['orderStatus' => 'NEW', 'paymentRefrenceNumber' => '']))
        ->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Processing)
        ->and(WebhookEvent::query()->count())->toBe(0);   // the 200-ignore burns no slot
});

// ── Webhook verify boundary (plain-SHA, BODY messageSignature) ────────────────

it('400s a bad-signature webhook and leaves the row untouched', function (): void {
    $row = initiateFawryPending('fawry-badsig-0001');

    fawryPostWebhook($this, fawryWebhookBody('fawry-badsig-0001'), 'forged-digest')->assertStatus(400);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Processing)
        ->and(WebhookEvent::query()->count())->toBe(0);
});

it('400s a webhook with no messageSignature FIELD (missing_signature)', function (): void {
    initiateFawryPending('fawry-nosig-0001');

    $body = fawryWebhookBody('fawry-nosig-0001');
    unset($body['messageSignature']);
    $raw = (string) json_encode($body);
    $this->call('POST', 'payments/webhook/fawry', [], [], [], ['CONTENT_TYPE' => 'application/json'], $raw)
        ->assertStatus(400);

    expect(WebhookEvent::query()->count())->toBe(0);
});

it('fails a webhook CLOSED when the configured secure_key is empty', function (): void {
    $emptyConfig = FawryConfig::fromArray([
        'merchant_code' => FAWRY_FLOW_MERCHANT_CODE,
        'secure_key' => '',   // empty → fail closed
        'currencies' => ['EGP'],
    ]);
    $status = new FawryStatusMapper;
    $emptyDriver = new FawryGateway($emptyConfig, $status, new FawryErrorMapper, new FawryWebhookParser($emptyConfig, $status));
    Payments::extend('fawry', fn () => $emptyDriver);

    fawryPostWebhook($this, fawryWebhookBody('fawry-empty-0001'))->assertStatus(400);

    expect(WebhookEvent::query()->count())->toBe(0);
});

// ── The CARD branch: a signed RedirectPost, NO HTTP (§0.2) ────────────────────

it('builds a signed RedirectPost for a CARD checkout with NO HTTP', function (): void {
    Http::fake();

    $response = $this->driver->createCheckoutSession(new FlowContext(
        amount: Money::of('250.00', 'EGP'),
        idempotencyKey: 'fawry-card-0001',
        paymentMethod: 'CARD',
    ));

    expect($response->status())->toBe(PaymentStatus::Created);

    $action = $response->action();
    expect($action)->not->toBeNull()
        ->and($action->type)->toBe(ActionType::RedirectPost)
        ->and($action->method)->toBe('POST')
        ->and($action->url)->toContain('atfawry.fawrystaging.com')
        ->and($action->url)->toContain('/fawrypay-api/api/payments/init');

    $params = $action->parameters;
    expect($params['merchantRefNum'])->toBe('fawry-card-0001')
        ->and($params['merchantCode'])->toBe(FAWRY_FLOW_MERCHANT_CODE)
        ->and($params['amount'])->toBe('250.00')       // MAJOR-unit 2dp, never piasters
        ->and($params['currencyCode'])->toBe('EGP')
        ->and($params['paymentMethod'])->toBe('CARD')
        ->and($params['chargeItems'])->toBeString()    // flattened to JSON for the hidden-input form
        ->and($params['signature'])->toBeString();

    Http::assertNothingSent();   // the CARD branch is a LOCAL build
});

// ── authorize (token) → capture (CAPTURE + REQUIRED Status V2 follow-up) ──────

it('authorizes with a card token to RequiresCapture, then captures full to Succeeded (cumulative)', function (): void {
    // The token charge → statusCode 200 with no 3DS redirect → RequiresCapture synchronously.
    Http::fake(['*payments/charge*' => Http::response(['statusCode' => 200, 'merchantRefNumber' => 'fawry-auth-full'], 200)]);

    Payments::flow('pay_auth_fawry')
        ->charge(Money::of('250.00', 'EGP'))
        ->idempotencyKey('fawry-auth-full')
        ->withGatewayOptions(['card_token' => 'tok_test_123', 'cvv' => '123'])
        ->execute();

    $row = Payment::query()->where('idempotency_key', 'fawry-auth-full')->firstOrFail();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture)
        ->and($row->gatewayReference())->toBe('fawry-auth-full');

    // CAPTURE + the REQUIRED Status V2 follow-up (PAID → fully captured → Succeeded).
    Http::fake([
        '*api/payment/capture*' => Http::response(['statusCode' => 200], 200),
        '*payments/status/v2*' => Http::response([
            'statusCode' => 200,
            'merchantRefNumber' => 'fawry-auth-full',
            'referenceNumber' => FAWRY_FLOW_REFERENCE_NUMBER,
            'orderStatus' => 'PAID',
            'orderAmount' => '250.00',
            'captureAmount' => '250.00',
        ], 200),
    ]);

    Payments::capture($row->uuid(), Money::of('250.00', 'EGP'));

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->amountCaptured()->minorUnits())->toBe(25000);
});

it('keeps a partial capture at RequiresCapture with the cumulative overlay', function (): void {
    Http::fake(['*payments/charge*' => Http::response(['statusCode' => 200, 'merchantRefNumber' => 'fawry-partcap'], 200)]);

    Payments::flow('pay_auth_fawry')
        ->charge(Money::of('250.00', 'EGP'))
        ->idempotencyKey('fawry-partcap')
        ->withGatewayOptions(['card_token' => 'tok_test_123'])
        ->execute();

    $row = Payment::query()->where('idempotency_key', 'fawry-partcap')->firstOrFail();

    // Status V2 reports orderStatus NEW (not fully paid) + captureAmount 80.00 → RequiresCapture.
    Http::fake([
        '*api/payment/capture*' => Http::response(['statusCode' => 200], 200),
        '*payments/status/v2*' => Http::response([
            'statusCode' => 200,
            'merchantRefNumber' => 'fawry-partcap',
            'orderStatus' => 'NEW',
            'orderAmount' => '250.00',
            'captureAmount' => '80.00',
        ], 200),
    ]);

    Payments::capture($row->uuid(), Money::of('80.00', 'EGP'));

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture)   // still capturable
        ->and($row->amountCaptured()->minorUnits())->toBe(8000);   // cumulative overlay
});

it('sends NO Authorization header on a maintenance call (the signature is the auth)', function (): void {
    Http::fake(['*payments/charge*' => Http::response(['statusCode' => 200, 'merchantRefNumber' => 'fawry-noauth'], 200)]);
    Payments::flow('pay_auth_fawry')->charge(Money::of('250.00', 'EGP'))->idempotencyKey('fawry-noauth')
        ->withGatewayOptions(['card_token' => 'tok_test_123'])->execute();
    $row = Payment::query()->where('idempotency_key', 'fawry-noauth')->firstOrFail();

    Http::fake([
        '*api/payment/capture*' => Http::response(['statusCode' => 200], 200),
        '*payments/status/v2*' => Http::response(['statusCode' => 200, 'merchantRefNumber' => 'fawry-noauth', 'orderStatus' => 'PAID', 'orderAmount' => '250.00'], 200),
    ]);
    Payments::capture($row->uuid(), Money::of('250.00', 'EGP'));

    Http::assertSent(fn ($request): bool => $request->header('authorization') === [] && $request->header('Authorization') === []);
});

// ── The routed void (both branches, §4.3) ─────────────────────────────────────

it('routes void of an UNPAID order to cancel-unpaid-order → Canceled', function (): void {
    Http::fake([
        '*payments/status/v2*' => Http::response([
            'statusCode' => 200,
            'merchantRefNumber' => 'fawry-void-unpaid',
            'referenceNumber' => FAWRY_FLOW_REFERENCE_NUMBER,
            'orderStatus' => 'NEW',
            'orderAmount' => '250.00',
        ], 200),
        '*orders/cancel-unpaid-order*' => Http::response(['statusCode' => 200], 200),
    ]);

    $response = $this->driver->void('fawry-void-unpaid');

    expect($response->status())->toBe(PaymentStatus::Canceled);
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'cancel-unpaid-order'));
});

it('routes void of a card hold to payment/cancel → Canceled', function (): void {
    Http::fake([
        '*payments/status/v2*' => Http::response([
            'statusCode' => 200,
            'merchantRefNumber' => 'fawry-void-hold',
            'referenceNumber' => FAWRY_FLOW_REFERENCE_NUMBER,
            'orderStatus' => 'AUTHORIZED',   // NOT NEW/PENDING → the card-hold cancel branch
            'orderAmount' => '250.00',
        ], 200),
        '*api/payment/cancel*' => Http::response(['statusCode' => 200], 200),
    ]);

    $response = $this->driver->void('fawry-void-hold');

    expect($response->status())->toBe(PaymentStatus::Canceled);
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api/payment/cancel'));
});

// ── refund (resolve the FAWRY referenceNumber + increment accumulation, §4.5) ──

it('refunds a Succeeded sale — partial → PartiallyRefunded, then remainder → Refunded (resolve + increment)', function (): void {
    $row = initiateFawryPending('fawry-refund-0001');
    fawryPostWebhook($this, fawryWebhookBody('fawry-refund-0001'))->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded);

    Http::fake([
        '*payments/status/v2*' => Http::response([
            'statusCode' => 200,
            'merchantRefNumber' => 'fawry-refund-0001',
            'referenceNumber' => FAWRY_FLOW_REFERENCE_NUMBER,
            'orderStatus' => 'PAID',
            'orderAmount' => '250.00',
        ], 200),
        '*payments/refund*' => Http::response(['statusCode' => 200], 200),
    ]);

    Payments::refund($row->uuid(), Money::of('80.00', 'EGP'), 'requested_by_customer');
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::PartiallyRefunded)
        ->and($row->amountRefunded()->minorUnits())->toBe(8000);

    Payments::refund($row->uuid(), Money::of('170.00', 'EGP'));
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Refunded)
        ->and($row->amountRefunded()->minorUnits())->toBe(25000);

    // The refund RESOLVED the FAWRY referenceNumber (not the merchantRefNum) and sent it.
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'payments/refund')
        && ($request->data()['referenceNumber'] ?? null) === FAWRY_FLOW_REFERENCE_NUMBER);
});

// ── The retrieve-confirmed browser return collapses onto the webhook slot (§3.6) ──

it('collapses the retrieve-confirmed browser return onto the webhook dedupe slot (no double-apply)', function (): void {
    $row = initiateFawryPending('fawry-collapse-0001');

    fawryPostWebhook($this, fawryWebhookBody('fawry-collapse-0001'))->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and(WebhookEvent::query()->count())->toBe(1);

    // The return GET carries merchantRefNumber → parseReturn RETRIEVE-confirms via Status V2
    // (PAID, same orderAmount) → the SAME eventId → a clean duplicate no-op (200), NOT a second apply.
    Http::fake(['*payments/status/v2*' => Http::response([
        'statusCode' => 200,
        'merchantRefNumber' => 'fawry-collapse-0001',
        'referenceNumber' => FAWRY_FLOW_REFERENCE_NUMBER,
        'orderStatus' => 'PAID',
        'orderAmount' => '250.00',
        'paymentMethod' => 'PayAtFawry',
    ], 200)]);

    $this->get('payments/webhook/fawry/return?merchantRefNumber=fawry-collapse-0001')->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and(WebhookEvent::query()->count())->toBe(1);   // still ONE slot — collapsed
});

// ── pre-build fast-fails ───────────────────────────────────────────────────────

it('fail-fasts (pre-HTTP) on a currency outside the EGP allow-list', function (): void {
    Http::fake();

    expect(fn () => $this->driver->createCheckoutSession(new FlowContext(
        amount: Money::of('10.000', 'KWD'),   // absent from [EGP]
        idempotencyKey: 'fawry-badccy-0001',
    )))->toThrow(GatewayConfigurationException::class, 'not enabled for currency');

    Http::assertNothingSent();
});

// ── boot: both flows light; disclaimed capabilities boot-reject ───────────────

it('boots BOTH the hosted_checkout AND authorize_capture flows on fawry', function (): void {
    $this->app->make(ConfigValidator::class)->validate();

    expect(true)->toBeTrue();
});

it('fails a disclaimed-capability flow on fawry LOUDLY at ConfigValidator boot', function (string $strategy): void {
    config()->set('payments.flows.pay_disclaimed', [
        'gateway' => 'fawry',
        'strategy' => $strategy,
        'params' => [],
    ]);

    $validator = $this->app->make(ConfigValidator::class);

    expect(fn () => $validator->validate())->toThrow(UnsupportedCapability::class);
})->with(['payment_intent', 'save_card']);
