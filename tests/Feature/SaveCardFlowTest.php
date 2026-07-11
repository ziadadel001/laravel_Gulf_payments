<?php

declare(strict_types=1);

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Enums\ActionType;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\CardSaved;
use Gulf\Payments\Events\PaymentSucceeded;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\SaveCardFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Gateways\Stripe\StripeStatusMapper;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentCustomer;
use Gulf\Payments\Models\PaymentMethod;
use Gulf\Payments\Tests\Support\CustomerManagementDriver;
use Gulf\Payments\Tests\Support\CustomerOwner;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The save_card flow (SetupIntent) end-to-end: a $0, flow='save_card', seti_-keyed
 * row that traverses ONLY pre-existing state-machine edges and fires the DISTINCT
 * CardSaved (never PaymentSucceeded) on reaching Succeeded. Driven network-free.
 */
beforeEach(function (): void {
    $this->driver = new CustomerManagementDriver;

    config()->set('payments.gateways.custmgmt', ['driver' => CustomerManagementDriver::class]);
    config()->set('payments.flows.save_card.gateway', 'custmgmt');
    config()->set('payments.flows.pay_now.gateway', 'custmgmt');

    $driver = $this->driver;
    Payments::extend('custmgmt', fn () => $driver);

    $this->app->make(GatewayManager::class)->registerFlow(SaveCardFlow::name(), SaveCardFlow::class);

    loadPaymentModule('vault'); // pulls the 'customers' dependency too.

    Schema::create('customer_owners', function ($table): void {
        $table->id();
    });

    Route::post('payments/webhook/{gateway}', WebhookController::class)
        ->middleware('api')
        ->name('payments.webhook');
});

it('persists a $0 flow=save_card seti_-keyed row and fires CardSaved (not PaymentSucceeded) on immediate success', function (): void {
    $cardSaved = null;
    $succeeded = false;
    $this->app->make('events')->listen(CardSaved::class, function ($e) use (&$cardSaved): void {
        $cardSaved = $e->payment;
    });
    $this->app->make('events')->listen(PaymentSucceeded::class, function () use (&$succeeded): void {
        $succeeded = true;
    });

    $pending = Payments::customers()->saveCard('cus_sc_1', ['idempotency_key' => 'sc-1']);

    $row = $pending->payment();

    expect($row->flow())->toBe('save_card')
        ->and($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->gatewayReference())->toStartWith('seti_cm_')
        ->and($row->amountCaptured()->minorUnits())->toBe(0)
        ->and($row->savedPaymentMethod())->toBe('pm_cm_saved')
        ->and($row->customerReference())->toBe('cus_sc_1');

    // The DISTINCT event: a card was saved, NOT a charge — onSucceeded/global
    // PaymentSucceeded money listeners must never fire for a $0 save_card.
    expect($cardSaved)->not->toBeNull()
        ->and($cardSaved->uuid())->toBe($row->uuid())
        ->and($succeeded)->toBeFalse();
});

it('drives a 3DS save_card RequiresAction -> Succeeded via the seti_ webhook mainline (pm_ harvested, CardSaved fired)', function (): void {
    $this->driver->program('createSetupIntent', fn ($ctx): GatewayResponse => new GatewayResponse(
        gatewayReference: 'seti_3ds_'.substr(md5($ctx->idempotencyKey), 0, 12),
        status: PaymentStatus::RequiresAction,
        action: new RedirectAction(url: '', clientSecret: 'seti_secret', type: ActionType::ClientConfirm),
        raw: ['cm' => true],
    ));

    $pending = Payments::customers()->saveCard('cus_3ds', ['idempotency_key' => 'sc-3ds']);
    $row = $pending->payment();
    $seti = $row->gatewayReference();

    expect($row->status())->toBe(PaymentStatus::RequiresAction)
        ->and($seti)->toStartWith('seti_3ds_');

    $cardSaved = null;
    $this->app->make('events')->listen(CardSaved::class, function ($e) use (&$cardSaved): void {
        $cardSaved = $e->payment;
    });

    // The setup_intent.succeeded webhook keys on the seti_ (findByReference matches).
    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_seti_3ds',
        type: 'setup_intent.succeeded',
        gatewayReference: $seti,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => [
            'object' => 'setup_intent',
            'id' => $seti,
            'status' => 'succeeded',
            'payment_method' => 'pm_3ds_saved',
            'customer' => 'cus_3ds',
        ]]],
    ));

    $this->postJson('payments/webhook/custmgmt', ['id' => 'evt_seti_3ds'])->assertStatus(200);

    $fresh = Payment::query()->where('gateway_reference', $seti)->first();

    expect($fresh->status())->toBe(PaymentStatus::Succeeded)
        ->and($fresh->savedPaymentMethod())->toBe('pm_3ds_saved')
        ->and($fresh->amountCaptured()->minorUnits())->toBe(0)
        ->and($cardSaved)->not->toBeNull()
        ->and($cardSaved->uuid())->toBe($fresh->uuid());
});

