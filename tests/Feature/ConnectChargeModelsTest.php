<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\RefundDetail;
use Gulf\Payments\Data\RefundRequest;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\ChargeModel;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Enums\RefundStatus;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\AuthorizeCaptureFlow;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Support\ConfigValidator;
use Gulf\Payments\Testing\FakeGatewayDriver;
use Gulf\Payments\Tests\Support\ConnectManagementDriver;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;

/**
 * v2.0.0 Wave 4 — the three Connect charge models end-to-end through the manager:
 * DIRECT persists connected_account_id + the acct-dimensioned key; DESTINATION /
 * SEPARATE leave the row acct-null; the no-connect path is byte-identical; refund on
 * a direct charge replays the header via the enriched Payments::refunds() surface;
 * ConfigValidator gates connect-capable flows on deploy; and a direct-charge pi_
 * event on /connect matches its platform-stored row via findByReference (§5.4).
 */
beforeEach(function (): void {
    $this->fake = new FakeGatewayDriver;

    config()->set('payments.gateways.faker', ['driver' => FakeGatewayDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'faker');
    config()->set('payments.flows.book_pay_later.gateway', 'faker');

    $fake = $this->fake;
    Payments::extend('faker', fn () => $fake);

    app(GatewayManager::class)
        ->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class)
        ->registerFlow(AuthorizeCaptureFlow::name(), AuthorizeCaptureFlow::class);
});

// --- DIRECT charge -----------------------------------------------------------

it('a DIRECT charge persists connected_account_id, acct-dimensions the key, and sends application_fee + the header', function (): void {
    loadPaymentModule('connected_accounts');

    $pending = Payments::flow('pay_now')
        ->charge(Money::of('100.00', 'USD'))
        ->directTo('acct_seller', Money::of('10.00', 'USD'))
        ->idempotencyKey('ord-1')
        ->execute();

    $payment = Payment::query()->where('uuid', $pending->payment()->uuid())->firstOrFail();

    // Persisted acct for follow-up header replay + the acct-dimensioned key.
    expect($payment->connected_account_id)->toBe('acct_seller')
        ->and($payment->connectedAccountId())->toBe('acct_seller')
        ->and($payment->idempotency_key)->toBe('ord-1|a11:acct_seller');

    // The driver saw the DIRECT connect context + fee + the header account.
    expect($this->fake->lastConnect)->not->toBeNull()
        ->and($this->fake->lastConnect->model)->toBe(ChargeModel::Direct)
        ->and($this->fake->lastConnect->accountId)->toBe('acct_seller')
        ->and($this->fake->lastConnect->applicationFee?->minorUnits())->toBe(1000);
});

it('a DIRECT-charge write is a hasColumn-guarded no-op when the connected_accounts column is absent', function (): void {
    // Module NOT loaded → no connected_account_id column → the persist is skipped
    // (no fatal); the accessor degrades to null. The key is still acct-dimensioned
    // (idempotency is independent of the optional column).
    $pending = Payments::flow('pay_now')
        ->charge(Money::of('100.00', 'USD'))
        ->directTo('acct_seller', Money::of('10.00', 'USD'))
        ->idempotencyKey('ord-x')
        ->execute();

    $payment = Payment::query()->where('uuid', $pending->payment()->uuid())->firstOrFail();

    expect($payment->connectedAccountId())->toBeNull()
        ->and($payment->idempotency_key)->toBe('ord-x|a11:acct_seller');
});

// --- DESTINATION charge ------------------------------------------------------

it('a DESTINATION charge does NOT persist connected_account_id and keeps a platform (non-acct) key', function (): void {
    loadPaymentModule('connected_accounts');

    $pending = Payments::flow('pay_now')
        ->charge(Money::of('100.00', 'USD'))
        ->onBehalfOf('acct_seller', Money::of('90.00', 'USD'), Money::of('10.00', 'USD'))
        ->idempotencyKey('ord-2')
        ->execute();

    $payment = Payment::query()->where('uuid', $pending->payment()->uuid())->firstOrFail();

    // The pi_ lives on the PLATFORM → no header replay, no acct dimension.
    expect($payment->connected_account_id)->toBeNull()
        ->and($payment->idempotency_key)->toBe('ord-2')
        ->and($this->fake->lastConnect->model)->toBe(ChargeModel::Destination)
        ->and($this->fake->lastConnect->transferAmount?->minorUnits())->toBe(9000);
});

