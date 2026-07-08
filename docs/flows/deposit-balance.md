# Flow: `deposit_balance`

**Strategy:** `deposit_balance` (`Gulf\Payments\Flows\DepositBalanceFlow`)
**Use it when:** you want a deposit now and the remainder later — a booking
deposit with the balance on arrival, a "pay 30% today, 70% before the event"
plan.

## What it does

Charges the **deposit** now with `setup_future_usage: off_session` so the payment
method is saved, then settles the **balance** later off-session using the saved
PM. It is modelled as **two charges on one ledger row** (linked by `parent_id`
for a failed attempt), not partial capture — Stripe partial capture voids the
remainder, so it can't express deposit-now / charge-more-later.

On the deposit's success the row is `Succeeded` (`amount_captured` = deposit),
and the saved payment-method reference plus the customer and `balance_due` are
recorded on the row so `settleBalance()` can charge it later.

## Config

```php
// config/payments.php → flows
'deposit_balance' => [
    'gateway' => 'stripe',
    'strategy' => 'deposit_balance',
    'params' => [
        'deposit' => 'immediate',
        'balance' => 'deferred',
        'settle' => 'action',   // 'action' (settleBalance) or 'time' (schedule)
        'off_session' => true,
    ],
],
```

Required capabilities: `CreateIntent`, `OffSession`.

## Lifecycle

```
execute()  ->deposit()->balance()->customer()->paymentMethod()
   → persist 'created' row (balance_due, balance_due_at, customer_reference)
   → createIntent(setup_future_usage: off_session)   [charge the deposit]
   → Succeeded  (deposit captured, saved PM recorded)
        │
        ├─ Payments::settleBalance($uuid)     → off-session PaymentIntent on saved PM
        │      success                        → PaymentBalanceCharged (onBalanceCharged)
        │      hard decline                   → linked Failed child row + PaymentFailed
        │                                        (deposit stands, balance retained)
        │
        └─ balance_due_at passes, SettleDueBalances runs → same off-session settle
```

## Fluent example

```php
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Models\Payment;

$pending = Payments::flow('deposit_balance')
    ->deposit(Money::of('30.00', 'USD'))            // charged now
    ->balance(Money::of('70.00', 'USD'))            // charged later
    ->customer($user->stripe_customer_id)           // REQUIRED for the off-session charge
    ->paymentMethod($pmId)
    ->settleBalanceAfter(now()->addDays(7))         // optional auto-settle time
    ->for($booking)
    ->onBalanceCharged(fn (Payment $p) => /* … */)
    ->execute();

// $pending->status() is Succeeded (deposit charged; balance pending).
```

> The **customer** matters: Stripe rejects a bare `pm_...` + confirm + off_session
> without the owning customer. The builder records the customer reference on the
> deposit row so `settleBalance()` can confirm the balance against it.

## Settling the balance

Settle on demand (the "x action" trigger):

```php
Payments::settleBalance($uuid);
```

`settleBalance()` creates a **second** off-session PaymentIntent for `balance_due`
against the saved PM, using a **fresh per-attempt idempotency key** (a retried
balance charge must be a distinct request; reusing the key returns the cached
declined result). On success it moves `amount_captured` up by `balance_due`,
clears `balance_due`, and emits `PaymentBalanceCharged` (firing `onBalanceCharged`).

## Auto-settle on a schedule

```php
use Gulf\Payments\Jobs\SettleDueBalances;

$schedule->job(new SettleDueBalances)->hourly();
```

`SettleDueBalances` off-session-charges every row with a positive `balance_due`
past `balance_due_at`. A hard decline is swallowed by the sweep (the manager has
already recorded the failed attempt and emitted `PaymentFailed`), leaving
`balance_due` intact so the next run retries.

## Declines

A hard off-session decline (no SCA available) surfaces as
`PaymentDeclinedException` from the driver. Because the deposit row is already
`Succeeded` — a legal terminal-money state the state machine won't move to
`Failed` — the failed **attempt** is recorded as a linked child row
(`parent_id` → the deposit) that transitions `Created → Failed` and emits
`PaymentFailed`. The exception is rethrown so the caller sees the decline; the
deposit itself stands and the balance is left for retry (notify the customer to
update their card, then call `settleBalance()` again).

## Testing

```php
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Data\Money;

it('charges the deposit and settles the balance', function () {
    $fake = Payments::fake();

    $pending = Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->customer('cus_test')
        ->paymentMethod('pm_test')
        ->execute();

    $fake->assertInitiated('deposit_balance');

    Payments::settleBalance($pending->payment()->uuid());
    $fake->assertBalanceSettled($pending->payment()->uuid());
});
```

Program an off-session decline to exercise the failed-attempt path:

```php
use Gulf\Payments\Exceptions\PaymentDeclinedException;

$fake = Payments::fake();
// deposit succeeds, balance charge declines:
$fake->driver()->program('createIntent', fn () => throw
    new PaymentDeclinedException('Your card was declined.', declineCode: 'card_declined'));
```
