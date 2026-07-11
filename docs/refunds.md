# Refunds

`gulf/payments` has two refund surfaces:

1. **The legacy primitive** — `Payments::refund($uuid, ?Money $amount, ?string $reason)`.
   A byte-stable one-shot that accumulates the amount ledger and (when the
   `refunds` module is on) records a row. Kept unchanged for simple cases.
2. **The v2 sub-manager** — `Payments::refunds()`. The complete refund lifecycle:
   a fluent builder with row-first idempotency, refund reasons, refund-by-charge,
   listing, retrieve, and a tightened cancel — plus the Connect flags that stay
   dormant until the Connect edge ships.

Both write the **same** `payment_refunds` table and both leave the authoritative
`payments.amount_refunded` aggregate as the single source of truth — the
`PaymentTransitioner` is the only writer of that ledger.

> The refund **detail** columns (idempotency key, charge reference, failure
> reason, `canceled_at`, the `fr_`/`trr_` attributes, connected account) live in
> the opt-in `refunds` module. With the module **off**, the sub-manager still
> works against the gateway, but there is no per-refund row and no local listing —
> see [Module on vs off](#module-on-vs-off).

## Quick start

```php
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\RefundReason;
use Gulf\Payments\Facades\Payments;

// Full refund
Payments::refunds()->of($uuid)->fullAmount()->execute();

// Partial refund with a reason
Payments::refunds()->of($uuid)
    ->amount(Money::of('15.00', 'USD'))
    ->reason(RefundReason::RequestedByCustomer)
    ->execute();

// List a payment's refunds (always a Collection<Data\RefundDetail>)
$refunds = Payments::refunds()->list($uuid);

// Retrieve / cancel a single refund by its re_ id
$detail = Payments::refunds()->retrieve($refundReference);
Payments::refunds()->cancel($refundReference); // requires_action only
```

`execute()` returns a `PendingPayment`; `->status()` reflects the payment's
resolved status (`partially_refunded` / `refunded`) after the ledger move.

## The builder

`Payments::refunds()->of($uuid)` returns a `RefundBuilder`:

| Verb | Effect |
| --- | --- |
| `amount(Money $amount)` | Refund a specific (partial) amount. |
| `fullAmount()` | Refund the full remaining captured amount (the gateway computes it). |
| `reason(RefundReason $reason)` | `duplicate` / `fraudulent` / `requested_by_customer`. |
| `byCharge(string $chargeReference)` | Refund a specific `ch_` instead of the payment's default charge. |
| `metadata(array $metadata)` | Attach metadata to the gateway refund. |
| `idempotencyKey(string $key)` | Supply the key explicitly — a retry reuses it, a new refund omits it (see below). |
| `refundApplicationFee(?bool)` | **Connect (live):** also refund the platform application fee. **Tri-state** — unset lets the matrix default apply (`true` for direct/destination), an explicit `false` is respected. |
| `reverseTransfer(bool = true)` | **Connect (live):** select the **destination** row — reverse the auto-transfer (`reverse_transfer`). Not for direct charges. |
| `onConnectedAccount(string $acct)` | **Connect (live):** select the **direct** row — refund under a connected account (`Stripe-Account` header). |
| `execute(): PendingPayment` | **Terminal.** Persists the row-first row, calls the gateway, moves the ledger. |

The Connect verbs are **live** (v2.0.0 Wave 5): each selects a row of the
**refund-on-connect matrix**, which deterministically derives the exact Stripe params
(`stripe_account` / `reverse_transfer` / `refund_application_fee`). A **direct** charge
whose `connected_account_id` was persisted at charge time replays the header
automatically with no verb. See
[`connect/refunds-on-connect.md`](connect/refunds-on-connect.md) for the full matrix,
the tri-state default, and why a destination refund **requires** an explicit
`->reverseTransfer()`.

## Row-first uuid7 idempotency

When the `refunds` module is on, the builder **persists a `payment_refunds` row
before the gateway call**, stamped with a `uuid7` idempotency key (already
tenant-namespaced). It then forwards that key to the gateway and stamps the
returned `re_` onto the **same** row.

This is what fixes the v1 same-amount-partial limitation:

- **A retry** of the same intended refund passes the **same** `idempotencyKey`.
  The manager finds the existing row; if it already carries its `re_`, the retry
  short-circuits — no second gateway call, no second ledger move. If the first
  attempt was interrupted before the `re_` was stamped, the retry forwards the
  same key and the gateway dedupes it.
- **A genuinely new second refund** simply omits `idempotencyKey` (or passes a
  new one). A fresh `uuid7` is minted → a new row → a new key → the gateway never
  dedupes it against the first. Two identical partial refunds now both land.

> **Local-ledger retry idempotency requires the `refunds` module to be ON.** The
> row-first short-circuit (no second gateway call, **no second ledger move**) is
> what the persisted `payment_refunds` row provides. With the module **off**
> there is no local row, so a retry is only **gateway-idempotent** — Stripe
> dedupes the forwarded key, so the *gateway* refund is not duplicated, but the
> `amount_refunded` ledger has no row-first guard and the manager cannot
> short-circuit. The "safe to call repeatedly, charges the ledger once" example
> below therefore holds **only with the module ON**.

```php
// Retry — safe to call repeatedly; charges the ledger once (module ON only).
Payments::refunds()->of($uuid)->amount(Money::of('20.00','USD'))->idempotencyKey('rf-42')->execute();
Payments::refunds()->of($uuid)->amount(Money::of('20.00','USD'))->idempotencyKey('rf-42')->execute();

// Two DISTINCT refunds of the same amount — both apply.
Payments::refunds()->of($uuid)->amount(Money::of('10.00','USD'))->execute();
Payments::refunds()->of($uuid)->amount(Money::of('10.00','USD'))->execute();
```

## Reasons & status

`Enums\RefundReason` carries the three Stripe user-supplied reasons —
`Duplicate`, `Fraudulent`, `RequestedByCustomer`. (Stripe's internal
`expired_uncaptured_charge` is inbound-only and never sent.)

`Enums\RefundStatus` — `Pending`, `RequiresAction`, `Succeeded`, `Failed`,
`Canceled` — has `countsAgainstCharge()`: `true` for
pending/requires_action/succeeded, `false` for failed/canceled. That predicate
drives the ledger: a refund only moves `amount_refunded` **up** while it counts,
and a refund that **stops** counting (fails or cancels) triggers the reversal.

## Cancel (requires_action only)

Stripe rejects canceling a *pending* refund, so `cancel()` is tightened to a
**`requires_action`** refund only. Any other status raises a clear
`Exceptions\RefundException` instead of forwarding a doomed call:

```php
Payments::refunds()->cancel($refundReference); // OK only if requires_action
```

On a successful cancel the **reversal recompute** runs: the parent payment's
`amount_refunded` is decremented by this refund's amount —
`max(0, amount_refunded − thisRefund.amount)` — applied **only** through the
transitioner, which re-resolves the payment status. The decrement is
double-gated: the row must be moving **from** a `countsAgainstCharge` status
**to** canceled/failed, so a redelivered cancel/fail can never double-decrement.

This reversal is the one **breaking** change in v2.0.0: the state machine gains
three edges (`partially_refunded → succeeded`, `refunded → partially_refunded`,
`refunded → succeeded`) so a fully-reversed refund can return the payment to
`succeeded`. These edges are traversed **only** by the reversal recompute, never
by a driver-mapped status. Reversal accounting requires the `refunds` module to
be **on**; with it off the ledger stays accumulate-only (v1 behavior).

## Listing

`Payments::refunds()->list($uuid)` **always** returns a
`Collection<Data\RefundDetail>` — one shape, no union to branch on:

- module **on** → hydrated from local `payment_refunds` rows (**zero** gateway
  calls);
- module **off** → fetched from the gateway's `listRefunds()`.

## Degrade-to-primitive

If the resolved driver does **not** implement
`Contracts\SupportsRefundManagement` (or does not support
`Capability::RefundManagement`), `execute()` transparently degrades to the frozen
`Payments::refund()` primitive. The refund still happens and still records a row
via `RefundSync`; you lose only the row-first idempotency (so the legacy
same-amount-partial limitation applies on that path — see
[known limitations](known-limitations.md)).

## Webhooks & events

- `refund.created` / `refund.updated` / `refund.failed` (plus
  `charge.refund.updated`) are consumed via a claimed-slot side branch that
  routes to `Services\RefundSync::syncLifecycle` and **never** touches the
  transitioner status apply — so the `§5.4` guarantees (claim-first dedupe,
  202-no-consume, events-after-commit) are preserved. `charge.refunded` remains
  the absolute-amount ledger authority.
- Events (all after-commit): `Events\RefundCreated` (unchanged), and the new
  `Events\RefundSucceeded` / `Events\RefundFailed` / `Events\RefundCanceled`,
  each carrying the `Models\PaymentRefund`. There is no generic `RefundUpdated`.
  Payment-level `PaymentRefunded` / `PaymentPartiallyRefunded` still fire from the
  transitioner for the parent ledger.

## Module on vs off

| | module **on** (`schema.refunds` + table) | module **off** (default) |
| --- | --- | --- |
| Per-refund row | ✅ persisted row-first, stamped with `re_` | ❌ none |
| Idempotency | ✅ row-first uuid7 — **local-ledger retry-safe** (manager short-circuits, ledger moves once) | key forwarded, **gateway-idempotent only** (Stripe dedupes; no local row, no ledger short-circuit) |
| `list()` | local-first (zero gateway calls) | gateway `listRefunds()` |
| Reversal on cancel/fail | ✅ ledger decrement recompute | accumulate-only (documented) |
| Ledger UP on refund | ✅ (transitioner) | ✅ (transitioner) |

Enable it:

```bash
php artisan payments:install --with=refunds
```

```env
PAYMENTS_SCHEMA_REFUNDS=true
```

then `php artisan migrate`. An already-installed v1 `payment_refunds` table
upgrades in place — the v2 columns are additive, nullable, and
`Schema::hasColumn`-guarded on every read.

## Stripe mapping

`createRefund` → `refunds->create`, `retrieveRefund` → `refunds->retrieve`,
`cancelRefund` → `refunds->cancel`, `listRefunds` → `refunds->all`. The row-first
`uuid7` is forwarded as the Stripe `idempotency_key`. Direct-charge refunds pass
`stripe_account` (dormant this release; reachable via `->onConnectedAccount()`).