// --- SEPARATE (transfer_group tag) -------------------------------------------

it('->transferGroup() tags the charge and leaves connected_account_id null (platform charge)', function (): void {
    loadPaymentModule('connected_accounts');

    $pending = Payments::flow('pay_now')
        ->charge(Money::of('100.00', 'USD'))
        ->transferGroup('grp_9')
        ->idempotencyKey('ord-3')
        ->execute();

    $payment = Payment::query()->where('uuid', $pending->payment()->uuid())->firstOrFail();

    expect($payment->connected_account_id)->toBeNull()
        ->and($payment->idempotency_key)->toBe('ord-3')
        ->and($this->fake->lastConnect->model)->toBe(ChargeModel::SeparateTransfer)
        ->and($this->fake->lastConnect->transferGroup)->toBe('grp_9');
});

// --- No-connect byte-identity -----------------------------------------------

it('the NO-CONNECT path is byte-identical (no connected_account_id, no acct key, driver saw no connect)', function (): void {
    loadPaymentModule('connected_accounts'); // column present but must stay null on a plain charge

    $pending = Payments::flow('pay_now')
        ->charge(Money::of('50.00', 'USD'))
        ->idempotencyKey('plain-1')
        ->execute();

    $payment = Payment::query()->where('uuid', $pending->payment()->uuid())->firstOrFail();

    expect($payment->connected_account_id)->toBeNull()
        ->and($payment->idempotency_key)->toBe('plain-1')
        ->and($this->fake->lastConnect)->toBeNull()
        ->and($pending->status())->toBe(PaymentStatus::Succeeded);
});

// --- Direct-charge refund replays the header (enriched path) ------------------

it('a refund on a DIRECT charge replays the Stripe-Account header from the persisted column', function (): void {
    loadPaymentModule('connected_accounts');
    loadPaymentModule('refunds');

    $pending = Payments::flow('pay_now')
        ->charge(Money::of('100.00', 'USD'))
        ->directTo('acct_seller', Money::of('10.00', 'USD'))
        ->idempotencyKey('ord-r')
        ->execute();

    $uuid = $pending->payment()->uuid();

    $captured = null;
    $this->fake->programRefund(function (RefundRequest $request) use (&$captured): RefundDetail {
        $captured = $request;

        return new RefundDetail(
            refundReference: 're_direct_1',
            gatewayReference: $request->paymentIntentReference ?? 'pi_x',
            chargeReference: null,
            amount: $request->amount ?? Money::of('100.00', 'USD'),
            status: RefundStatus::Succeeded,
            reason: null,
            failureReason: null,
            applicationFeeRefund: null,
            transferReversal: null,
            connectedAccountId: $request->accountId,
        );
    });

    Payments::refunds()->of($uuid)->execute();

    // The enriched path read payments.connected_account_id and threaded it as the
    // RefundRequest.accountId (→ Stripe-Account header on the platform api key).
    expect($captured)->not->toBeNull()
        ->and($captured->accountId)->toBe('acct_seller');
});

// --- ConfigValidator deploy-time gate ----------------------------------------

it('ConfigValidator FAILS a connect-capable flow on a driver lacking DirectCharge (deploy-time)', function (): void {
    $driver = (new ConnectManagementDriver)->markUnsupported(Capability::DirectCharge);

    config()->set('payments.gateways.mkt', []);
    config()->set('payments.flows', [
        'mkt' => ['gateway' => 'mkt', 'strategy' => 'payment_intent', 'connect' => ['model' => 'direct']],
    ]);

    $gm = app(GatewayManager::class);
    $gm->extend('mkt', fn () => $driver);
    $gm->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class);

    expect(fn () => app(ConfigValidator::class)->validate())->toThrow(UnsupportedCapability::class);
});

