<?php

declare(strict_types=1);

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\PaymentBalanceSettlementExhausted;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\RecurringFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentSubscription;
use Gulf\Payments\PaymentManager;
use Gulf\Payments\PendingPayment;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Gulf\Payments\Tests\Support\ProgrammableDriver;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * recurring → RecurringFlow (strategy 'recurring') + the opt-in subscriptions
 * module. The first charge saves the off-session PM and anchors a
 * payment_subscriptions row; chargeSubscription renews it off-session with a
 * deterministic idempotency key; a decline advances the dunning ladder and, at the
 * ceiling, cancels + fires PaymentBalanceSettlementExhausted.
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

/**
 * Start a subscription's first charge with the module ON and a PM saved
 * synchronously; returns the anchor payment + the created subscription.
 *
 * @return array{0: PendingPayment, 1: PaymentSubscription}
 */
function startSubscription(object $test, string $key, string $amount = '9.00'): array
{
    loadPaymentModule('subscriptions');

    $test->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_'.$key,
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of($amount, 'USD'),
        raw: ['prog' => true, 'payment_method' => 'pm_'.$key],
    ));

    $pending = Payments::flow('subscription')
        ->charge(Money::of($amount, 'USD'))
        ->customer('cus_'.$key)
        ->recurEvery('P1M')
        ->idempotencyKey($key)
        ->execute();

    /** @var PaymentSubscription $subscription */
    $subscription = PaymentSubscription::query()->firstOrFail();

    return [$pending, $subscription];
}

it('charges the first period, saves the PM, and anchors a subscription row', function (): void {
    [$pending, $subscription] = startSubscription($this, 'sub1');

    expect($pending->status())->toBe(PaymentStatus::Succeeded);

    $anchor = Payment::query()->where('idempotency_key', 'sub1')->first();

    expect($anchor->savedPaymentMethod())->toBe('pm_sub1')
        ->and($subscription->anchor_payment_id)->toBe($anchor->id())
        ->and($subscription->saved_payment_method)->toBe('pm_sub1')
        ->and($subscription->customer_reference)->toBe('cus_sub1')
        ->and($subscription->amount_minor)->toBe(900)
        ->and($subscription->currency)->toBe('USD')
        ->and($subscription->period)->toBe('P1M')
        ->and($subscription->status)->toBe(PaymentSubscription::STATUS_ACTIVE)
        ->and($subscription->period_index)->toBe(0)
        ->and($subscription->next_charge_at)->not->toBeNull();
});

it('renews off-session with a deterministic key, advancing the schedule', function (): void {
    [, $subscription] = startSubscription($this, 'sub2');

    $before = $subscription->next_charge_at;

    // The renewal off-session charge succeeds for the full amount.
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_renew_2',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('9.00', 'USD'),
        raw: ['prog' => true],
    ));

    $renewal = $this->app->make(PaymentManager::class)->chargeSubscription($subscription->uuid);

    expect($renewal->status())->toBe(PaymentStatus::Succeeded);

    // The renewal is a NORMAL payments row parented to the anchor, keyed by the
    // deterministic 'sub:<uuid>:p0:r0'.
    $child = $renewal->payment();
    expect($child->parentId())->toBe($subscription->anchor_payment_id)
        ->and($child->idempotencyKey())->toBe('sub:'.$subscription->uuid.':p0:r0')
        ->and($child->amountCaptured()->minorUnits())->toBe(900);

    $subscription->refresh();
    expect($subscription->period_index)->toBe(1)
        ->and($subscription->retry_attempt)->toBe(0)
        ->and($subscription->status)->toBe(PaymentSubscription::STATUS_ACTIVE)
        ->and($subscription->next_charge_at->greaterThan($before))->toBeTrue();
});

