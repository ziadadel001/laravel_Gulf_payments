<?php

declare(strict_types=1);

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\RecurringFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Jobs\SettleDueSubscriptions;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentSubscription;
use Gulf\Payments\PaymentManager;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Gulf\Payments\Tests\Support\ProgrammableDriver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * SettleDueSubscriptions sweep (Wave 3): charges due subscriptions off-session and
 * is a hard no-op when the subscriptions module is not installed.
 */
beforeEach(function (): void {
    $this->driver = new ProgrammableDriver;

    config()->set('payments.gateways.prog', ['driver' => ProgrammableDriver::class]);
    config()->set('payments.flows.subscription', [
        'gateway' => 'prog',
        'strategy' => 'recurring',
        'params' => ['off_session' => true],
    ]);

    $driver = $this->driver;
    Payments::extend('prog', fn () => $driver);

    $this->app->make(GatewayManager::class)
        ->registerFlow(RecurringFlow::name(), RecurringFlow::class);
});

it('charges subscriptions whose next_charge_at has passed', function (): void {
    loadPaymentModule('subscriptions');

    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_job',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('9.00', 'USD'),
        raw: ['prog' => true, 'payment_method' => 'pm_job'],
    ));

    Payments::flow('subscription')
        ->charge(Money::of('9.00', 'USD'))
        ->customer('cus_job')
        ->recurEvery('P1M')
        ->idempotencyKey('job-1')
        ->execute();

    /** @var PaymentSubscription $subscription */
    $subscription = PaymentSubscription::query()->firstOrFail();

    // Make it due in the past.
    $subscription->next_charge_at = Carbon::now()->subDay();
    $subscription->save();

    // The renewal charge succeeds.
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_job_renew',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('9.00', 'USD'),
        raw: ['prog' => true],
    ));

    (new SettleDueSubscriptions)->handle(
        $this->app->make(PaymentManager::class),
        $this->app,
    );

    $subscription->refresh();
    expect($subscription->period_index)->toBe(1)
        ->and($subscription->status)->toBe(PaymentSubscription::STATUS_ACTIVE);

    // A renewal payments row parented to the anchor now exists.
    $renewal = Payment::query()->where('parent_id', $subscription->anchor_payment_id)->first();
    expect($renewal)->not->toBeNull()
        ->and($renewal->status())->toBe(PaymentStatus::Succeeded);
});

it('is a hard no-op when the subscriptions module is not installed', function (): void {
    // Module OFF: the sweep must not touch a table that does not exist.
    (new SettleDueSubscriptions)->handle(
        $this->app->make(PaymentManager::class),
        $this->app,
    );

    expect(Schema::hasTable('payment_subscriptions'))->toBeFalse();
});
