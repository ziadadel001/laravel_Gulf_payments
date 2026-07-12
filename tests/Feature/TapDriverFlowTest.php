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
use Gulf\Payments\Gateways\Tap\TapConfig;
use Gulf\Payments\Gateways\Tap\TapErrorMapper;
use Gulf\Payments\Gateways\Tap\TapGateway;
use Gulf\Payments\Gateways\Tap\TapHashstring;
use Gulf\Payments\Gateways\Tap\TapStatusMapper;
use Gulf\Payments\Gateways\Tap\TapWebhookParser;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Support\ConfigValidator;
use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/**
 * v2.7.0 (Tap) — the END-TO-END driver proof through the REAL package plumbing
 * (facade → HostedCheckoutFlow / AuthorizeCaptureFlow → TapGateway →
 * WebhookController), entirely network-free via Http::fake() and genuinely-signed
 * `hashstring` (HMAC-SHA256) callbacks (TapHashstring::sign).
 *
 * It exercises the SINGLE-AXIS-PER-FLOW reference model (design §3.1): the charge
 * flow keys the row on chg_ and the authorize flow on auth_, NEVER re-keyed. The
 * card lifecycle (CAPTURED webhook → Succeeded; AUTHORIZED webhook → RequiresCapture
 * → Payments::capture cumulative → Succeeded / partial same-state; two sequential
 * partial captures → cumulative; void → Canceled; refund increment accumulation),
 * the retrieve-based browser return collapsing onto the webhook dedupe slot, and the
 * loud fail-closed / disclaimed-capability boundaries are all proven.
 */
const TAP_SECRET_KEY = 'sk_test_tap_feature_000001';
const TAP_CHARGE_ID = 'chg_TAPfeature0000000000001';
const TAP_AUTH_ID = 'auth_TAPfeature0000000000001';
const TAP_CREATED = '1662544525491';

