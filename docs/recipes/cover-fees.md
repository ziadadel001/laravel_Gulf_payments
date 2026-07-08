# Recipe: "cover the fees" (donations)

Many donation flows offer the donor a checkbox: *"add 3% so 100% of my gift
reaches you."* This is deliberately **not** package logic — gateway fee
formulas vary by region, card network, and pricing plan (Stripe's own
`2.9% + $0.30` is itself a simplification that changes per country/currency),
and baking one into the package would be a permanent maintenance trap that
silently drifts out of date. The math belongs in your app, where you control
it.

## The formula

To have the DONOR effectively pay the processor's cut so the charity nets
exactly `$want`, solve for the gross charge `$gross` such that
`gross - (gross * rate + fixed) = want`:

```php
function grossUpForFees(float $want, float $rate = 0.029, float $fixedCents = 30): int
{
    // amounts in minor units (cents) throughout
    $wantMinor = (int) round($want * 100);

    $grossMinor = (int) ceil(($wantMinor + $fixedCents) / (1 - $rate));

    return $grossMinor;
}
```

## Wiring it into the builder

The builder takes a `Money` amount — compute the gross amount in your
controller/action and hand it in as-is; nothing here needs a new builder verb:

```php
use Gulf\Payments\Data\Money;
use Gulf\Payments\Facades\Payments;

$wantMinor = 2500; // donor intends the charity to net $25.00
$coverFees = $request->boolean('cover_fees');

$chargeMinor = $coverFees ? grossUpForFees($wantMinor) : $wantMinor;

$pending = Payments::flow('donation')
    ->charge(Money::ofMinor($chargeMinor, 'USD'))
    ->metadata(['donor_intended_minor' => $wantMinor, 'covered_fees' => $coverFees])
    ->execute();
```

Record `donor_intended_minor` in `metadata` (or a `payment_line_items` row if
the `line_items` module is enabled) so your receipts can show both the
donor's intended amount and what was actually charged.

## Keep the rate configurable in YOUR app, not the package

Since the rate varies by card network/region/negotiated pricing, keep it in
your own config (`config('donations.fee_rate')`) rather than hard-coding it —
that config lives entirely outside `gulf/payments` and can change without a
package release.
