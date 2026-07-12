# Schema modules

The package runs on **two base tables** — `payments` (the ledger) and
`payment_webhook_events` (dedupe + audit). Everything else is an **opt-in
universal-schema module**: a migration you publish only when a feature needs it.
With every module off (the default) the package makes **zero extra queries**.

Each module is **dual-gated**: its `config('payments.schema.<key>')` flag **and**
the table actually existing (`SchemaFeatures` memoizes `Schema::hasTable`). So a
flag with no migration is a silent no-op, never a fatal — and a published table
whose flag is off is simply ignored.

## The twelve modules

| Module | Table(s) it creates | Flag (`PAYMENTS_SCHEMA_*`) | Needed for |
| --- | --- | --- | --- |
| `customers` | `payment_customers` | `CUSTOMERS` | `Payments::customers()`, `Concerns\HasGatewayCustomer` — maps a local owner (User/Team) to its per-gateway/per-tenant customer identity (Stripe `cus_`). |
| `vault` | `payment_methods` | `VAULT` | The saved-card vault (`save_card`, `Payments::customers()->saveCard()`, `Concerns\HasPaymentMethods`) — tokenized card/wallet entries belonging to a customer. |
| `refunds` | `payment_refunds` | `REFUNDS` | The v2 `Payments::refunds()` lifecycle — per-refund rows + row-first `uuid7` idempotency, reasons, cancel, local listing. |
| `disputes` | `payment_disputes` | `DISPUTES` | Chargeback lifecycle detail (evidence deadline + outcome) + the `RemindDisputeEvidence` sweep. |
| `line_items` | `payment_line_items` | `LINE_ITEMS` | The immutable charge-time snapshot of *what* was paid for (`->withLineItems([...])`). |
| `ledger` | `payment_transactions` | `LEDGER` | The Tier-A append-only, **signed** money-movement log — a projection written by the transitioner (never the aggregate authority). |
| `audit` | `payment_status_transitions` | `AUDIT` | The immutable audit timeline of every applied status change with cause + actor. |
| `payouts` | `payment_payouts` | `PAYOUTS` | Gateway settlements to the merchant/connected account (Stripe `po_`), fed from payout webhooks. |
| `fees` | `payment_fees` | `FEES` | Processing / application / dispute fee rows — makes net revenue computable. |
| `subscriptions` | `payment_subscriptions` (+ `settle_attempts` on `payments`) | `SUBSCRIPTIONS` | The `recurring` flow's schedule + dunning state + saved off-session PM; the `SettleDueSubscriptions` sweep. |
| `connected_accounts` | `payment_connected_accounts` (+ `connected_account_id` on `payments`) | `CONNECTED_ACCOUNTS` | Stripe Connect account identity (`acct_`) + onboarding state; the `/connect` webhook ingress and `Payments::connect()` account ops. |
| `transfers` | `payment_transfers` | `TRANSFERS` | Platform → connected-account transfers (`tr_`) + reversals (`trr_`) — the money-movement half of separate charges. |

## Feature → module map

Turn a module on when you enable the feature it backs:

| Feature | Module(s) |
| --- | --- |
| `Payments::refunds()` lifecycle (row-first idempotency, listing, reversal-on-cancel) | `refunds` |
| `Payments::customers()` + the saved-card vault | `customers`, `vault` |
| `save_card` flow persisting the vaulted PM | `customers`, `vault` |
| `recurring` / `subscription` flow renewals | `subscriptions` |
| Stripe Connect onboarding + `/connect` webhooks | `connected_accounts` |
| Connect transfers / separate charges money leg | `transfers` |
| Chargeback detail + evidence-deadline reminders | `disputes` |
| Payout & net-revenue reconciliation | `payouts`, `fees` |
| Analytics / auditing (what-was-bought, signed cashflow, status history) | `line_items`, `ledger`, `audit` |

## Dependencies between modules

A few modules reference another module's table, but each is **publishable
standalone without a fatal** — the foreign key is wired only when the referenced
table exists:

- `vault` → `customers` (`payment_methods.payment_customer_id`).
- `fees` → `payouts` (`payment_fees.payout_id`).

Enable the referenced module too when you want the relation populated.

## Installing

Publish a module's migration(s) with the installer, then flip its flag and
migrate:

```bash
php artisan payments:install --with=refunds --with=disputes   # publish selected modules
php artisan payments:install --full                            # publish every module
```

```env
PAYMENTS_SCHEMA_REFUNDS=true
PAYMENTS_SCHEMA_DISPUTES=true
```

```bash
php artisan migrate
```

Some modules ship **more than one** migration file (an initial `create_*` plus
additive `add_*` columns from later waves — e.g. `refunds` adds the lifecycle
columns, `customers` adds the management columns, `connected_accounts` adds
`connected_account_id` to `payments`). `--with=<module>` publishes them all; the
additive columns are nullable and `Schema::hasColumn`-guarded on every read, so
an already-installed base table upgrades in place.

The full `schema` config block lives in
[configuration.md](configuration.md); the modules are also selectable
interactively during `payments:install` (see [commands.md](commands.md)).