beforeEach(function (): void {
    $config = TapConfig::fromArray([
        'secret_key' => TAP_SECRET_KEY,
        'base_url' => 'https://api.tap.company',
    ]);
    $status = new TapStatusMapper;

    $this->driver = new TapGateway(
        $config,
        $status,
        new TapErrorMapper,
        new TapWebhookParser($config, $status),
    );

    config()->set('payments.gateways.tap', ['driver' => TapGateway::class]);
    config()->set('payments.flows.pay_link_tap', [
        'gateway' => 'tap',
        'strategy' => 'hosted_checkout',
        'params' => ['mode' => 'payment'],
    ]);
    config()->set('payments.flows.pay_auth_tap', [
        'gateway' => 'tap',
        'strategy' => 'authorize_capture',
        'params' => ['capture' => 'manual'],
    ]);

    $driver = $this->driver;
    Payments::extend('tap', fn () => $driver);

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

/** The faked POST /v2/charges body for a hosted-checkout INITIATED charge. */
function tapChargeInitiated(): array
{
    return [
        'id' => TAP_CHARGE_ID,
        'status' => 'INITIATED',
        'amount' => '12.500',
        'currency' => 'KWD',
        'transaction' => ['url' => 'https://checkout.tap.company/'.TAP_CHARGE_ID],
    ];
}

/** The faked POST /v2/authorize body for an INITIATED authorize hold. */
function tapAuthInitiated(): array
{
    return [
        'id' => TAP_AUTH_ID,
        'status' => 'INITIATED',
        'amount' => '12.500',
        'currency' => 'KWD',
        'transaction' => ['url' => 'https://checkout.tap.company/'.TAP_AUTH_ID],
    ];
}

/**
 * A charge webhook object (the payload IS the object — no `obj` wrapper).
 *
 * @param  array<string, mixed>  $overrides
 */
function tapChargeObject(array $overrides = []): array
{
    return array_merge([
        'id' => TAP_CHARGE_ID,
        'status' => 'CAPTURED',
        'amount' => '12.500',
        'currency' => 'KWD',
        'reference' => ['gateway' => '', 'payment' => ''],
        'transaction' => ['created' => TAP_CREATED],
    ], $overrides);
}

/**
 * An authorize webhook object.
 *
 * @param  array<string, mixed>  $overrides
 */
function tapAuthObject(array $overrides = []): array
{
    return array_merge([
        'id' => TAP_AUTH_ID,
        'status' => 'AUTHORIZED',
        'amount' => '12.500',
        'currency' => 'KWD',
        'reference' => ['gateway' => '', 'payment' => ''],
        'transaction' => ['created' => TAP_CREATED],
    ], $overrides);
}

/**
 * The authorize retrieve (the capture follow-up source of truth).
 *
 * @param  list<array<string, mixed>>  $transactions
 */
function tapAuthRetrieve(string $status, array $transactions): array
{
    return [
        'id' => TAP_AUTH_ID,
        'status' => $status,
        'amount' => '12.500',
        'currency' => 'KWD',
        'transactions' => $transactions,
    ];
}

/** The genuinely-signed `hashstring` header for an object. */
function tapHeaders(array $object, string $secret = TAP_SECRET_KEY): array
{
    return ['hashstring' => (new TapHashstring($secret))->sign($object)];
}

function initiateTapCharge(string $idem): Payment
{
    Http::fake(['*/v2/charges' => Http::response(tapChargeInitiated(), 200)]);

    Payments::flow('pay_link_tap')
        ->charge(Money::of('12.500', 'KWD'))
        ->idempotencyKey($idem)
        ->execute();

    return Payment::query()->where('idempotency_key', $idem)->firstOrFail();
}

function initiateTapAuthorize(string $idem): Payment
{
    Http::fake(['*/v2/authorize' => Http::response(tapAuthInitiated(), 200)]);

    Payments::flow('pay_auth_tap')
        ->charge(Money::of('12.500', 'KWD'))
        ->idempotencyKey($idem)
        ->execute();

    return Payment::query()->where('idempotency_key', $idem)->firstOrFail();
}

it('initiates a hosted charge redirect to transaction.url and keys the row on chg_', function (): void {
    Http::fake(['*/v2/charges' => Http::response(tapChargeInitiated(), 200)]);

    $pending = Payments::flow('pay_link_tap')
        ->charge(Money::of('12.500', 'KWD'))
        ->idempotencyKey('tap-init')
        ->execute();

    expect($pending->requiresAction())->toBeTrue()
        ->and($pending->redirectUrl())->toContain('checkout.tap.company/'.TAP_CHARGE_ID)
        ->and($pending->status())->toBe(PaymentStatus::Created);

    $row = Payment::query()->where('idempotency_key', 'tap-init')->firstOrFail();
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and($row->gatewayReference())->toBe(TAP_CHARGE_ID);

    // The charge body carried the MAJOR-unit decimal amount, currency, src_all, the
    // idempotency reference, and the package webhook post.url.
    Http::assertSent(function ($request): bool {
        $body = $request->data();

        return str_ends_with($request->url(), '/v2/charges')
            && ($body['amount'] ?? null) === '12.500'
            && ($body['currency'] ?? null) === 'KWD'
            && (($body['source']['id'] ?? null) === 'src_all')
            && (($body['reference']['idempotent'] ?? null) === 'tap-init')
            && str_contains((string) ($body['post']['url'] ?? ''), 'payments/webhook/tap');
    });
});

it('protects driver-owned charge keys from hostile gatewayOptions, passing through overridable ones', function (): void {
    // design §7: gatewayOptions is a Tier-3 enrichment surface, but amount/currency
    // (money), reference.idempotent (the 24h window), redirect.url + post.url (the
    // confirmation channels) are re-asserted AFTER the merge. source/threeDSecure/
    // customer ARE overridable.
    Http::fake(['*/v2/charges' => Http::response(tapChargeInitiated(), 200)]);

    Payments::flow('pay_link_tap')
        ->charge(Money::of('12.500', 'KWD'))
        ->idempotencyKey('tap-hostile')
        ->returnUrl('https://merchant.example/thanks')
        ->withGatewayOptions([
            // Hostile attempts at the PROTECTED driver-owned keys:
            'amount' => '0.001',
            'currency' => 'USD',
            'reference' => ['idempotent' => 'attacker-ref'],
            'redirect' => ['url' => 'https://evil.example/steal'],
            'post' => ['url' => 'https://evil.example/post'],
            // Legitimate Tier-3 overrides:
            'source' => ['id' => 'src_card'],
            'threeDSecure' => false,
            'customer' => ['first_name' => 'Override', 'last_name' => 'Buyer'],
        ])
        ->execute();

    Http::assertSent(function ($request): bool {
        if (! str_ends_with($request->url(), '/v2/charges')) {
            return false;
        }
        $body = $request->data();

        return
            // PROTECTED — the driver-owned values win over every hostile override.
            ($body['amount'] ?? null) === '12.500'
            && ($body['currency'] ?? null) === 'KWD'
            && (($body['reference']['idempotent'] ?? null) === 'tap-hostile')
            && (($body['redirect']['url'] ?? null) === 'https://merchant.example/thanks')
            && str_contains((string) ($body['post']['url'] ?? ''), 'payments/webhook/tap')
            && ! str_contains((string) json_encode($body), 'evil.example')
            // OVERRIDABLE — landed as intended.
            && (($body['source']['id'] ?? null) === 'src_card')
            && (($body['threeDSecure'] ?? null) === false)
            && (($body['customer']['first_name'] ?? null) === 'Override');
    });
});

it('advances to Succeeded on a signed CAPTURED charge webhook (single-axis, no re-key)', function (): void {
    $row = initiateTapCharge('tap-captured');
    expect($row->gatewayReference())->toBe(TAP_CHARGE_ID);

    $object = tapChargeObject();
    $this->postJson('payments/webhook/tap', $object, tapHeaders($object))->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->gatewayReference())->toBe(TAP_CHARGE_ID)   // never re-keyed
        ->and($row->amountCaptured()->minorUnits())->toBe(12500)
        ->and(WebhookEvent::query()->count())->toBe(1);
});

it('400s a bad-hashstring webhook and leaves the row untouched', function (): void {
    $row = initiateTapCharge('tap-badsig');

    $object = tapChargeObject();
    $this->postJson('payments/webhook/tap', $object, ['hashstring' => 'forged-digest'])->assertStatus(400);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and(WebhookEvent::query()->count())->toBe(0);
});

it('400s an absent-hashstring webhook (missing_signature)', function (): void {
    initiateTapCharge('tap-nosig');

    $object = tapChargeObject();
    $this->postJson('payments/webhook/tap', $object, [])->assertStatus(400);

    expect(WebhookEvent::query()->count())->toBe(0);
});

it('fails a webhook CLOSED when the configured secret is empty', function (): void {
    // Swap in a driver whose config has NO secret — the parser fail-closes with
    // missing_webhook_secret BEFORE touching the body (a forged callback with any
    // hashstring is rejected → ingress 400).
    $emptyConfig = TapConfig::fromArray(['secret_key' => '', 'base_url' => 'https://api.tap.company']);
    $status = new TapStatusMapper;
    $emptyDriver = new TapGateway(
        $emptyConfig,
        $status,
        new TapErrorMapper,
        new TapWebhookParser($emptyConfig, $status),
    );
    Payments::extend('tap', fn () => $emptyDriver);

    $object = tapChargeObject();
    $this->postJson('payments/webhook/tap', $object, tapHeaders($object))->assertStatus(400);

    expect(WebhookEvent::query()->count())->toBe(0);
});

it('authorizes → RequiresCapture, then captures the full amount to Succeeded (cumulative)', function (): void {
    $row = initiateTapAuthorize('tap-auth-full');
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and($row->gatewayReference())->toBe(TAP_AUTH_ID);

    // The AUTHORIZED webhook lands RequiresCapture.
    $auth = tapAuthObject();
    $this->postJson('payments/webhook/tap', $auth, tapHeaders($auth))->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture);

    // capture = POST /v2/charges (source.id=auth_) THEN the REQUIRED authorize retrieve.
    Http::fake([
        '*/v2/charges' => Http::response(['id' => 'chg_cap1', 'status' => 'CAPTURED', 'amount' => '12.500', 'currency' => 'KWD'], 200),
        '*/v2/authorize/'.TAP_AUTH_ID => Http::response(
            tapAuthRetrieve('CAPTURED', [['id' => 'chg_cap1', 'amount' => '12.500', 'status' => 'CAPTURED']]),
            200,
        ),
    ]);

    Payments::capture($row->uuid(), Money::of('12.500', 'KWD'));

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->amountCaptured()->minorUnits())->toBe(12500)
        ->and($row->gatewayReference())->toBe(TAP_AUTH_ID);   // still auth_ — never re-keyed
});

