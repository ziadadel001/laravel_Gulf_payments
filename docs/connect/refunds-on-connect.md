# Connect — refunds on connect (the one authority)

> v2.0.0 **Wave 5** (Edge 2c, the cross-edge finale). This page is the **single
> authority** for how a refund behaves on each Stripe Connect charge model. It is
> the counterpart of [`choosing-a-charge-model.md`](choosing-a-charge-model.md)
> (which covers how the original **charge** is created) and of
> [`money-movement.md`](money-movement.md) (transfers / payouts / application-fee
> refunds).

A refund on Connect is **not** one thing — where the money comes back from, whether
the platform fee is returned, and whether a transfer is clawed back all depend on
**which charge model created the original payment**. The package resolves this
**deterministically** in `RefundManager::resolveRefundOnConnect()` and derives the
exact Stripe params; you select the row with **builder verbs**, never by hand-passing
gateway options.

```php
use Gulf\Payments\Facades\Payments;

Payments::refunds()->of($paymentUuid)
    ->fullAmount()                 // or ->amount(Money::of(...))
    // ...one of the connect verbs below (or none for a plain platform refund)...
    ->execute();
```

## The matrix

| | **Direct** | **Destination** | **Separate / plain platform** |
| --- | --- | --- | --- |
| **How the charge was made** | `->directTo()` | `->onBehalfOf()` | `->transferGroup()` or no connect verb |
| **Merchant-of-record** | the **seller** | the **platform** | the **platform** |
| **Where the `pi_` lives** | ON the connected account | on the **platform** | on the **platform** |
| **Persisted `connected_account_id`** | **set** (`acct_…`) | **null** | **null** |
| **Refund verb that selects it** | `->onConnectedAccount($acct)` — or automatic from the persisted `connected_account_id` | `->reverseTransfer()` (**required** — see below) | none |
| **`stripe_account` header** | **yes** (`acct_…`) | no | no |
| **`refund_application_fee`** | **default `true`** (tri-state — see below) | **default `true`** | default `false` |
| **`reverse_transfer`** | no (no transfer exists) | **`true`** | no |
| **How a transfer is clawed back** | n/a (funds are the seller's) | Stripe reverses the auto-transfer via `reverse_transfer` | `Payments::connect()->reverseTransfer($tr)` — **NOT** a refund param |

`Direct` **wins over** `Destination` when both signals are present: a direct-charge
account has no platform transfer to reverse, so the header path takes precedence.

## Direct — refund on the connected account

The `pi_` lives on the seller's account, so the refund must be issued **with the
`Stripe-Account` header**. When the original charge was created with `->directTo()`,
the package persisted `connected_account_id`, and a plain
`Payments::refunds()->of($uuid)->execute()` **replays the header automatically**:

```php
Payments::refunds()->of($uuid)->fullAmount()->execute();
// stripe_account = acct_seller, refund_application_fee = true
```

If the row does **not** carry the account (you are refunding a charge the package
did not create the row for, or the column is not present), pin it explicitly:

```php
Payments::refunds()->of($uuid)->fullAmount()->onConnectedAccount('acct_seller')->execute();
```

The resolved account is also **stamped onto the refund row's `connected_account_id`**,
so `Payments::refunds()->retrieve($re)` / `->cancel($re)` replay the same header.

## Destination — reverse the auto-transfer

A destination charge's `pi_` is on the **platform**, so the persisted
`connected_account_id` is **null** — there is nothing to auto-detect. To claw the
funds back from the seller you **must** ask for it explicitly with
`->reverseTransfer()`; that selects the destination row (`reverse_transfer=true` +
`refund_application_fee=true` on the **platform**, **no header**):

```php
Payments::refunds()->of($uuid)->fullAmount()->reverseTransfer()->execute();
// reverse_transfer = true, refund_application_fee = true, NO stripe_account header
```

> **Pin:** because the destination row is `connected_account_id`-null, a **destination
> refund requires an explicit `->reverseTransfer()`**. Without it you get a plain
> platform refund that returns the customer's money but leaves the funds already
> transferred to the seller — the platform eats the difference. This is deliberate
> (a refund that does *not* reverse the transfer is a legitimate choice), so the
> package never guesses.

## Separate / plain platform — the transfer is clawed back separately

A separate-charges-and-transfers charge (`->transferGroup()`) — or any plain platform
charge — is refunded as an **ordinary platform refund** (no header, no
`reverse_transfer`, `refund_application_fee` defaults **false**):

```php
Payments::refunds()->of($uuid)->fullAmount()->execute();
```

Clawing back the **separate transfer** is a **money-movement op**, never a refund
param:

```php
Payments::connect()->reverseTransfer($transferReference, Money::of('20.00', 'USD')); // or full
```

> **Rule:** `->reverseTransfer()` on the **refund builder** is the *destination-charge*
> `reverse_transfer` param. Reversing a **separate** transfer is
> `Payments::connect()->reverseTransfer($tr)` — a different operation on a different
> object. Do not confuse the two.

## Tri-state `refundApplicationFee`

`->refundApplicationFee()` is **tri-state**:

- **Unset** → the matrix default applies (`true` for direct/destination, `false` for
  separate/platform).
- **Explicit `->refundApplicationFee(false)`** → **respected on every row**. Keeping
  the platform fee on a **customer-fault** refund is a legitimate policy (and it is
  Stripe's own API default), so the matrix **never** silently overrides it back to
  `true`.
- **Explicit `->refundApplicationFee(true)`** → stays `true`.

```php
// Direct refund that KEEPS the platform fee (customer-fault; you still did the work):
Payments::refunds()->of($uuid)->fullAmount()
    ->onConnectedAccount('acct_seller')
    ->refundApplicationFee(false)
    ->execute();
// stripe_account = acct_seller, refund_application_fee = false
```

## `fr_` / `trr_` are 1:1 refund-row attributes

When a refund also refunds the application fee and/or reverses a transfer, Stripe
returns the child objects **on the refund itself**:

- `application_fee_refund` → the `fr_…` id, and
- `transfer_reversal` (or `source_transfer_reversal`) → the `trr_…` id.

`RefundManager::stampRow()` writes each as a **1:1 attribute on the `payment_refunds`
row** (the guarded `application_fee_refund` / `transfer_reversal` columns) — they are
**not** mirrored into `payment_fees` / `payment_transfers`. Edge 2 is the **single
owner** of `payment_fees.refunded_amount` and the `ApplicationFeeRefunded` event, and
that ledger is driven **only** by the explicit
`Payments::connect()->refundApplicationFee($feeRef)` op — an auto `fr_` produced as a
side-effect of a refund is recorded as the refund-row attribute above, so there is
**no double-bookkeeping**. (Reconciling those auto side-effects into the fees/transfers
tables is a documented v2.1 observability follow-up.)

## What never changes

- The **frozen** `GatewayDriver` + `PaymentManager::refund()` + the Stripe primitives
  stay byte-identical — the matrix lives entirely in the enriched
  `Payments::refunds()` sub-manager.
- The ratified params above are fixed; only the **tri-state default/override** of
  `refund_application_fee` is a policy knob.
