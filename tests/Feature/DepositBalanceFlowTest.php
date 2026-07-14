<?php

declare(strict_types=1);

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\PaymentBalanceCharged;
use Gulf\Payments\Events\PaymentFailed;
use Gulf\Payments\Events\PaymentSucceeded;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\DepositBalanceFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\PaymentManager;
use Gulf\Payments\State\PaymentTransitioner;
use Gulf\Payments\Tests\Support\ProgrammableDriver;
use Illuminate\Support\Carbon;

/**
 * deposit_balance → DepositBalanceFlow (strategy 'deposit_balance').
 * Deposit charged now (PM saved, balance recorded); settleBalance charges the
 * remainder off-session; a hard off-session decline → Failed + exception.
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

it('charges the deposit now, saves the PM and records the balance due', function (): void {
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_dep_1',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('30.00', 'USD'),
        raw: ['prog' => true, 'payment_method' => 'pm_saved_1'],
    ));

    $pending = Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->idempotencyKey('dep-1')
        ->execute();

    expect($pending->status())->toBe(PaymentStatus::Succeeded);

    $row = Payment::query()->where('idempotency_key', 'dep-1')->first();

    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->amountCaptured()->minorUnits())->toBe(3000)
        ->and($row->balanceDue()?->minorUnits())->toBe(7000)
        ->and($row->savedPaymentMethod())->toBe('pm_saved_1');
});

it('settles the balance off-session, clearing balance_due and firing PaymentBalanceCharged', function (): void {
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_dep_2',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('30.00', 'USD'),
        raw: ['prog' => true, 'payment_method' => 'pm_saved_2'],
    ));

    $pending = Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->idempotencyKey('dep-2')
        ->execute();

    $uuid = $pending->payment()->uuid();

    $balanceCharged = false;
    $this->app->make('events')->listen(PaymentBalanceCharged::class, function () use (&$balanceCharged): void {
        $balanceCharged = true;
    });

    // The settlement createIntent succeeds (default programmed response above
    // returns Succeeded; reset to a clean success for the balance charge).
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_dep_2',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('70.00', 'USD'),
        raw: ['prog' => true],
    ));

    $settled = $this->app->make(PaymentManager::class)->settleBalance($uuid);

    expect($balanceCharged)->toBeTrue()
        ->and($settled->status())->toBe(PaymentStatus::Succeeded);

    $row = Payment::query()->where('uuid', $uuid)->first();

    expect($row->balanceDue())->toBeNull()
        ->and($row->amountCaptured()->minorUnits())->toBe(10000);
});

it('transitions to Failed and rethrows on an off-session decline', function (): void {
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_dep_3',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('30.00', 'USD'),
        raw: ['prog' => true, 'payment_method' => 'pm_saved_3'],
    ));

    $pending = Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->idempotencyKey('dep-3')
        ->execute();

    $uuid = $pending->payment()->uuid();

    $failed = false;
    $this->app->make('events')->listen(PaymentFailed::class, function () use (&$failed): void {
        $failed = true;
    });

    // The balance charge hard-declines off-session.
    $this->driver->program('createIntent', function (): void {
        throw new PaymentDeclinedException('Your card was declined.', declineCode: 'card_declined');
    });

    $threw = null;

    try {
        $this->app->make(PaymentManager::class)->settleBalance($uuid);
    } catch (PaymentDeclinedException $e) {
        $threw = $e;
    }

    expect($threw)->toBeInstanceOf(PaymentDeclinedException::class)
        ->and($threw->declineCode())->toBe('card_declined')
        ->and($failed)->toBeTrue();

    // The deposit itself stands (its money is real); the failed balance attempt is
    // a linked child row (Created → Failed), so the deposit's balance_due remains
    // for a retry.
    $deposit = Payment::query()->where('uuid', $uuid)->first();

    expect($deposit->status())->toBe(PaymentStatus::Succeeded)
        ->and($deposit->balanceDue()?->minorUnits())->toBe(7000);

    $child = Payment::query()->where('parent_id', $deposit->id())->first();

    expect($child)->not->toBeNull()
        ->and($child->status())->toBe(PaymentStatus::Failed);
});

/**
 * F1 — a real Stripe deposit confirms client-side, so the saved PM + customer
 * only arrive on the async payment_intent.succeeded webhook. advance() must
 * harvest them from $event->raw['data']['object'] and stamp the row, after which
 * settleBalance() works.
 */