it('keeps a partial capture at RequiresCapture (same-state) with the cumulative captured overlay', function (): void {
    $row = initiateTapAuthorize('tap-auth-partial');
    $auth = tapAuthObject();
    $this->postJson('payments/webhook/tap', $auth, tapHeaders($auth))->assertStatus(200);

    Http::fake([
        '*/v2/charges' => Http::response(['id' => 'chg_cap1', 'status' => 'CAPTURED', 'amount' => '5.000', 'currency' => 'KWD'], 200),
        '*/v2/authorize/'.TAP_AUTH_ID => Http::response(
            tapAuthRetrieve('AUTHORIZED', [['id' => 'chg_cap1', 'amount' => '5.000']]),
            200,
        ),
    ]);

    Payments::capture($row->uuid(), Money::of('5.000', 'KWD'));

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture)   // still capturable
        ->and($row->amountCaptured()->minorUnits())->toBe(5000);   // cumulative overlay
});

it('accumulates two sequential partial captures to the cumulative total (the MyFatoorah-analogue)', function (): void {
    // capture() returns the CUMULATIVE Σcaptured from the authorize retrieve, and
    // applyLedger OVERLAYS/SETs amountCaptured — so 5+4 must land 9.000, NOT 4.000
    // (an increment-into-overlay regression) and NOT stay stuck at 5.000. A
    // Http::sequence serves the GROWING authorize snapshot to each capture's follow-up
    // GET (a single flat retrieve stub would serve the stale first snapshot to both);
    // the retrieve stub is NON-overlapping with the POST /v2/charges stub.
    $row = initiateTapAuthorize('tap-auth-accumulate');
    $auth = tapAuthObject();
    $this->postJson('payments/webhook/tap', $auth, tapHeaders($auth))->assertStatus(200);

    Http::fake([
        '*/v2/charges' => Http::sequence()
            ->push(['id' => 'chg_cap1', 'status' => 'CAPTURED', 'amount' => '5.000', 'currency' => 'KWD'], 200)
            ->push(['id' => 'chg_cap2', 'status' => 'CAPTURED', 'amount' => '4.000', 'currency' => 'KWD'], 200),
        '*/v2/authorize/'.TAP_AUTH_ID => Http::sequence()
            ->push(tapAuthRetrieve('AUTHORIZED', [['id' => 'chg_cap1', 'amount' => '5.000']]), 200)
            ->push(tapAuthRetrieve('AUTHORIZED', [
                ['id' => 'chg_cap1', 'amount' => '5.000'],
                ['id' => 'chg_cap2', 'amount' => '4.000'],
            ]), 200),
    ]);

    Payments::capture($row->uuid(), Money::of('5.000', 'KWD'));
    $row->refresh();
    expect($row->amountCaptured()->minorUnits())->toBe(5000)
        ->and($row->status())->toBe(PaymentStatus::RequiresCapture);

    Payments::capture($row->uuid(), Money::of('4.000', 'KWD'));
    $row->refresh();
    expect($row->amountCaptured()->minorUnits())->toBe(9000)          // CUMULATIVE, not 4000, not stuck at 5000
        ->and($row->status())->toBe(PaymentStatus::RequiresCapture);  // 9 of 12.5 → still capturable
});

