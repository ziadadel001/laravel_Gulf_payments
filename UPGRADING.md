# Upgrading

This document records upgrade notes between released versions of
`gulf/payments`. Follow [Semantic Versioning](https://semver.org): breaking
changes only land in a new major version and are described here.

## 1.0.0 (baseline)

`1.0.0` is the first stable release — the v1 baseline. There is nothing to
upgrade *from*; this section documents the shipped surface and the guarantees you
can rely on going forward.

### Public API (stable)

- The `Payments` facade (and its singular `Payment` alias):
  `flow()`, `charge()`, `forSubject()`, `find()`, `gateway()`, `extend()`,
  `registerFlow()`, `fake()`, plus the manager operations `capture()`,
  `void()`, `refund()`, `settleBalance()`, `chargeSubscription()`.
- The fluent `PendingPaymentBuilder` (including `recurEvery()` and
  `withLineItems()`) and the `PendingPayment` result object.
- The five shipped flows: `pay_now`, `book_pay_later`, `deposit_balance`,
  `hosted_checkout` (config key `pay_link`), `recurring` (config key
  `subscription`).
- The model traits `Concerns\HasPayments`, `Concerns\Payable`,
  `Concerns\HasPaymentMethods`, `Concerns\HasPaymentsConnection`, and the
  `Models\Payment` query scopes (`nonTerminal`, `stuck`, `expiringSoon`,
  `dueForSettlement`, `forSubject`, `failedChildrenOf`).
- The `PaymentStatus` and `Capability` enums, the `Money` value object, the
  `GatewayDriver` / `PaymentFlow` / `PaymentRepository` contracts, the domain
  events, and `Gateways\AbstractGateway` as the recommended driver base.

### Database schema

The core install is 2 tables: `payments` and `payment_webhook_events`. The
`payments` ledger carries additive **nullable** columns beyond the core
locked set, so flows layer on without a breaking migration:

- `expires_at` — hold / session deadline (indexed; drives `ExpireHeldPayments`).
- `balance_due`, `balance_due_at` — deferred-balance amount and auto-settle time
  (`balance_due_at` indexed; drives `SettleDueBalances`).
- `saved_payment_method`, `customer_reference` — the off-session PM and its owning
  customer for `deposit_balance` balance charges and subscription renewals.
- `parent_id` — self-reference linking a failed balance-charge (or
  subscription renewal) attempt to its anchor row.

Idempotency is enforced by a **single-column** unique index on `idempotency_key`
(the manager namespaces app keys per tenant as `{tenant}:{key}`), not a composite
index. A separate `payment_webhook_events` table dedupes on `(gateway, event_id)`.

If you provide a custom `persistence.repository`, it must satisfy these columns
(or ignore the ones your flows don't use).

Ten further modules are **entirely opt-in** — new tables (plus, for
`subscriptions`, one additive `settle_attempts` column on `payments`),
published only via `payments:install --with=<module>` / `--full` and gated by
both a `config('payments.schema.<module>')` flag and the table's actual
presence (`Support\SchemaFeatures`). A fresh 1.0 install that publishes none of
them is byte-for-byte the same 2-table schema as a minimal install. See the
README's ["The opt-in universal schema"](README.md#the-opt-in-universal-schema)
table for the full module list.

### Not in v1

- **Real PayPal / Gulf-PSP (Tap/PayTabs/Moyasar) drivers.** The
  `GatewayDriver` contract is proven (via `docs/gateways/` fit-matrix design
  docs) to need no new primitive for either, but the driver classes
  themselves are not shipped in 1.0.
- **`payments:backfill-disputes` / `payments:backfill-payouts`.** Only the
  refunds backfill (`payments:backfill-refunds`) ships in 1.0; the same
  retained-webhook-payload pattern generalizes to disputes/payouts later.
- **Vault enrichment.** The opt-in `payment_methods` table's `brand`/`last4`/
  `exp_month`/`exp_year`/`fingerprint` columns exist, but the automatic upsert
  only populates identity columns in 1.0 — populating card details from the
  gateway response is a later addition.
- **First-class marketplace/split payments.** `Capability::Transfer` /
  `SupportsTransfers` is deferred; `FlowContext::$gatewayOptions` is the
  documented (unportable) escape hatch for destination charges in 1.0 — see
  `docs/recipes/marketplace-destination-charges.md`.
- **FX / multi-currency ledger columns.** Every amount is stored in its
  charged currency only in 1.0.
- **A Tier-B (double-entry) ledger.** The opt-in `ledger` module is a Tier-A
  transaction audit trail in 1.0, not full double-entry bookkeeping.
- Additional gateways beyond Stripe generally: the architecture supports them
  (a `GatewayDriver` class + a config block + an optional `Installable`, and
  `payments:make:gateway` scaffolds all of it), but Stripe is the only driver
  shipped in 1.0.

See [`docs/known-limitations.md`](docs/known-limitations.md) for the operational
caveats of shipped features (off‑module events and the dedupe slot; vault
card‑detail columns; `Processing` off‑session renewals) alongside this v2 list.

### New opt-in config keys since the pre-1.0 baseline

If you're upgrading a pre-1.0 install that already published
`config/payments.php`, run `php artisan payments:config:diff` to get a
paste-ready snippet of every key below (report-only — it never writes to your
file). The additions: `preset`, `schema.*` (10 module flags), `logging.channel`,
`metrics.driver`, `schedule.*` (auto-registration + per-job cron overrides),
`doctor.thresholds.*`, `validation.strict_params`, `settlement.*` (the retry
ceiling), `http.status_endpoint.*`, and the `pay_link` / `subscription` flow
entries. Every addition defaults to today's exact behavior (all modules off,
no auto-scheduling, no strict param validation, the status endpoint disabled)
— nothing here changes an existing install until you opt in.

### Upgrade checklist (for a fresh install)

1. `composer require gulf/payments`
2. `php artisan payments:install` (select Stripe; it appends `STRIPE_*` env keys
   and publishes config + migrations)
3. `composer require stripe/stripe-php:^16.0` (the installer prints this line if
   the SDK is missing — the package never runs composer for you)
4. `php artisan migrate`
5. Fill `STRIPE_SECRET`, `STRIPE_KEY`, `STRIPE_WEBHOOK_SECRET`.
6. Register the scheduler jobs (see the README ["Scheduling"](README.md#scheduling)
   section), or set `PAYMENTS_SCHEDULE_AUTO=true`, if you use `book_pay_later`,
   `deposit_balance`, or `subscription` — or run webhooks off.
7. Optional: publish the schema modules you need
   (`payments:install --with=<module>` or `--full`) and flip their
   `PAYMENTS_SCHEMA_*` flags, or apply a business preset
   (`PAYMENTS_PRESET=<key>`).
