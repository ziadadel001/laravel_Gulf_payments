# The `save_card` flow (SetupIntent)

v2.0.0 Wave 2 adds a **`save_card`** flow: tokenize a payment method against a
customer for later off‑session use, with **zero money movement**, via a Stripe
**SetupIntent**. It requires the `SetupIntent` capability (and, for the default
`usage=off_session`, `OffSession`), and the `Contracts\SupportsSetupIntents` driver
side‑interface — the frozen `GatewayDriver` contract is untouched.

## Using it

```php
// Sugar over Payments::flow('save_card') — resolves the owner's cus_ via
// createOrGet, or accepts a bare cus_ reference.
$pending = Payments::customers()->saveCard($user, [
    'return_url' => 'https://app.test/cards/return',
    // 'payment_method' => 'pm_…',   // optional: confirm a specific PM now
    // 'currency' => 'USD',          // the ledger row's currency (row amount is 0)
    // 'metadata' => [...],
    // 'idempotency_key' => '…',
]);

$pending->status();            // Created / RequiresAction / Processing / Succeeded
$pending->gatewayReference();  // the seti_…
```

## What happens

1. The manager persists a **normal ledger row BEFORE the gateway call** (SPEC §5.4):
   `amount = 0`, `flow = 'save_card'`, `customer_reference = cus_…`, stamped with
   `gateway_reference = seti_…` after the SetupIntent is created.
2. `initiate()` calls the driver's `createSetupIntent()` and normalizes the
   status/next‑action through the **same `RedirectAction` path** as a PaymentIntent
   (a client‑confirm `client_secret`, or a redirect `redirect_to_url`).
3. The row traverses **only pre‑existing state‑machine edges** —
   `Created → RequiresAction / Processing / Failed → Succeeded`. It is **not** a
   state‑machine change and **not** a MAJOR flag. `amount_captured` stays `0` the
   whole way.
4. On `setup_intent.succeeded` (the **mainline** webhook — the `seti_`‑keyed row is
   matched by `findByReference(seti_)`, exactly like a `payment_intent.*`), the flow
   **harvests** the `pm_` onto the row's `saved_payment_method` (feeding
   `recurring` / `deposit_balance` off‑session charges).

## `CardSaved`, not `PaymentSucceeded`

A `save_card` row reaching `Succeeded` means **"card saved", not "money charged"**
(the row is amount 0). The transitioner fires the **distinct `Events\CardSaved`**
(carrying the ledger row + harvested `saved_payment_method`) **instead of**
`PaymentSucceeded`, so an `->onSucceeded` / global `PaymentSucceeded` money‑charge
listener is never conflated with a zero‑amount card vaulting.

Relatedly, `Concerns\HasPayments::isPaid()` and `totalPaid()` **exclude
`flow='save_card'` rows** — a succeeded $0 save‑card row must never read as paid.
(Additive‑safe: a v1 install has no such rows, so behavior is byte‑identical.)

## Vault writeback is identity‑first

The saved `pm_` vault row is written **identity‑first**: the save path (a **money
path**) records the `pm_` against its `(gateway, gateway_reference, tenant_id)`
identity **without a blocking gateway round‑trip for display metadata**. Its card
display columns (`brand` / `last4` / `exp_month` / `exp_year` / `fingerprint`) are
populated **moments later** — by the `payment_method.attached` webhook (so keep
webhooks configured), or synchronously by any `customers()` `attach` / `list` /
`retrieve` op that carries the expanded card hash. So a freshly saved card may show
its identity before its brand/last4; that is expected and self‑heals on the next
webhook or `customers()->paymentMethods()` read.

## Do not `->for()` an Order with `save_card`

A `save_card` row is meant to attach to a **customer/owner**, never to a billable
subject (an `Order`). `SaveCardFlow` **logs a warning** (soft guard, no hard block)
when a just‑persisted `save_card` row carries a subject that already has monetary
(non‑save_card, captured) siblings. Use `saveCard($user, …)`; do not thread a
save‑card through `->for($order)`.

## Frontend (`confirm.js` setup branch)

The shipped `confirm.js` polling helper is gateway‑agnostic. Mark a save‑card
confirmation element with **`data-mode="setup"`** on `<x-payments::confirm>`:

```blade
<x-payments::confirm :uuid="$payment->uuid()" data-mode="setup" />
```

`autoBind()` surfaces the mode on the requires‑action `CustomEvent`
(`detail.mode`) and, for setup mode, dispatches a **distinct `payments:requires-setup`
event** so your app confirms the `seti_…_secret` with
**`stripe.confirmCardSetup(client_secret)`** — **not** `confirmCardPayment` (which is
for a charge). A normal charge element (no `data-mode`, or `data-mode="payment"`)
keeps dispatching `payments:requires-action` and is byte‑identical to before.