it('voids a fresh authorization to Canceled', function (): void {
    $row = initiateTapAuthorize('tap-void');
    $auth = tapAuthObject();
    $this->postJson('payments/webhook/tap', $auth, tapHeaders($auth))->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture);

    // POST /v2/authorize/{id}/void → Canceled (no follow-up retrieve).
    Http::fake(['*/v2/authorize/*/void' => Http::response(['id' => TAP_AUTH_ID, 'status' => 'VOID'], 200)]);

    Payments::void($row->uuid());

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Canceled);
});

it('refunds a Succeeded charge — partial → PartiallyRefunded, then remainder → Refunded (increment accumulation)', function (): void {
    $row = initiateTapCharge('tap-refund');
    $object = tapChargeObject();
    $this->postJson('payments/webhook/tap', $object, tapHeaders($object))->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded);

    // Two sequential partial refunds. A Http::sequence serves the GENUINE per-call
    // refund response to each POST /v2/refunds (a flat wildcard would be
    // first-match-wins for both). The driver returns the INCREMENT; the manager
    // accumulates.
    Http::fake(['*/v2/refunds' => Http::sequence()
        ->push(['id' => 're_1', 'status' => 'REFUNDED', 'amount' => '5.000'], 200)
        ->push(['id' => 're_2', 'status' => 'REFUNDED', 'amount' => '7.500'], 200)]);

    Payments::refund($row->uuid(), Money::of('5.000', 'KWD'), 'requested_by_customer');
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::PartiallyRefunded)
        ->and($row->amountRefunded()->minorUnits())->toBe(5000);

    Payments::refund($row->uuid(), Money::of('7.500', 'KWD'));
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Refunded)
        ->and($row->amountRefunded()->minorUnits())->toBe(12500);
});