it('ConfigValidator PASSES a connect-capable flow when the driver supports the model', function (): void {
    $driver = new ConnectManagementDriver; // supports() true for all

    config()->set('payments.gateways.mkt', []);
    config()->set('payments.flows', [
        'mkt' => ['gateway' => 'mkt', 'strategy' => 'payment_intent', 'connect' => ['model' => 'direct']],
    ]);

    $gm = app(GatewayManager::class);
    $gm->extend('mkt', fn () => $driver);
    $gm->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class);

    app(ConfigValidator::class)->validate();

    expect(true)->toBeTrue();
});

it('ConfigValidator requires BOTH charge capabilities when the connect block omits the model', function (): void {
    // Supports Direct but NOT Destination; an unspecified model needs both.
    $driver = (new ConnectManagementDriver)->markUnsupported(Capability::DestinationCharge);

    config()->set('payments.gateways.mkt', []);
    config()->set('payments.flows', [
        'mkt' => ['gateway' => 'mkt', 'strategy' => 'payment_intent', 'connect' => []],
    ]);

    $gm = app(GatewayManager::class);
    $gm->extend('mkt', fn () => $driver);
    $gm->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class);

    expect(fn () => app(ConfigValidator::class)->validate())->toThrow(UnsupportedCapability::class);
});

// --- Direct-charge webhook scoping (§5.4 preserved) --------------------------

it('a direct-charge pi_ event on /connect matches its platform-stored row via findByReference and advances it', function (): void {
    loadPaymentModule('connected_accounts');

    $driver = new ConnectManagementDriver;
    config()->set('payments.gateways.connectery', ['driver' => ConnectManagementDriver::class]);
    config()->set('payments.flows.book_pay_later.gateway', 'connectery');
    Payments::extend('connectery', fn () => $driver);
    app(GatewayManager::class)->registerFlow(AuthorizeCaptureFlow::name(), AuthorizeCaptureFlow::class);

    Route::post('payments/webhook/{gateway}/connect', [WebhookController::class, 'connect'])
        ->middleware('api')
        ->name('payments.webhook.connect');

    // A DIRECT-charge HOLD → the pi_ lives on the connected account; the row is
    // persisted on the PLATFORM ledger with connected_account_id.
    $pending = Payments::flow('book_pay_later')
        ->hold(Money::of('100.00', 'USD'))
        ->directTo('acct_seller', Money::of('10.00', 'USD'))
        ->idempotencyKey('hold-w')
        ->execute();

    $payment = Payment::query()->where('uuid', $pending->payment()->uuid())->firstOrFail();
    $pi = $payment->gateway_reference;

    expect($payment->status)->toBe(PaymentStatus::RequiresCapture)
        ->and($payment->connected_account_id)->toBe('acct_seller')
        ->and($pi)->toStartWith('pi_');

    // The captured payment_intent.succeeded is delivered on the /connect stream with
    // a top-level account; it keys on the globally-unique pi_ (no acct disambiguation).
    $driver->nextConnect(new NormalizedEvent(
        eventId: 'evt_direct_pi',
        type: 'payment_intent.succeeded',
        gatewayReference: $pi,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        amountCaptured: Money::of('100.00', 'USD'),
        raw: ['data' => ['object' => ['id' => $pi, 'object' => 'payment_intent']]],
        connectedAccountId: 'acct_seller',
    ));

    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_direct_pi'])->assertStatus(200);

    $payment->refresh();

    // findByReference(pi_) matched the platform-stored row and advanced it; the row
    // still carries connected_account_id for any follow-up header replay. The event
    // claimed an acct-prefixed dedupe slot (Wave-3 behavior).
    expect($payment->status)->toBe(PaymentStatus::Succeeded)
        ->and($payment->connected_account_id)->toBe('acct_seller')
        ->and(WebhookEvent::query()->where('event_id', 'acct_seller:evt_direct_pi')->exists())->toBeTrue();
});

// --- RULING B: runtime capability guard at CHARGE EXECUTION ------------------