it('stamps the saved PM + customer from the async webhook event, then settles', function (): void {
    // The deposit initiate returns Processing WITHOUT a saved PM (client-side
    // confirmation), and records the balance due.
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_async_1',
        status: PaymentStatus::Processing,
        raw: ['prog' => true],
    ));

    $pending = Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->idempotencyKey('dep-async-1')
        ->execute();

    $uuid = $pending->payment()->uuid();
    $row = Payment::query()->where('uuid', $uuid)->first();

    // Nothing saved yet — the deposit is only Processing.
    expect($row->status())->toBe(PaymentStatus::Processing)
        ->and($row->savedPaymentMethod())->toBeNull()
        ->and($row->customerReference())->toBeNull();

    // The async succeeded event carries the full Stripe event; the PI object holds
    // payment_method (expanded object) + customer (string id).
    $event = new NormalizedEvent(
        eventId: 'evt_async_1',
        type: 'payment_intent.succeeded',
        gatewayReference: 'pi_async_1',
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        amountCaptured: Money::of('30.00', 'USD'),
        raw: ['data' => ['object' => [
            'id' => 'pi_async_1',
            'payment_method' => ['id' => 'pm_async_saved'],
            'customer' => 'cus_async_1',
        ]]],
    );

    $flow = new DepositBalanceFlow;
    $result = $flow->advance($row, $event, $this->driver);
    $this->app->make(PaymentTransitioner::class)->applyEventResult($row, $result, $event);

    $row = Payment::query()->where('uuid', $uuid)->first();

    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->savedPaymentMethod())->toBe('pm_async_saved')
        ->and($row->customerReference())->toBe('cus_async_1');

    // A subsequent settleBalance() now works off the async-stamped PM.
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_async_1',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('70.00', 'USD'),
        raw: ['prog' => true],
    ));

    $settled = $this->app->make(PaymentManager::class)->settleBalance($uuid);

    expect($settled->status())->toBe(PaymentStatus::Succeeded);

    $row = Payment::query()->where('uuid', $uuid)->first();
    expect($row->balanceDue())->toBeNull()
        ->and($row->amountCaptured()->minorUnits())->toBe(10000);
});

/**
 * F1 — advance() must NOT overwrite an already-saved PM/customer.
 */
it('does not overwrite an existing saved PM on a later webhook', function (): void {
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_async_2',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('30.00', 'USD'),
        raw: ['prog' => true, 'payment_method' => 'pm_original'],
    ));

    $pending = Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->idempotencyKey('dep-async-2')
        ->execute();

    $uuid = $pending->payment()->uuid();
    $row = Payment::query()->where('uuid', $uuid)->first();

    expect($row->savedPaymentMethod())->toBe('pm_original');

    $event = new NormalizedEvent(
        eventId: 'evt_async_2',
        type: 'payment_intent.succeeded',
        gatewayReference: 'pi_async_2',
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => ['payment_method' => 'pm_different']]],
    );

    (new DepositBalanceFlow)->advance($row, $event, $this->driver);

    expect($row->savedPaymentMethod())->toBe('pm_original');
});

/**
 * F2 — a pre-claimed balance (by a concurrent settler) must NOT be charged again.
 */