it('collapses the retrieve-confirmed browser return onto the webhook dedupe slot (no double-apply)', function (): void {
    $row = initiateTapCharge('tap-collapse');

    // Webhook first: claims the slot, advances to Succeeded.
    $object = tapChargeObject();
    $this->postJson('payments/webhook/tap', $object, tapHeaders($object))->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and(WebhookEvent::query()->count())->toBe(1);

    // The UNSIGNED browser return carries ?tap_id=chg_ and performs a SERVER-SIDE
    // retrieve, synthesizing the IDENTICAL eventId → a clean duplicate no-op (200),
    // NOT a second application. The retrieve stub (GET /v2/charges/{id}) is
    // non-overlapping with the initiation POST /v2/charges stub.
    Http::fake(['*/v2/charges/'.TAP_CHARGE_ID => Http::response(tapChargeObject(), 200)]);

    $this->get('payments/webhook/tap/return?tap_id='.TAP_CHARGE_ID)->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and(WebhookEvent::query()->count())->toBe(1);   // still ONE slot — collapsed
});

it('200-ignores a browser return with no tap_id (webhook stays authoritative)', function (): void {
    initiateTapCharge('tap-return-miss');

    // No tap_id → unconfirmable → the ingress 200-ignores; no retrieve is attempted.
    $this->get('payments/webhook/tap/return')->assertStatus(200);

    expect(WebhookEvent::query()->count())->toBe(0);
});

it('fails a disclaimed-capability flow on tap LOUDLY at ConfigValidator boot', function (string $strategy): void {
    // payment_intent requires Capability::CreateIntent and save_card requires
    // Capability::SetupIntent/OffSession — all honestly disclaimed by Tap (authorize_capture
    // would PASS since Tap supports Authorize, so it is deliberately NOT used here).
    config()->set('payments.flows.pay_disclaimed', [
        'gateway' => 'tap',
        'strategy' => $strategy,
        'params' => [],
    ]);

    $validator = $this->app->make(ConfigValidator::class);

    expect(fn () => $validator->validate())->toThrow(UnsupportedCapability::class);
})->with(['payment_intent', 'save_card']);
