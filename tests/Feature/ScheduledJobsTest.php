<?php

declare(strict_types=1);

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\PaymentBalanceCharged;
use Gulf\Payments\Events\PaymentCanceled;
use Gulf\Payments\Events\PaymentProcessing;
use Gulf\Payments\Events\ReconcileRepaired;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\AuthorizeCaptureFlow;
use Gulf\Payments\Flows\DepositBalanceFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Jobs\ExpireHeldPayments;
use Gulf\Payments\Jobs\ReconcilePendingPayments;
use Gulf\Payments\Jobs\SettleDueBalances;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Tests\Support\ProgrammableDriver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The M4 scheduled safety-net jobs: ExpireHeldPayments voids overdue holds,
 * SettleDueBalances off-session-charges due balances, ReconcilePendingPayments
 * polls stuck rows to their terminal state. All network-free via a fake driver.
 */
beforeEach(function (): void {
    $this->driver = new ProgrammableDriver;

    config()->set('payments.gateways.prog', ['driver' => ProgrammableDriver::class]);

    $driver = $this->driver;
    Payments::extend('prog', fn () => $driver);

    $manager = $this->app->make(GatewayManager::class);
    $manager->registerFlow(AuthorizeCaptureFlow::name(), AuthorizeCaptureFlow::class);
    $manager->registerFlow(DepositBalanceFlow::name(), DepositBalanceFlow::class);
});

/**
 * Persist a row directly with a controlled shape (bypassing initiate) so the job
 * filters can be exercised deterministically.
 *
 * @param  array<string, mixed>  $attributes
 */
function makePaymentRow(array $attributes): Payment
{
    return Payment::query()->create(array_merge([
        'uuid' => (string) Str::orderedUuid(),
        'flow' => 'book_pay_later',
        'gateway' => 'prog',
        'strategy' => 'authorize_capture',
        'status' => PaymentStatus::RequiresCapture,
        'currency' => 'USD',
        'amount_authorized' => 0,
        'amount_captured' => 0,
        'amount_refunded' => 0,
    ], $attributes));
}

it('voids an expired hold via ExpireHeldPayments', function (): void {
    $canceled = false;
    $this->app->make('events')->listen(PaymentCanceled::class, function () use (&$canceled): void {
        $canceled = true;
    });

    $expired = makePaymentRow([
        'gateway_reference' => 'pi_expired',
        'amount_authorized' => 10000,
        'status' => PaymentStatus::RequiresCapture,
        'expires_at' => Carbon::now()->subHour(),
    ]);

    // A still-valid hold must NOT be swept.
    $fresh = makePaymentRow([
        'gateway_reference' => 'pi_fresh',
        'amount_authorized' => 5000,
        'status' => PaymentStatus::RequiresCapture,
        'expires_at' => Carbon::now()->addHour(),
    ]);

    $this->app->call([new ExpireHeldPayments, 'handle']);

    expect($expired->fresh()->status())->toBe(PaymentStatus::Canceled)
        ->and($fresh->fresh()->status())->toBe(PaymentStatus::RequiresCapture)
        ->and($canceled)->toBeTrue();
});

it('off-session charges a due balance via SettleDueBalances', function (): void {
    $charged = false;
    $this->app->make('events')->listen(PaymentBalanceCharged::class, function () use (&$charged): void {
        $charged = true;
    });

    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_balance',
        status: PaymentStatus::Succeeded,
        raw: ['prog' => true],
    ));

    $deposit = makePaymentRow([
        'flow' => 'deposit_balance',
        'strategy' => 'deposit_balance',
        'gateway_reference' => 'pi_deposit',
        'status' => PaymentStatus::Succeeded,
        'amount_captured' => 3000,
        'balance_due' => 7000,
        'balance_due_at' => Carbon::now()->subMinute(),
        'saved_payment_method' => 'pm_saved_1',
    ]);

    // A balance not yet due must NOT be charged.
    $notDue = makePaymentRow([
        'flow' => 'deposit_balance',
        'strategy' => 'deposit_balance',
        'gateway_reference' => 'pi_deposit_2',
        'status' => PaymentStatus::Succeeded,
        'amount_captured' => 3000,
        'balance_due' => 7000,
        'balance_due_at' => Carbon::now()->addDay(),
        'saved_payment_method' => 'pm_saved_2',
    ]);

    $this->app->call([new SettleDueBalances, 'handle']);

    $deposit->refresh();

    expect($deposit->balanceDue())->toBeNull()
        ->and($deposit->amountCaptured()->minorUnits())->toBe(10000)
        ->and($charged)->toBeTrue()
        ->and($notDue->fresh()->balance_due)->toBe(7000);
});

it('reconciles a stuck processing row to its terminal state via ReconcilePendingPayments', function (): void {
    config()->set('payments.idempotency.reuse_window', 0);

    $this->driver->program('retrieve', new GatewayResponse(
        gatewayReference: 'pi_stuck',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('40.00', 'USD'),
        raw: ['prog' => true],
    ));

    $stuck = makePaymentRow([
        'flow' => 'pay_now',
        'strategy' => 'payment_intent',
        'gateway_reference' => 'pi_stuck',
        'status' => PaymentStatus::Processing,
    ]);

    $this->app->call([new ReconcilePendingPayments, 'handle']);

    expect($stuck->fresh()->status())->toBe(PaymentStatus::Succeeded);
});

it('does NOT count a same-state poll as a repair, but STILL re-emits the lifecycle event (the reactor backstop)', function (): void {
    config()->set('payments.idempotency.reuse_window', 0);

    // The gateway still reports the SAME non-terminal status the row already holds (a genuinely
    // still-pending intent) — NOT a repair.
    $this->driver->program('retrieve', new GatewayResponse(
        gatewayReference: 'pi_still',
        status: PaymentStatus::Processing,
        raw: ['prog' => true],
    ));

    $row = makePaymentRow([
        'flow' => 'pay_now',
        'strategy' => 'payment_intent',
        'gateway_reference' => 'pi_still',
        'status' => PaymentStatus::Processing,
    ]);

    $repaired = 0;
    $reProcessed = 0;
    $this->app->make('events')->listen(ReconcileRepaired::class, function () use (&$repaired): void {
        $repaired++;
    });
    $this->app->make('events')->listen(PaymentProcessing::class, function () use (&$reProcessed): void {
        $reProcessed++;
    });

    $this->app->call([new ReconcilePendingPayments, 'handle']);

    // Row unchanged and NOT counted as a repair (no false ReconcileRepaired / inflated metric) —
    // but PaymentProcessing IS re-emitted, which is the deliberate backstop a SupportsOrderAuthorization
    // reactor (Tamara/PayPal) relies on to re-fire the authorise/capture for a stuck approved row.
    expect($row->fresh()->status())->toBe(PaymentStatus::Processing)
        ->and($repaired)->toBe(0)          // NOT a false repair
        ->and($reProcessed)->toBe(1);      // the reactor re-trigger is preserved
});
