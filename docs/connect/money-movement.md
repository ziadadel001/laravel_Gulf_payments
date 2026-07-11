# Connect — money movement (transfers, payouts, application-fee refunds)

> v2.0.0 **Wave 5** (Edge 2c). The `Payments::connect()` orchestration ops that move
> money once accounts exist ([`onboarding.md`](onboarding.md)) and charges are made
> ([`choosing-a-charge-model.md`](choosing-a-charge-model.md)). Refunding a connected
> charge is its own authority — [`refunds-on-connect.md`](refunds-on-connect.md).

Every op below routes writes through a **sole-writer** service so the API path and
the `transfer.*` / `payout.*` **`/connect` webhook** path converge on identical rows
and after-commit events. Each returns a final `Data` DTO / `Collection` — the lossless
gateway envelope never leaks — and is gated on the matching side-interface +
`Capability` (`Transfers` / `Payouts`), throwing `UnsupportedCapability` on a driver
that lacks it.

## Transfers (platform → connected account)

Used for the **separate charges + transfers** model: create a charge on the platform
(`->transferGroup('order_9021')`), then move the seller's cut with a transfer that
references the charge's `ch_` as its `source_transaction` and the same
`transfer_group`.

```php
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\TransferRequest;
use Gulf\Payments\Data\TransferQuery;
use Gulf\Payments\Facades\Payments;

$transfer = Payments::connect()->transfer(new TransferRequest(
    amount: Money::of('90.00', 'USD'),
    currency: 'USD',
    destinationAccount: 'acct_seller',      // REQUIRED, non-empty (see the guard below)
    sourceTransaction: 'ch_from_the_charge',
    transferGroup: 'order_9021',
));

// Reverse fully or partially (claws funds back to the platform).
Payments::connect()->reverseTransfer($transfer->reference, Money::of('30.00', 'USD'));
Payments::connect()->reverseTransfer($transfer->reference); // full remaining

$transfer = Payments::connect()->retrieveTransfer($transfer->reference);      // pure gateway read
$all      = Payments::connect()->listTransfers(new TransferQuery(transferGroup: 'order_9021')); // local-first
```

Writes route through **`Services\TransferSync`** (sole writer of `payment_transfers`).
`TransferCreated` fires on a genuine insert; **`TransferReversed` fires on each
genuine reversal increase, carrying the per-transition DELTA** (a partial-then-full
reversal fires twice; a redelivery does not refire).

**Monotonic `amount_reversed` floor.** Stripe transfers carry **no** natural monotonic
cursor, so the stored `amount_reversed` is treated as a **high-water mark**: an
out-of-order `transfer.updated` (a stale redelivery carrying a *lower*
`amount_reversed`) can neither regress the stored total, flip a fully-`reversed` row
back to `partially_reversed`, nor fire a spurious `TransferReversed`. On a partial
table lacking the `amount_reversed` column the reversal event is skipped rather than
fired with a double-counting cumulative.

## Connected payouts (connected balance → seller's bank)

A payout acts **on** a connected account, so it carries the `acct_…` reference and
rides the `Stripe-Account` header on the platform key.

```php
use Gulf\Payments\Data\PayoutQuery;

$payout = Payments::connect()->createPayout('acct_seller', Money::of('90.00', 'USD'));
$list   = Payments::connect()->listPayouts('acct_seller', new PayoutQuery);
$one    = Payments::connect()->retrievePayout('acct_seller', 'po_123');
```

Writes route through **`Services\PayoutSync`** (sole writer of `payment_payouts`),
which stamps the `connected_account_id` so a connected payout is distinguishable from
a platform payout; `PayoutReceived` fires on a genuine insert.

### Empty-account guard (money-safety)

`createPayout()`, `listPayouts()`, and `retrievePayout()` **reject an empty (or
whitespace-only) account reference** with `InvalidArgumentException` at the manager
boundary — for **every** driver. This is a deliberate money-safety guard: Stripe's
per-request options only emit the `Stripe-Account` header when the account is
non-empty, so `createPayout('', $amount)` would otherwise **silently create a
PLATFORM payout** — real money to the wrong bank account. `transfer()` likewise
rejects an empty `TransferRequest::destinationAccount`.

### Payout retry hazard (no idempotency key in v2.0.0)

`createPayout()` in v2.0.0 sends **no idempotency key**. Stripe payout creation is
**not** idempotent by default, so a **client-side retry** of a request whose response
you did not observe (a timeout, a dropped connection) can create a **second payout**.
Mitigations until an optional caller key lands in **v2.1**:

- Do not blindly retry a `createPayout()` that timed out — first `listPayouts()` /
  `retrievePayout()` and reconcile against what actually exists.
- Prefer letting Stripe's **automatic** payout schedule move funds where you can; use
  manual `createPayout()` only when you must control timing.

An **optional caller-supplied idempotency key** for `createPayout()` is planned for
v2.1; the empty-account guard above already ships in v2.0.0.

## Application-fee refunds (Edge 2 single owner)

Refunding a platform **application fee** (`fee_…`) is a platform-scoped op (no header).
Edge 2 is the **single owner** of `payment_fees.refunded_amount` and the
`ApplicationFeeRefunded` event:

```php
$refund = Payments::connect()->refundApplicationFee('fee_123', Money::of('10.00', 'USD')); // or full
// -> Data\ApplicationFeeRefund { reference: fr_…, applicationFee: fee_123, amount }
```

`Services\PayoutSync::recordApplicationFeeRefund()` upserts the
`fee_type='application_fee'` row and accumulates `refunded_amount` (capped at the fee
amount), then fires `ApplicationFeeRefunded` after commit. This is distinct from the
`fr_` a **refund** produces as a side-effect (that is stored as a 1:1 attribute on the
refund row — see [`refunds-on-connect.md`](refunds-on-connect.md)), so there is no
double-bookkeeping.

## Modules

These ops persist only when the matching opt-in module is installed
(`payments:install --with=transfers,payouts,fees` or `--full`). With a module **off**
the op still returns a populated DTO from the live gateway response — it just does not
write a local mirror row or fire its event.

| Op | Module | Table |
| --- | --- | --- |
| transfers | `transfers` | `payment_transfers` |
| connected payouts | `payouts` | `payment_payouts` |
| application-fee refunds | `fees` (pulls `payouts`) | `payment_fees` |
