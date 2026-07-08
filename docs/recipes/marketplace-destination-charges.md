# Recipe: marketplace destination charges via `gatewayOptions()`

A first-class `Capability::Transfer` / `SupportsTransfers` surface is
explicitly **deferred** (see `FABLE_ROADMAP.md`'s Deferred section) until a
second gateway exists to prove the abstraction is not Stripe-Connect-shaped.
But the single most common marketplace case — **same-charge destination
split with an application fee** — already works TODAY through the existing,
documented `gatewayOptions` escape hatch on `FlowContext`, because
`StripeGateway::createIntent()` merges `$ctx->gatewayOptions` directly into
the PaymentIntent create payload (`array_filter([...] + $ctx->gatewayOptions,
...)`).

## The recipe

Stripe's destination-charge shape is `transfer_data.destination` +
`application_fee_amount` on the PaymentIntent. Nothing in the package needs
to change — pass them straight through:

```php
use Gulf\Payments\Data\Money;
use Gulf\Payments\Facades\Payments;

$sale = Money::of('120.00', 'USD');
$platformFee = Money::of('12.00', 'USD'); // your take, computed in YOUR app

$pending = Payments::flow('pay_now')
    ->for($order)
    ->charge($sale)
    ->metadata(['seller_id' => $seller->id])
    ->execute();
```

> The builder does not currently expose a `->gatewayOptions()` verb — until
> it does, reach the same effect via a custom flow/strategy, or a thin
> subclass of the shipped `PaymentIntentFlow` that overlays
> `transfer_data`/`application_fee_amount` onto the context before calling
> `createIntent()`. Both approaches are stock, config-selected `'strategy' =>
> YourFlow::class` — no core changes.

```php
final class DestinationChargeFlow extends \Gulf\Payments\Flows\PaymentIntentFlow
{
    public static function name(): string
    {
        return 'destination_charge';
    }

    public function initiate(\Gulf\Payments\Data\FlowContext $ctx, \Gulf\Payments\Contracts\GatewayDriver $driver): \Gulf\Payments\Data\FlowResult
    {
        $seller = $ctx->metadata['seller_stripe_account'] ?? null;
        $feeMinor = $ctx->metadata['platform_fee_minor'] ?? null;

        if (is_string($seller) && is_int($feeMinor)) {
            $ctx = new \Gulf\Payments\Data\FlowContext(
                amount: $ctx->amount,
                idempotencyKey: $ctx->idempotencyKey,
                params: $ctx->params,
                customer: $ctx->customer,
                paymentMethod: $ctx->paymentMethod,
                returnUrl: $ctx->returnUrl,
                cancelUrl: $ctx->cancelUrl,
                tenantId: $ctx->tenantId,
                metadata: $ctx->metadata,
                gatewayOptions: $ctx->gatewayOptions + [
                    'transfer_data' => ['destination' => $seller],
                    'application_fee_amount' => $feeMinor,
                ],
            );
        }

        return parent::initiate($ctx, $driver);
    }
}
```

Register it exactly like any other flow — a config block naming the
strategy:

```php
// config/payments.php
'flows' => [
    'marketplace_sale' => [
        'gateway' => 'stripe',
        'strategy' => 'destination_charge',
        'params' => ['capture' => 'automatic', 'confirmation' => 'automatic'],
    ],
],
```

```php
$this->app->make(\Gulf\Payments\PaymentManager::class)
    ->registerFlow('destination_charge', DestinationChargeFlow::class);
```

## Why this is the right boundary

- `transfer_data`/`application_fee_amount` are Stripe-native fields — they
  ride through `gatewayOptions` losslessly, exactly the documented,
  unportable escape hatch (`FlowContext::$gatewayOptions`) is for.
- Refunds, disputes, and the state machine are completely unaffected — a
  destination charge is still just a PaymentIntent from the package's point
  of view.
- When a second gateway with a genuinely different split-payment model
  ships, the first-class `Capability::Transfer` surface can be designed
  against real evidence instead of guessing from Stripe Connect alone.
