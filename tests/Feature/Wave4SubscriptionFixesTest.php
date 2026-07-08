<?php

declare(strict_types=1);

use Gulf\Payments\Contracts\Metrics;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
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
use Illuminate\Support\Str;

/**
 * A Metrics sink that records increments so the sweep's 'charged' counter can be
 * asserted (FOLLOW-UP #2 — no-op settlements must not be counted as charges).
 */
final class RecordingSubMetrics implements Metrics
{
    /** @var array<string, int> */
    public array $counts = [];

    public function increment(string $name, int $by = 1, array $tags = []): void
    {
        $this->counts[$name] = ($this->counts[$name] ?? 0) + $by;
    }

    public function gauge(string $name, float $value, array $tags = []): void {}

    public function timing(string $name, float $ms, array $tags = []): void {}
}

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
 * Start a subscription (module ON) with a PM saved synchronously.
 */
function startSub(object $test, string $key): PaymentSubscription
{
    loadPaymentModule('subscriptions');

    $test->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_'.$key,
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('9.00', 'USD'),
        raw: ['prog' => true, 'payment_method' => 'pm_'.$key],
    ));

    Payments::flow('subscription')
        ->charge(Money::of('9.00', 'USD'))
        ->customer('cus_'.$key)
        ->recurEvery('P1M')
        ->idempotencyKey($key)
        ->execute();

    /** @var PaymentSubscription $subscription */
    $subscription = PaymentSubscription::query()->firstOrFail();

    return $subscription;
}

it('does not wedge the subscription on a transient failure — a retry actually charges', function (): void {
    $subscription = startSub($this, 'trans1');

    // The renewal hits a transient transport failure (5xx/timeout).
    $this->driver->program('createIntent', function (): void {
        throw GatewayUnavailableException::for('prog', 'server_error');
    });

    $threw = null;
    try {
        $this->app->make(PaymentManager::class)->chargeSubscription($subscription->uuid);
    } catch (GatewayUnavailableException $e) {
        $threw = $e;
    }

    expect($threw)->toBeInstanceOf(GatewayUnavailableException::class);

    // The stranded Created child was released — NOT left to wedge the deterministic
    // key — and the schedule/dunning did NOT advance (a transient is not a decline).
    $subscription->refresh();
    expect($subscription->period_index)->toBe(0)
        ->and($subscription->retry_attempt)->toBe(0)
        ->and(Payment::query()->where('parent_id', $subscription->anchor_payment_id)->count())->toBe(0);

    // The retry re-uses the SAME deterministic key and now actually charges.
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_trans1_retry',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('9.00', 'USD'),
        raw: ['prog' => true],
    ));

    $renewal = $this->app->make(PaymentManager::class)->chargeSubscription($subscription->uuid);

    expect($renewal->status())->toBe(PaymentStatus::Succeeded);

    $subscription->refresh();
    expect($subscription->period_index)->toBe(1)
        ->and($subscription->status)->toBe(PaymentSubscription::STATUS_ACTIVE);

    $child = Payment::query()->where('parent_id', $subscription->anchor_payment_id)->first();
    expect($child)->not->toBeNull()
        ->and($child->status())->toBe(PaymentStatus::Succeeded)
        ->and($child->idempotencyKey())->toBe('sub:'.$subscription->uuid.':p0:r0');
});

it('adopts a stale Created child stranded by a crash and charges on retry', function (): void {
    $subscription = startSub($this, 'adopt1');
    $anchor = Payment::query()->find($subscription->anchor_payment_id);

    // Simulate a crash BETWEEN the renewal insert and the gateway call: a Created
    // child holding the deterministic key with no gateway reference.
    Payment::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'idempotency_key' => 'sub:'.$subscription->uuid.':p0:r0',
        'flow' => $anchor->flow(),
        'gateway' => $anchor->gateway(),
        'strategy' => $anchor->strategy(),
        'status' => PaymentStatus::Created,
        'currency' => 'USD',
        'amount_authorized' => 0,
        'amount_captured' => 0,
        'amount_refunded' => 0,
        'parent_id' => $anchor->id(),
    ]);

    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_adopt1',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('9.00', 'USD'),
        raw: ['prog' => true],
    ));

    $renewal = $this->app->make(PaymentManager::class)->chargeSubscription($subscription->uuid);

    expect($renewal->status())->toBe(PaymentStatus::Succeeded);

    // The stranded row was ADOPTED (not duplicated): exactly one child, now charged.
    $children = Payment::query()->where('parent_id', $subscription->anchor_payment_id)->get();
    expect($children)->toHaveCount(1)
        ->and($children->first()->status())->toBe(PaymentStatus::Succeeded);

    expect($subscription->refresh()->period_index)->toBe(1);
});

it('does NOT advance the schedule when the driver returns a non-terminal status', function (): void {
    $subscription = startSub($this, 'proc1');
    $before = $subscription->next_charge_at;

    // A delayed off-session method returns Processing (money not moved yet).
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_proc1',
        status: PaymentStatus::Processing,
        raw: ['prog' => true],
    ));

    $renewal = $this->app->make(PaymentManager::class)->chargeSubscription($subscription->uuid);

    expect($renewal->status())->toBe(PaymentStatus::Processing);

    // Schedule NOT advanced — the webhook/reconcile confirms; the full amount was
    // NOT fabricated as captured.
    $subscription->refresh();
    expect($subscription->period_index)->toBe(0)
        ->and($subscription->retry_attempt)->toBe(0)
        ->and($subscription->next_charge_at->equalTo($before))->toBeTrue();

    $child = Payment::query()->where('parent_id', $subscription->anchor_payment_id)->first();
    expect($child->status())->toBe(PaymentStatus::Processing)
        ->and($child->amountCaptured()->minorUnits())->toBe(0);
});

it('does not count a no-op settlement as charged in the sweep', function (): void {
    $recorder = new RecordingSubMetrics;
    $this->app->instance(Metrics::class, $recorder);

    $subscription = startSub($this, 'noop1');
    $anchor = Payment::query()->find($subscription->anchor_payment_id);

    // A concurrent charger already SETTLED this exact period (Succeeded child with
    // the deterministic key) — the sweep must no-op and NOT count it as charged.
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

    $subscription->next_charge_at = Carbon::now()->subDay();
    $subscription->save();

    (new SettleDueSubscriptions)->handle($this->app->make(PaymentManager::class), $this->app);

    expect($recorder->counts['payments.settle_subscriptions.charged'] ?? 0)->toBe(0)
        ->and($subscription->refresh()->period_index)->toBe(0);
});
