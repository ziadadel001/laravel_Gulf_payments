# Recipe: marketplace split payments (first-class Connect)

> **Updated for v2.0.0 (Waves 4–5).** First-class marketplace / split-payment support
> now **ships for Stripe** — the `gatewayOptions` escape hatch this recipe originally
> described is **no longer needed**. Use the fluent charge-model verbs and the
> `Payments::connect()` money-movement ops below.

Stripe Connect has three split-payment shapes, and the package exposes each as a
**runtime builder verb** on the existing flows — no new flow classes, no hand-passed
gateway params. Pick the one that matches who should be **merchant-of-record**; see
[`docs/connect/choosing-a-charge-model.md`](../connect/choosing-a-charge-model.md) for
the full comparison.

## Destination charge — platform is merchant-of-record

The most common marketplace case (a same-charge destination split with an application
fee) is `->onBehalfOf()`:

```php
use Gulf\Payments\Data\Money;
use Gulf\Payments\Facades\Payments;

$pending = Payments::flow('pay_now')
    ->for($order)
    ->charge(Money::of('120.00', 'USD'))
    ->onBehalfOf(
        'acct_seller',                          // the connected account
        transferTo: Money::of('108.00', 'USD'), // routed to the seller (optional)
        fee: Money::of('12.00', 'USD'),         // your platform take (optional)
    )
    ->execute();
```

Emitted: `transfer_data[destination]` + `on_behalf_of` + `application_fee_amount`; the
`pi_` lives on the **platform**, Stripe moves the funds automatically. Refunds go
through the [refund-on-connect matrix](../connect/refunds-on-connect.md) — a
destination refund reverses the transfer with `->reverseTransfer()`.

## Direct charge — the seller is merchant-of-record

```php
Payments::flow('pay_now')
    ->for($order)
    ->charge(Money::of('120.00', 'USD'))
    ->directTo('acct_seller', Money::of('12.00', 'USD'))  // $12 platform fee
    ->execute();
```

The `pi_` is created **on the connected account** (`Stripe-Account` header +
`application_fee_amount`); the package persists `connected_account_id` so
capture / void / refund / retrieve replay the header. See
[`choosing-a-charge-model.md`](../connect/choosing-a-charge-model.md).

## Separate charges + transfers — full control

Tag a normal platform charge, then move the seller's cut explicitly:

```php
use Gulf\Payments\Data\TransferRequest;

$pending = Payments::flow('pay_now')
    ->for($order)
    ->charge(Money::of('120.00', 'USD'))
    ->transferGroup('order_9021')   // tag the charge
    ->execute();

// ...later / conditionally, move the seller's share:
Payments::connect()->transfer(new TransferRequest(
    amount: Money::of('108.00', 'USD'),
    currency: 'USD',
    destinationAccount: 'acct_seller',
    sourceTransaction: $pending->payment()->gatewayReference(), // the charge's ch_ (once captured)
    transferGroup: 'order_9021',
));
```

See [`docs/connect/money-movement.md`](../connect/money-movement.md) for transfers,
reversals, connected payouts, and application-fee refunds.

## Config marker (deploy-time capability check)

Marking a flow **connect-capable** makes `ConfigValidator` fail **on deploy** if the
driver disclaims the capability — a misconfigured marketplace flow never reaches a
customer:

```php
// config/payments.php
'flows' => [
    'marketplace_sale' => [
        'gateway'  => 'stripe',
        'strategy' => 'payment_intent',
        'connect'  => ['model' => 'destination'],  // requires Capability::DestinationCharge
    ],
],
```

The block is capability **metadata** only; the model is still chosen at runtime by the
verb.

## Legacy escape hatch (still works, no longer required)

Before Waves 4–5, the only path was passing Stripe-native fields through
`FlowContext::$gatewayOptions` in a custom strategy. That still works — `gatewayOptions`
merges losslessly into the PaymentIntent payload — but it is **no longer the
recommended approach** for Stripe: prefer the first-class verbs above, which also
persist the connect context, scope follow-up ops, and drive the refund-on-connect
matrix. Reserve `gatewayOptions` for genuinely gateway-specific fields with no
first-class verb.