it('reaches RequiresAction after the ignored setup_intent.created (not stuck Processing) — Fable finding 2', function (): void {
    // The fix: setup_intent.created maps to null (ignored), so it never bumps the
    // save_card row Created -> Processing; the later requires_action is then the
    // LEGAL Created -> RequiresAction edge (processing -> requires_action is NOT
    // allowed, which is exactly the 3DS bug this closes).
    expect((new StripeStatusMapper)->fromEventType('setup_intent.created'))->toBeNull();

    // Row starts Created (SetupIntent created, awaiting client confirmation).
    $this->driver->program('createSetupIntent', fn ($ctx): GatewayResponse => new GatewayResponse(
        gatewayReference: 'seti_seq_'.substr(md5($ctx->idempotencyKey), 0, 12),
        status: PaymentStatus::Created,
        raw: ['cm' => true],
    ));

    $pending = Payments::customers()->saveCard('cus_seq', ['idempotency_key' => 'sc-seq']);
    $seti = $pending->payment()->gatewayReference();

    expect($pending->payment()->status())->toBe(PaymentStatus::Created)
        ->and($seti)->toStartWith('seti_seq_');

    // setup_intent.requires_action arrives: Created -> RequiresAction (legal).
    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_seti_seq_ra',
        type: 'setup_intent.requires_action',
        gatewayReference: $seti,
        status: PaymentStatus::RequiresAction,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => [
            'object' => 'setup_intent', 'id' => $seti, 'status' => 'requires_action',
        ]]],
    ));

    $this->postJson('payments/webhook/custmgmt', ['id' => 'evt_seti_seq_ra'])->assertStatus(200);

    $fresh = Payment::query()->where('gateway_reference', $seti)->first();

    expect($fresh->status())->toBe(PaymentStatus::RequiresAction);
});

it('drives a Processing save_card -> Succeeded via the seti_ webhook mainline', function (): void {
    $this->driver->program('createSetupIntent', fn ($ctx): GatewayResponse => new GatewayResponse(
        gatewayReference: 'seti_proc_'.substr(md5($ctx->idempotencyKey), 0, 12),
        status: PaymentStatus::Processing,
        raw: ['cm' => true],
    ));

    $pending = Payments::customers()->saveCard('cus_proc', ['idempotency_key' => 'sc-proc']);
    $seti = $pending->payment()->gatewayReference();

    expect($pending->payment()->status())->toBe(PaymentStatus::Processing);

    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_seti_proc',
        type: 'setup_intent.succeeded',
        gatewayReference: $seti,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => [
            'object' => 'setup_intent', 'id' => $seti, 'status' => 'succeeded', 'payment_method' => 'pm_proc_saved',
        ]]],
    ));

    $this->postJson('payments/webhook/custmgmt', ['id' => 'evt_seti_proc'])->assertStatus(200);

    $fresh = Payment::query()->where('gateway_reference', $seti)->first();
    expect($fresh->status())->toBe(PaymentStatus::Succeeded)
        ->and($fresh->savedPaymentMethod())->toBe('pm_proc_saved');
});

it('resolves an owner cus_ via createOrGet when saveCard is given a Model', function (): void {
    $owner = CustomerOwner::query()->create();

    $pending = Payments::customers()->saveCard($owner, ['idempotency_key' => 'sc-owner']);

    $customerRef = $pending->payment()->customerReference();

    expect($customerRef)->toStartWith('cus_cm_')
        ->and(PaymentCustomer::query()->where('owner_id', $owner->getKey())->count())->toBe(1)
        ->and(PaymentCustomer::query()->where('gateway_reference', $customerRef)->exists())->toBeTrue();
});