it('does not double-charge when the balance was already claimed by another settler', function (): void {
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_cas_1',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('30.00', 'USD'),
        raw: ['prog' => true, 'payment_method' => 'pm_cas_1'],
    ));

    $pending = Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->idempotencyKey('dep-cas-1')
        ->execute();

    $uuid = $pending->payment()->uuid();

    // Simulate the OTHER settler winning the race: the identical conditional
    // UPDATE nulls balance_due first.
    $claimed = Payment::query()
        ->where('uuid', $uuid)
        ->whereNotNull('balance_due')
        ->where('balance_due', '>', 0)
        ->update(['balance_due' => null]);

    expect($claimed)->toBe(1);

    // Count createIntent calls from here.
    $before = count(array_filter($this->driver->calls, fn ($c): bool => $c['method'] === 'createIntent'));

    $settled = $this->app->make(PaymentManager::class)->settleBalance($uuid);

    $after = count(array_filter($this->driver->calls, fn ($c): bool => $c['method'] === 'createIntent'));

    // No charge was attempted — the loser is a no-op.
    expect($after)->toBe($before)
        ->and($settled->status())->toBe(PaymentStatus::Succeeded);

    $row = Payment::query()->where('uuid', $uuid)->first();
    // Balance stays cleared; amount_captured is still just the deposit (no balance added).
    expect($row->balanceDue())->toBeNull()
        ->and($row->amountCaptured()->minorUnits())->toBe(3000);
});

/**
 * F5 — settling a deposit with no saved PM throws an actionable error.
 */
it('throws GatewayConfigurationException when settling with no saved payment method', function (): void {
    // Deposit succeeds but the raw carries NO payment_method → nothing saved.
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_nopm_1',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('30.00', 'USD'),
        raw: ['prog' => true],
    ));

    $pending = Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->idempotencyKey('dep-nopm-1')
        ->execute();

    $uuid = $pending->payment()->uuid();

    expect(Payment::query()->where('uuid', $uuid)->first()->savedPaymentMethod())->toBeNull();

    // The balance is NOT charged and balance_due is left intact for a later retry
    // once a PM is saved (asserted in the companion test below).
    $this->app->make(PaymentManager::class)->settleBalance($uuid);
})->throws(GatewayConfigurationException::class, 'no saved payment method');

it('leaves the balance intact and uncharged after a null-PM settle error', function (): void {
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_nopm_2',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('30.00', 'USD'),
        raw: ['prog' => true],
    ));

    $pending = Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->idempotencyKey('dep-nopm-2')
        ->execute();

    $uuid = $pending->payment()->uuid();
    $before = count(array_filter($this->driver->calls, fn ($c): bool => $c['method'] === 'createIntent'));

    try {
        $this->app->make(PaymentManager::class)->settleBalance($uuid);
    } catch (GatewayConfigurationException) {
        // expected
    }

    $after = count(array_filter($this->driver->calls, fn ($c): bool => $c['method'] === 'createIntent'));
    $row = Payment::query()->where('uuid', $uuid)->first();

    expect($after)->toBe($before)
        ->and($row->balanceDue()?->minorUnits())->toBe(7000);
});

/**
 * F6 — settleBalance must NOT re-emit PaymentSucceeded (which would double-fire
 * receipt/fulfilment listeners); only PaymentBalanceCharged announces the settle.
 */
it('fires PaymentBalanceCharged but NOT PaymentSucceeded again on settle', function (): void {
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_f6_1',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('30.00', 'USD'),
        raw: ['prog' => true, 'payment_method' => 'pm_f6_1'],
    ));

    $pending = Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->idempotencyKey('dep-f6-1')
        ->execute();

    $uuid = $pending->payment()->uuid();

    // Start listening only AFTER the deposit (which legitimately fired Succeeded once).
    $succeededCount = 0;
    $balanceChargedCount = 0;
    $this->app->make('events')->listen(PaymentSucceeded::class, function () use (&$succeededCount): void {
        $succeededCount++;
    });
    $this->app->make('events')->listen(PaymentBalanceCharged::class, function () use (&$balanceChargedCount): void {
        $balanceChargedCount++;
    });

    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_f6_1',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('70.00', 'USD'),
        raw: ['prog' => true],
    ));

    $this->app->make(PaymentManager::class)->settleBalance($uuid);

    expect($balanceChargedCount)->toBe(1)
        ->and($succeededCount)->toBe(0);

    $row = Payment::query()->where('uuid', $uuid)->first();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->amountCaptured()->minorUnits())->toBe(10000);
});

/**
 * The settle-attempt idempotency keys observed on the driver (the balance charge uses a
 * deterministic `balance:<uuid>:a<n>` key; the deposit charge uses the app key).
 *
 * @return list<string>
 */
