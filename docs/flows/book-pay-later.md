# Flow: `book_pay_later`

**Strategy:** `authorize_capture` (`Gulf\Payments\Flows\AuthorizeCaptureFlow`)
**Use it when:** you want to confirm a booking for free now and collect payment
later — a rental hold, a reservation, a "book now, pay at pickup" flow.

## What it does

Authorizes a hold (Stripe PaymentIntent `capture_method: manual`). The card is
authorized and funds are held, but **the customer is not charged** until you
capture. "Book for free" = an authorization hold. Stripe uncaptured
authorizations live ~7 days; your `expires_at` + the sweeper job enforces a
tighter product deadline by voiding.

## Config

```php
// config/payments.php → flows
'book_pay_later' => [
    'gateway' => 'stripe',
    'strategy' => 'authorize_capture',
    'params' => [
        'capture' => 'manual',
        'hold_for' => '24h',
        'on_expiry' => 'void',
    ],
],
```

Required capabilities: `Authorize`, `Capture`, `Void`.

## Lifecycle

```
execute()  ->hold()->expiresIn(hours: 24)
   → persist 'created' row (with expires_at), then authorize()
   → Authorized / RequiresCapture        (funds held, not charged)
        │
        ├─ Payments::capture($uuid)       → Succeeded   (PaymentCaptured, onCapture)
        │
        └─ expires_at passes, ExpireHeldPayments runs
                                          → Canceled    (PaymentCanceled, onExpiry)
```

## Fluent example

```php
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Models\Payment;

$pending = Payments::flow('book_pay_later')
    ->hold(Money::of('100.00', 'USD'))
    ->expiresIn(hours: 24)                          // drives auto-void
    ->paymentMethod($pmId)
    ->for($booking)
    ->onCapture(fn (Payment $p) => /* fulfil */)     // process-local sugar
    ->onExpiry(fn (Payment $p) => /* release */)     // process-local sugar
    ->execute();

if ($pending->requiresAction()) {
    return response()->json(['client_secret' => $pending->clientSecret()]);
}

// $pending->status() is Authorized or RequiresCapture.
```

## Capturing the hold

Capture is a **manager operation** — it calls the driver's `capture` primitive
and emits `PaymentCaptured` explicitly (so the `onCapture` sugar fires; the
automatic status map would emit `PaymentSucceeded`):

```php
// Full remaining authorized amount:
Payments::capture($uuid);

// Partial capture (Stripe releases the uncaptured remainder):
Payments::capture($uuid, Money::of('80.00', 'USD'));
```

## Auto-void on expiry

The scheduled `ExpireHeldPayments` job voids every `Authorized` /
`RequiresCapture` row whose `expires_at` is in the past — via
`PaymentManager::void()` → `Canceled` (fires `PaymentCanceled`). A hold captured
before the sweep is no longer in a holdable state and is skipped by the status
filter.

```php
use Gulf\Payments\Jobs\ExpireHeldPayments;

$schedule->job(new ExpireHeldPayments)->everyFiveMinutes();
```

You can also void explicitly at any time:

```php
Payments::void($uuid);
```

## Confirmation

The hold's authorized state is returned synchronously by `authorize()`. If the
card needs SCA first, `requiresAction()` is true and the terminal
`amount_capturable_updated` / `canceled` events arrive by webhook (or the
reconcile poll when `webhooks.enabled = false`).

## Testing

```php
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Data\Money;

it('holds then captures', function () {
    $fake = Payments::fake();

    $pending = Payments::flow('book_pay_later')
        ->hold(Money::of('100.00', 'USD'))
        ->expiresIn(hours: 24)
        ->paymentMethod('pm_test')
        ->execute();

    $fake->assertInitiated('book_pay_later');

    Payments::capture($pending->payment()->uuid());
    $fake->assertCaptured($pending->payment()->uuid());
});

it('holds then voids on expiry', function () {
    $fake = Payments::fake();

    $pending = Payments::flow('book_pay_later')
        ->hold(Money::of('100.00', 'USD'))
        ->paymentMethod('pm_test')
        ->execute();

    Payments::void($pending->payment()->uuid());
    $fake->assertVoided($pending->payment()->uuid());
});
```
