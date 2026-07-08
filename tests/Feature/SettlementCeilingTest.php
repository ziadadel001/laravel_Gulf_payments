<?php

declare(strict_types=1);

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\PaymentBalanceSettlementExhausted;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\DepositBalanceFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\PaymentManager;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Gulf\Payments\Tests\Support\ProgrammableDriver;

/**
 * The deposit_balance settlement retry ceiling (Wave 3). The opt-in
 * payments.settle_attempts column (shipped in the subscriptions module) activates
 * the ceiling: once config('payments.settlement.max_attempts') declined attempts
 * are reached — or a hard-decline code short-circuits — the balance is left
 * un-restored (the sweep stops) and PaymentBalanceSettlementExhausted fires.
 * Without the column the behavior is unchanged (restore + retry forever).
 */
beforeEach(function (): void {
    $this->driver = new ProgrammableDriver;

    config()->set('payments.gateways.prog', ['driver' => ProgrammableDriver::class]);
    config()->set('payments.flows.deposit_balance.gateway', 'prog');
    config()->set('payments.flows.deposit_balance.strategy', 'deposit_balance');

    $driver = $this->driver;
    Payments::extend('prog', fn () => $driver);

    $this->app->make(GatewayManager::class)
        ->registerFlow(DepositBalanceFlow::name(), DepositBalanceFlow::class);
});

/**
 * Make a succeeded deposit with a saved PM + a 70.00 deferred balance.
 */
function makeDeposit(object $test, string $key): string
{
    $test->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_'.$key,
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('30.00', 'USD'),
        raw: ['prog' => true, 'payment_method' => 'pm_'.$key],
    ));

    $pending = Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->idempotencyKey($key)
        ->execute();

    return $pending->payment()->uuid();
}

it('exhausts the ceiling: leaves balance_due null and fires the exhausted event', function (): void {
    loadPaymentModule('subscriptions'); // brings the settle_attempts column
    config()->set('payments.settlement.max_attempts', 1);

    $uuid = makeDeposit($this, 'ceil-1');

    $exhausted = false;
    $this->app->make('events')->listen(PaymentBalanceSettlementExhausted::class, function () use (&$exhausted): void {
        $exhausted = true;
    });

    $this->driver->program('createIntent', function (): void {
        throw new PaymentDeclinedException('Declined.', declineCode: 'insufficient_funds');
    });

    try {
        $this->app->make(PaymentManager::class)->settleBalance($uuid);
    } catch (PaymentDeclinedException) {
        // expected
    }

    $row = Payment::query()->where('uuid', $uuid)->first();

    // Balance is NOT restored (ceiling hit) and the terminal event fired.
    expect($row->balanceDue())->toBeNull()
        ->and((int) $row->settle_attempts)->toBe(1)
        ->and($exhausted)->toBeTrue()
        // The deposit itself still stands.
        ->and($row->status())->toBe(PaymentStatus::Succeeded);
});

it('keeps the balance retryable below the ceiling, counting the attempt', function (): void {
    loadPaymentModule('subscriptions');
    config()->set('payments.settlement.max_attempts', 6);

    $uuid = makeDeposit($this, 'ceil-2');

    $exhausted = false;
    $this->app->make('events')->listen(PaymentBalanceSettlementExhausted::class, function () use (&$exhausted): void {
        $exhausted = true;
    });

    $this->driver->program('createIntent', function (): void {
        throw new PaymentDeclinedException('Declined.', declineCode: 'insufficient_funds');
    });

    try {
        $this->app->make(PaymentManager::class)->settleBalance($uuid);
    } catch (PaymentDeclinedException) {
        // expected
    }

    $row = Payment::query()->where('uuid', $uuid)->first();

    // Below the ceiling: balance restored for a later retry, attempt counted, no event.
    expect($row->balanceDue()?->minorUnits())->toBe(7000)
        ->and((int) $row->settle_attempts)->toBe(1)
        ->and($exhausted)->toBeFalse();
});

it('short-circuits on a hard-decline code even below the attempt ceiling', function (): void {
    loadPaymentModule('subscriptions');
    config()->set('payments.settlement.max_attempts', 6);
    config()->set('payments.settlement.hard_decline_is_terminal', true);

    $uuid = makeDeposit($this, 'ceil-3');

    $this->driver->program('createIntent', function (): void {
        throw new PaymentDeclinedException('Stolen card.', declineCode: 'stolen_card');
    });

    try {
        $this->app->make(PaymentManager::class)->settleBalance($uuid);
    } catch (PaymentDeclinedException) {
        // expected
    }

    // Hard decline → terminal on the first attempt; balance left un-restored.
    expect(Payment::query()->where('uuid', $uuid)->first()->balanceDue())->toBeNull();
});

it('is fully backward-compatible without the settle_attempts column (retry forever)', function (): void {
    // No subscriptions module loaded → no settle_attempts column → today's behavior.
    config()->set('payments.settlement.max_attempts', 1);

    $uuid = makeDeposit($this, 'ceil-4');

    $exhausted = false;
    $this->app->make('events')->listen(PaymentBalanceSettlementExhausted::class, function () use (&$exhausted): void {
        $exhausted = true;
    });

    $this->driver->program('createIntent', function (): void {
        throw new PaymentDeclinedException('Declined.', declineCode: 'insufficient_funds');
    });

    try {
        $this->app->make(PaymentManager::class)->settleBalance($uuid);
    } catch (PaymentDeclinedException) {
        // expected
    }

    // Ceiling inert: balance restored, no exhausted event — exactly pre-Wave-3.
    expect(Payment::query()->where('uuid', $uuid)->first()->balanceDue()?->minorUnits())->toBe(7000)
        ->and($exhausted)->toBeFalse();
});
