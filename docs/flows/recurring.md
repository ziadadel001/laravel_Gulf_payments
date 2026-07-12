# Flow: `recurring`

**Strategy:** `recurring` (`Gulf\Payments\Flows\RecurringFlow`)
**Use it when:** you want a subscription — a membership, a SaaS plan, a
"charge this card every month" arrangement where you own the schedule.

Most configs name the flow `subscription` (the shipped key); the flow name and
config key are free — point any `flows.*` block's `strategy` at `recurring`.

## What it does

`initiate()` charges the **first period now** via `createIntent()` with
`setup_future_usage: off_session`, reusing the proven `deposit_balance`
off-session precedent so the payment method is **saved** for every later
renewal. It reuses the same engine as `deposit_balance` — this is not a
gateway-native subscription object (except in Stripe Checkout `mode:
subscription`, which is the `hosted_checkout` flow's concern).

When the **`subscriptions` schema module** is installed **and** the builder
called `->recurEvery($period)`, the manager anchors a `payment_subscriptions`
schedule row to this first charge. Every later renewal is then a **manager
operation** — `PaymentManager::chargeSubscription()` — an off-session charge on
the saved PM, persisted as a normal `payments` row **parented to the anchor** (so
refund / void / dispute keep working on each renewal), with a deterministic
idempotency key so a concurrent or retried renewal can never double-charge.

The saved PM + customer are harvested from the gateway response. On a real
Stripe first charge that confirms client-side, they arrive on the async
`payment_intent.succeeded` event, so `advance()` stamps them onto the row (only
when currently null) mirroring `DepositBalanceFlow`.

## Config

```php
// config/payments.php → flows
'subscription' => [
    'gateway' => 'stripe',
    'strategy' => 'recurring',
    'params' => [
        'capture' => 'automatic',
        'confirmation' => 'automatic',   // automatic | manual | webhook | poll
        'off_session' => true,           // save the PM for renewals
    ],
],
```

Required capabilities: `CreateIntent`, `OffSession`.

### Params (`describeParams`)

| Param | Values | Default |
| --- | --- | --- |
| `capture` | `automatic` | `automatic` |
| `confirmation` | `automatic` \| `manual` \| `webhook` \| `poll` | `automatic` |
| `off_session` | bool | `true` |

## Schema module

Recurring renewals need the opt-in **`subscriptions`** module — without it,
`->recurEvery()` is a silent no-op (the first charge still lands, but no schedule
row is created and nothing renews):

```bash
php artisan payments:install --with=subscriptions
```

```env
PAYMENTS_SCHEMA_SUBSCRIPTIONS=true
```

It creates `payment_subscriptions` (the schedule + saved off-session PM/customer
+ amount + dunning counters `period_index`/`retry_attempt` + `next_charge_at` +
`status`) and adds a settlement-retry ceiling column to `payments`. See
[schema-modules.md](../schema-modules.md).

## Lifecycle

```
execute()  ->charge()->customer()->paymentMethod()->recurEvery('P1M')
   → persist 'created' row
   → createIntent(setup_future_usage: off_session)   [charge period 0]
   → Succeeded  (saved PM/customer recorded; payment_subscriptions row anchored)
        │
        ├─ Payments::chargeSubscription($subUuid)  → off-session charge on saved PM
        │      success  → child 'succeeded' row (parent_id → anchor); period_index++,
        │                 retry_attempt reset, next_charge_at pushed one period
        │      decline  → child 'failed' row; status past_due, retry_attempt++
        │                 (dunning ladder) until the settlement ceiling → canceled
        │                 + PaymentBalanceSettlementExhausted
        │
        └─ next_charge_at passes, SettleDueSubscriptions runs → same off-session renewal
```

## Fluent example

```php
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Data\Money;

$pending = Payments::flow('subscription')
    ->charge(Money::of('49.00', 'USD'))       // the per-period amount
    ->customer($user->stripe_customer_id)     // REQUIRED for the off-session renewals
    ->paymentMethod($pmId)
    ->recurEvery('P1M')                        // ISO-8601 period → payment_subscriptions row
    ->for($user)
    ->execute();

// $pending->status() is Succeeded (first period charged; renewals scheduled).
```

> The **customer** matters: as with `deposit_balance`, Stripe rejects a bare
> `pm_...` + confirm + off_session without the owning customer. The saved
> customer reference is recorded on the anchor so renewals confirm against it.

## Renewing

Renew on demand:

```php
Payments::chargeSubscription($subscriptionUuid);   // $cause defaults to 'manual'
```

`chargeSubscription()` loads the `payment_subscriptions` row, charges the saved
off-session PM for the subscription amount, and persists the renewal as a normal
`payments` row parented to the anchor. The idempotency key is deterministic —
`sub:<uuid>:p<period>:r<retry>` — so a concurrent duplicate of the **same**
period+attempt collides on the unique index and no-ops (never double-charges),
while a genuine dunning retry (a distinct `retry_attempt`) re-attempts the card.

- **On success:** advance `period_index`, reset `retry_attempt`, push
  `next_charge_at` by one period, status `active`.
- **On a hard off-session decline** (`PaymentDeclinedException`): the renewal
  row is `Failed` and the **dunning ladder** advances — status `past_due`,
  `retry_attempt++` — until the settlement ceiling
  (`config('payments.settlement.max_attempts')`, default `6`) is hit, at which
  point the subscription is `canceled` and **`PaymentBalanceSettlementExhausted`**
  fires. The exception is rethrown so the caller/sweep observes the decline.

## Auto-renew on a schedule

```php
use Gulf\Payments\Jobs\SettleDueSubscriptions;

$schedule->job(new SettleDueSubscriptions)->hourly();
```

`SettleDueSubscriptions` calls `chargeSubscription($uuid, 'job')` for every
`active`/`past_due` subscription whose `next_charge_at` has passed. A hard
decline is swallowed by the sweep (the manager already recorded the failed
renewal and advanced dunning), so one decline never aborts the batch. The whole
sweep is a **no-op** when the `subscriptions` module is not installed. It is
auto-registered when `config('payments.schedule.auto_register')` is true and the
module is on — see [scheduling.md](../scheduling.md).

## Testing

```php
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Data\Money;

it('charges the first period and renews', function () {
    $fake = Payments::fake();

    $pending = Payments::flow('subscription')
        ->charge(Money::of('49.00', 'USD'))
        ->customer('cus_test')
        ->paymentMethod('pm_test')
        ->recurEvery('P1M')
        ->execute();

    $fake->assertInitiated('subscription');
    expect($pending->status()->value)->toBe('succeeded');
});
```
