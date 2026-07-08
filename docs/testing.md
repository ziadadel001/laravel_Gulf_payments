# Testing

`Payments::fake()` is the app-facing testability lever. It swaps the container's
`PaymentManager` binding for a `FakePaymentManager` and returns it.

The fake is **not** a null object: it runs the *same* fluent builder, flow
strategies, state machine and transitioner as production — but against a
network-free `FakeGatewayDriver`. So a full flow executes end-to-end, persists a
real ledger row, advances its status, and fires the `on*` sugar. Assertions
therefore reflect real transitions, not just recorded intent.

```php
use Gulf\Payments\Facades\Payments;

$fake = Payments::fake();   // rebinds the manager; Payments::flow(...) now runs the fake
```

Because the fake keys on `PaymentManager::class`, both `Payments::` and the
singular `Payment::` facade re-resolve to it after `fake()`.

## Assertions

| Method                                     | Passes when …                                                    |
| ------------------------------------------ | ---------------------------------------------------------------- |
| `assertInitiated(?string $flow = null)`    | A payment was initiated (optionally on a specific flow name).    |
| `assertCaptured(?string $uuid = null)`     | A capture ran (optionally for a specific payment uuid).          |
| `assertVoided(?string $uuid = null)`       | A void ran.                                                      |
| `assertRefunded(?string $uuid = null)`     | A refund ran.                                                    |
| `assertBalanceSettled(?string $uuid = null)` | A `settleBalance()` ran.                                       |
| `assertNothingCharged()`                   | No initiation, capture or balance settle happened.              |

`recordedInitiations()` returns the raw recorded initiations for custom
assertions.

## A sample test

```php
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Data\Money;

it('holds a booking then captures it', function () {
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
```

## Programming the fake driver

Drive declines, next-actions or custom responses through the fake driver:

```php
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Exceptions\PaymentDeclinedException;

$fake = Payments::fake();

// Force a decline on the next createIntent:
$fake->driver()->program('createIntent', fn () => throw
    new PaymentDeclinedException('Your card was declined.', declineCode: 'card_declined'));

// Or return a canned GatewayResponse:
$fake->driver()->program('createIntent', new GatewayResponse(/* … */));
```

`program(string $primitive, GatewayResponse|callable $response)` overrides a
single primitive (`createIntent`, `authorize`, `capture`, `void`, `refund`,
`retrieve`). A callable is invoked per call; a `GatewayResponse` is returned
verbatim.

## Asserting nothing was charged

```php
it('does not charge when the cart is empty', function () {
    $fake = Payments::fake();

    // … app logic that should bail out before charging …

    $fake->assertNothingCharged();
});
```

## Notes

- No live network is used — the fake driver and `constructFrom` fixtures cover
  Stripe shapes; `Payments::fake()` covers app-facing flows.
- The `on*` builder closures are process-local, so a synchronous `pay_now`
  confirmation fires `onSucceeded` inside the same test; cross-request settles do
  not (assert against the fake's operation recorders and the persisted row
  instead).