function settleAttemptKeys(object $driver): array
{
    return array_values(array_map(
        static fn (array $c): string => (string) $c['ctx']->idempotencyKey,
        array_filter(
            $driver->calls,
            static fn (array $c): bool => $c['method'] === 'createIntent'
                && str_contains((string) ($c['ctx']?->idempotencyKey ?? ''), 'balance:'),
        ),
    ));
}

/**
 * The HIGH audit finding (money-safety): a TRANSIENT/timeout failure of an off-session
 * balance charge must NOT rotate the idempotency key — a retry has to forward the SAME key
 * so a lost-response charge (one that actually succeeded at the gateway) is DEDUPED, not
 * charged twice. Previously settleBalance minted a fresh random key every attempt.
 */
it('reuses the SAME idempotency key across a transient-failure retry (no off-session double-charge)', function (): void {
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_txn_1',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('30.00', 'USD'),
        raw: ['prog' => true, 'payment_method' => 'pm_txn_1'],
    ));

    $uuid = Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->idempotencyKey('dep-txn-1')
        ->execute()->payment()->uuid();

    // Settle attempt #1 fails transiently (the lost-response class — RETRYABLE, same key).
    $this->driver->program('createIntent', function (): void {
        throw GatewayUnavailableException::for('prog', 'connection_error');
    });
    try {
        $this->app->make(PaymentManager::class)->settleBalance($uuid);
    } catch (GatewayUnavailableException) {
        // expected — the row stays retryable
    }

    $row = Payment::query()->where('uuid', $uuid)->first();
    // Balance still owed; NO Failed child recorded on the transient path (so the key does not rotate).
    expect($row->balanceDue()?->minorUnits())->toBe(7000)
        ->and(Payment::query()->where('parent_id', $row->id())->count())->toBe(0);

    // Settle attempt #2 succeeds (as if the timed-out charge is now confirmed).
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_txn_1',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('70.00', 'USD'),
        raw: ['prog' => true],
    ));
    $this->app->make(PaymentManager::class)->settleBalance($uuid);

    // Both settle attempts carried the IDENTICAL deterministic key → the gateway would dedupe
    // a lost-response charge instead of double-charging the saved card.
    $keys = settleAttemptKeys($this->driver);
    expect($keys)->toHaveCount(2)
        ->and($keys[0])->toBe($keys[1])
        ->and($keys[0])->toContain(':a0');
});

/**
 * The complementary invariant: a genuine DECLINE must still ROTATE the key (a distinct
 * gateway request that is not the cached decline, and a distinct Failed-child row key).
 */
it('rotates the idempotency key on a genuine decline', function (): void {
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_rot_1',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('30.00', 'USD'),
        raw: ['prog' => true, 'payment_method' => 'pm_rot_1'],
    ));

    $uuid = Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->idempotencyKey('dep-rot-1')
        ->execute()->payment()->uuid();

    // Settle attempt #1 hard-declines → records a Failed child (rotation counter advances).
    $this->driver->program('createIntent', function (): void {
        throw new PaymentDeclinedException('Your card was declined.', declineCode: 'card_declined');
    });
    try {
        $this->app->make(PaymentManager::class)->settleBalance($uuid);
    } catch (PaymentDeclinedException) {
        // expected
    }

    $row = Payment::query()->where('uuid', $uuid)->first();
    expect(Payment::query()->where('parent_id', $row->id())->where('status', PaymentStatus::Failed->value)->count())->toBe(1);

    // Settle attempt #2 succeeds.
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_rot_1',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('70.00', 'USD'),
        raw: ['prog' => true],
    ));
    $this->app->make(PaymentManager::class)->settleBalance($uuid);

    // The two settle attempts used DIFFERENT keys (a0 then a1) — the decline rotates it.
    $keys = settleAttemptKeys($this->driver);
    expect($keys)->toHaveCount(2)
        ->and($keys[0])->not->toBe($keys[1])
        ->and($keys[0])->toContain(':a0')
        ->and($keys[1])->toContain(':a1');
});