it('RULING B: ->directTo() on a driver lacking DirectCharge throws UnsupportedCapability at EXECUTION (before any row is persisted)', function (): void {
    $driver = (new ConnectManagementDriver)->markUnsupported(Capability::DirectCharge);
    config()->set('payments.gateways.mkt', ['driver' => ConnectManagementDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'mkt');
    Payments::extend('mkt', fn () => $driver);

    expect(fn () => Payments::flow('pay_now')
        ->charge(Money::of('100.00', 'USD'))
        ->directTo('acct_seller', Money::of('10.00', 'USD'))
        ->idempotencyKey('rb-1')
        ->execute())->toThrow(UnsupportedCapability::class);

    // The guard fires at the chokepoint BEFORE the 'created' ledger row is written.
    expect(Payment::query()->count())->toBe(0);
});

it('RULING B: ->onBehalfOf() on a driver lacking DestinationCharge throws UnsupportedCapability at EXECUTION', function (): void {
    $driver = (new ConnectManagementDriver)->markUnsupported(Capability::DestinationCharge);
    config()->set('payments.gateways.mkt', ['driver' => ConnectManagementDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'mkt');
    Payments::extend('mkt', fn () => $driver);

    expect(fn () => Payments::flow('pay_now')
        ->charge(Money::of('100.00', 'USD'))
        ->onBehalfOf('acct_seller', Money::of('90.00', 'USD'), Money::of('10.00', 'USD'))
        ->idempotencyKey('rb-2')
        ->execute())->toThrow(UnsupportedCapability::class);
});

it('RULING B: a supporting driver PROCEEDS (directTo on a driver that supports DirectCharge)', function (): void {
    // The Fake (beforeEach) supports every capability → the direct charge proceeds.
    $pending = Payments::flow('pay_now')
        ->charge(Money::of('100.00', 'USD'))
        ->directTo('acct_seller', Money::of('10.00', 'USD'))
        ->idempotencyKey('rb-ok')
        ->execute();

    expect($pending->status())->toBe(PaymentStatus::Succeeded);
});

it('RULING B: ->transferGroup() (SeparateTransfer) needs NO new capability — proceeds even when the driver lacks both charge caps', function (): void {
    $driver = (new ConnectManagementDriver)
        ->markUnsupported(Capability::DirectCharge)
        ->markUnsupported(Capability::DestinationCharge);
    config()->set('payments.gateways.mkt', ['driver' => ConnectManagementDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'mkt');
    Payments::extend('mkt', fn () => $driver);

    // SeparateTransfer is tag-only in Wave 4 (Wave 5's Transfers capability gates
    // the transfer op itself), so it is intentionally NOT guarded here.
    $pending = Payments::flow('pay_now')
        ->charge(Money::of('100.00', 'USD'))
        ->transferGroup('grp_9')
        ->idempotencyKey('rb-sep')
        ->execute();

    expect($pending->status())->toBe(PaymentStatus::Succeeded);
});

it('FU-1: a noise account.* on /connect (driver returns null) is 200-ignored and consumes no dedupe slot', function (): void {
    loadPaymentModule('connected_accounts');

    // The driver treats the noise subtype as irrelevant → parseConnectWebhook returns
    // null (mirrors the real StripeWebhookParser::parseConnect noise-ignore).
    $driver = new ConnectManagementDriver; // nextConnect() never armed → returns null
    config()->set('payments.gateways.connectery', ['driver' => ConnectManagementDriver::class]);
    Payments::extend('connectery', fn () => $driver);

    Route::post('payments/webhook/{gateway}/connect', [WebhookController::class, 'connect'])
        ->middleware('api')
        ->name('payments.webhook.connect');

    $this->postJson('payments/webhook/connectery/connect', [
        'id' => 'evt_noise',
        'type' => 'account.external_account.created',
    ])->assertStatus(200);

    // 200-ignored BEFORE any dedupe insert → no slot consumed, never entered the main txn.
    expect(WebhookEvent::query()->count())->toBe(0)
        ->and(Payment::query()->count())->toBe(0);
});
