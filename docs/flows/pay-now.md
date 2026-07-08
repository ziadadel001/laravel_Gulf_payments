# Flow: `pay_now`

**Strategy:** `payment_intent` (`Gulf\Payments\Flows\PaymentIntentFlow`)
**Use it when:** you want to collect payment immediately — a checkout, a
one-off charge, a paid signup.

## What it does

Creates a Stripe PaymentIntent and confirms it. The customer is charged now.

The `params.confirmation` knob selects the sub-mode (it is one flow, not two):

| `confirmation` | Behaviour                                                                                       |
| -------------- | ----------------------------------------------------------------------------------------------- |
| `automatic` (default) | Create **and** confirm together. Inline settlement → synchronous `Succeeded`; otherwise a `RequiresAction`/`Processing` state to finish client-side. |
| `manual` / `webhook` / `poll` | Create the intent and return the `client_secret`; the terminal state arrives later via a webhook or the reconcile poll. |

## Config

```php
// config/payments.php → flows
'pay_now' => [
    'gateway' => 'stripe',
    'strategy' => 'payment_intent',
    'params' => [
        'capture' => 'automatic',       // automatic capture
        'confirmation' => 'automatic',  // automatic | manual | webhook | poll
        'sca' => 'required',
    ],
],
```

Required capabilities: `CreateIntent`.

## Lifecycle

```
execute()                    → persist 'created' row, then createIntent()
  ├─ card settled inline      → Succeeded            (PaymentSucceeded)
  ├─ SCA / next action needed → RequiresAction       (PaymentRequiresAction)
  │      client confirms      → Processing → Succeeded (via webhook / poll)
  └─ declined                 → Failed               (PaymentFailed)
```

The `created` ledger row is written **before** the gateway call so a racing
webhook can match it.

## Fluent example

```php
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Data\Money;

$pending = Payments::flow('pay_now')
    ->charge(Money::of('49.00', 'USD'))
    ->customer($user->stripe_customer_id)   // optional
    ->paymentMethod($request->input('pm'))  // pm_...
    ->metadata(['order_id' => $order->id])
    ->for($order)
    ->onSucceeded(fn ($p) => /* synchronous fulfilment */)
    ->execute();

if ($pending->requiresAction()) {
    return response()->json([
        'client_secret' => $pending->clientSecret(),
        'redirect_url'  => $pending->redirectUrl(),
    ]);
}

// $pending->status() is Succeeded (automatic + inline settlement).
```

## Confirmation: webhook vs poll

- **Webhook** (default, `webhooks.enabled = true`): `payment_intent.succeeded`
  arrives at `POST /payments/webhook/stripe` and advances the row to `Succeeded`.
- **Poll** (`webhooks.enabled = false`, or `params.confirmation = 'poll'`):
  `ReconcilePendingPayments` polls `retrieve()` for rows stuck in an early state
  past `idempotency.reuse_window` and applies the authoritative status.

## Testing

```php
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Data\Money;

it('charges immediately', function () {
    $fake = Payments::fake();

    $pending = Payments::flow('pay_now')
        ->charge(Money::of('49.00', 'USD'))
        ->paymentMethod('pm_test')
        ->execute();

    $fake->assertInitiated('pay_now');
    expect($pending->status()->value)->toBe('succeeded');
});
```

Program a decline or next-action on the fake driver:

```php
use Gulf\Payments\Exceptions\PaymentDeclinedException;

Payments::fake()->driver()->program('createIntent', fn () => throw
    new PaymentDeclinedException('Your card was declined.', declineCode: 'card_declined'));
```