it('does not double-charge when a concurrent charger already created the period row', function (): void {
    [, $subscription] = startSubscription($this, 'sub3');

    $anchor = Payment::query()->find($subscription->anchor_payment_id);

    // Simulate the OTHER charger winning the race: it already inserted the renewal
    // row for this exact period+attempt with the deterministic key.
    Payment::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'idempotency_key' => 'sub:'.$subscription->uuid.':p0:r0',
        'flow' => $anchor->flow(),
        'gateway' => $anchor->gateway(),
        'strategy' => $anchor->strategy(),
        'status' => PaymentStatus::Succeeded,
        'currency' => 'USD',
        'amount_authorized' => 0,
        'amount_captured' => 900,
        'amount_refunded' => 0,
        'parent_id' => $anchor->id(),
    ]);

    $before = count(array_filter($this->driver->calls, fn ($c): bool => $c['method'] === 'createIntent'));

    $this->app->make(PaymentManager::class)->chargeSubscription($subscription->uuid);

    $after = count(array_filter($this->driver->calls, fn ($c): bool => $c['method'] === 'createIntent'));

    // No charge attempted — the loser is a no-op; the schedule did not advance.
    expect($after)->toBe($before)
        ->and($subscription->refresh()->period_index)->toBe(0);
});

it('advances the dunning ladder to past_due on a decline', function (): void {
    [, $subscription] = startSubscription($this, 'sub4');

    $this->driver->program('createIntent', function (): void {
        throw new PaymentDeclinedException('Your card was declined.', declineCode: 'insufficient_funds');
    });

    $failed = null;
    try {
        $this->app->make(PaymentManager::class)->chargeSubscription($subscription->uuid);
    } catch (PaymentDeclinedException $e) {
        $failed = $e;
    }

    expect($failed)->toBeInstanceOf(PaymentDeclinedException::class);

    $subscription->refresh();
    expect($subscription->status)->toBe(PaymentSubscription::STATUS_PAST_DUE)
        ->and($subscription->retry_attempt)->toBe(1);

    // The failed renewal is recorded as a linked Failed child row.
    $child = Payment::query()->where('parent_id', $subscription->anchor_payment_id)->first();
    expect($child)->not->toBeNull()
        ->and($child->status())->toBe(PaymentStatus::Failed);
});

it('cancels the subscription and fires PaymentBalanceSettlementExhausted at the ceiling', function (): void {
    config()->set('payments.settlement.max_attempts', 1);

    [, $subscription] = startSubscription($this, 'sub5');

    $exhausted = false;
    $this->app->make('events')->listen(PaymentBalanceSettlementExhausted::class, function () use (&$exhausted): void {
        $exhausted = true;
    });

    $this->driver->program('createIntent', function (): void {
        throw new PaymentDeclinedException('Your card was declined.', declineCode: 'insufficient_funds');
    });

    try {
        $this->app->make(PaymentManager::class)->chargeSubscription($subscription->uuid);
    } catch (PaymentDeclinedException) {
        // expected
    }

    $subscription->refresh();
    expect($subscription->status)->toBe(PaymentSubscription::STATUS_CANCELED)
        ->and($subscription->retry_attempt)->toBe(1)
        ->and($exhausted)->toBeTrue();
});

it('short-circuits to canceled on a hard-decline code regardless of attempt count', function (): void {
    config()->set('payments.settlement.max_attempts', 6);
    config()->set('payments.settlement.hard_decline_is_terminal', true);

    [, $subscription] = startSubscription($this, 'sub6');

    $this->driver->program('createIntent', function (): void {
        throw new PaymentDeclinedException('Lost card.', declineCode: 'lost_card');
    });

    try {
        $this->app->make(PaymentManager::class)->chargeSubscription($subscription->uuid);
    } catch (PaymentDeclinedException) {
        // expected
    }

    expect($subscription->refresh()->status)->toBe(PaymentSubscription::STATUS_CANCELED);
});

it('is a no-op with the subscriptions module OFF (no row, chargeSubscription throws)', function (): void {
    // Module OFF (default): the recurring first charge still succeeds but anchors
    // NO subscription row.
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_off',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('9.00', 'USD'),
        raw: ['prog' => true, 'payment_method' => 'pm_off'],
    ));

    $pending = Payments::flow('subscription')
        ->charge(Money::of('9.00', 'USD'))
        ->recurEvery('P1M')
        ->idempotencyKey('sub-off')
        ->execute();

    expect($pending->status())->toBe(PaymentStatus::Succeeded)
        ->and(Schema::hasTable('payment_subscriptions'))->toBeFalse();

    // chargeSubscription fails fast with an actionable error when the module is off.
    $this->app->make(PaymentManager::class)->chargeSubscription('whatever');
})->throws(GatewayConfigurationException::class, 'subscriptions module is not installed');