it('populates the vault card columns from an EXPANDED payment_method hash on the save path (closes vault-null)', function (): void {
    $this->driver->program('createSetupIntent', fn ($ctx): GatewayResponse => new GatewayResponse(
        gatewayReference: 'seti_exp_'.substr(md5($ctx->idempotencyKey), 0, 12),
        status: PaymentStatus::Succeeded,
        raw: ['cm' => true, 'payment_method' => [
            'id' => 'pm_expanded',
            'type' => 'card',
            'customer' => 'cus_exp',
            'card' => ['brand' => 'mastercard', 'last4' => '4444', 'exp_month' => 1, 'exp_year' => 2040, 'fingerprint' => 'fp_exp'],
        ]],
    ));

    Payments::customers()->saveCard('cus_exp', ['idempotency_key' => 'sc-exp']);

    $row = PaymentMethod::query()->where('gateway_reference', 'pm_expanded')->first();

    expect($row)->not->toBeNull()
        ->and($row->brand)->toBe('mastercard')
        ->and($row->last4)->toBe('4444')
        ->and($row->exp_month)->toBe(1)
        ->and($row->exp_year)->toBe(2040)
        ->and($row->fingerprint)->toBe('fp_exp');
});

// --- Fable change 1: isPaid()/totalPaid() exclude save_card rows -------------

/**
 * @param  array<string, mixed>  $attributes
 */
function seedPayment(CustomerOwner $owner, array $attributes = []): Payment
{
    return Payment::query()->create(array_merge([
        'uuid' => (string) Str::orderedUuid(),
        'flow' => 'pay_now',
        'gateway' => 'custmgmt',
        'strategy' => 'payment_intent',
        'status' => PaymentStatus::Succeeded,
        'currency' => 'USD',
        'amount_authorized' => 0,
        'amount_captured' => 0,
        'amount_refunded' => 0,
        'subject_type' => $owner->getMorphClass(),
        'subject_id' => $owner->getKey(),
    ], $attributes));
}

it('a Succeeded $0 save_card row does NOT read as paid and is excluded from totalPaid', function (): void {
    $owner = CustomerOwner::query()->create();

    // A succeeded save_card row (amount 0) — the LATEST row for the subject.
    seedPayment($owner, ['flow' => 'save_card', 'strategy' => 'save_card', 'amount_captured' => 0]);

    expect($owner->isPaid())->toBeFalse()
        ->and($owner->totalPaid()->minorUnits())->toBe(0);

    // A genuine captured pay_now charge now makes the subject paid; totalPaid
    // counts ONLY the charge, never the save_card row.
    seedPayment($owner, ['amount_captured' => 5000]);

    expect($owner->fresh()->isPaid())->toBeTrue()
        ->and($owner->totalPaid()->minorUnits())->toBe(5000);

    // Even when the save_card row is the LATEST (seeded after the charge), the
    // subject still reads as paid — the exclusion evaluates the latest NON-save_card.
    seedPayment($owner, ['flow' => 'save_card', 'strategy' => 'save_card', 'amount_captured' => 0]);

    expect($owner->fresh()->isPaid())->toBeTrue()
        ->and($owner->totalPaid()->minorUnits())->toBe(5000);
});

it('isPaymentPending ignores a non-terminal save_card row (no money in flight) — Fable finding 4', function (): void {
    $owner = CustomerOwner::query()->create();

    // The ONLY row is a non-terminal (Processing) save_card row — no money is in
    // flight, so the subject must NOT read as payment-pending.
    seedPayment($owner, ['flow' => 'save_card', 'strategy' => 'save_card', 'status' => PaymentStatus::Processing, 'amount_captured' => 0]);

    expect($owner->fresh()->isPaymentPending())->toBeFalse();

    // A genuine in-flight pay_now charge (Processing) DOES make it pending...
    seedPayment($owner, ['status' => PaymentStatus::Processing, 'amount_captured' => 0]);

    expect($owner->fresh()->isPaymentPending())->toBeTrue();

    // ...and a later non-terminal save_card row does not flip it back off — the
    // latest NON-save_card row is what governs pending.
    seedPayment($owner, ['flow' => 'save_card', 'strategy' => 'save_card', 'status' => PaymentStatus::RequiresAction, 'amount_captured' => 0]);

    expect($owner->fresh()->isPaymentPending())->toBeTrue();
});
