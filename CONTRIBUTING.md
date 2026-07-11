# Contributing to `gulf/payments`

Thanks for helping improve **gulf/payments** — a configuration-driven payment-flow
orchestration package for Laravel. The design goal is a **lightweight** package where a
developer integrates a gateway with **only config + facade calls — no application code**.
Every contribution is weighed against that goal and four standing principles: **lightness**
(no heavy dependencies, no speculative surface), **performance** (no N+1s, no hot-path gateway
round-trips or per-operation DB probes), **architecture** (extend the locked patterns, never
bypass them), and **proportionality** (the smallest change that closes a real gap).

## Requirements

- PHP **8.3+**
- Laravel **11 / 12** (`illuminate/support`, `illuminate/contracts`)
- Composer

```bash
git clone https://github.com/ziadadel001/laravel_Gulf_payments.git
cd laravel_Gulf_payments
composer install
```

## The standing gate — run all three before every PR

A change is not ready until the full suite is green, Larastan is clean at **level 8**, Pint is
clean, and any behavior change ships with docs.

```bash
composer test          # Pest — the full suite
composer analyse       # Larastan (PHPStan) level 8
composer format        # Pint — auto-fix
composer format-test   # Pint — verify clean (CI form)
```

New behavior needs a regression test; new money-movement or webhook paths need a test that
drives the **real** parser/mapper (not just the fake driver).

## Architecture — the locked patterns (please don't bypass these)

These decisions are what keep the package correct and light. Extend them; do not re-invent them.

1. **The `GatewayDriver` contract is frozen.** Add new gateway behavior through an **optional
   side-interface** (e.g. `SupportsRefundManagement`, `ManagesCustomers`,
   `SupportsConnectedAccounts`, `SupportsTransfers`), gated by a new `Enums\Capability` case
   (append-only) and `instanceof` + `supports()`. Never add a method (or a parameter) to
   `GatewayDriver` or the frozen primitives (`createIntent`/`authorize`/`capture`/`void`/`refund`)
   — in PHP that breaks every implementor.
2. **The §5.4 webhook pipeline is invariant.** Claim the `(gateway, event_id)` dedupe slot
   **first**; a webhook that arrives before the payment exists returns **202 without consuming
   the slot**; `PaymentTransitioner` is the **sole ledger writer**; non-payment event classes
   (disputes / payouts / customers / connect / transfers) route through a **claimed-slot side
   branch** to their `*Sync` service and never touch the transitioner.
3. **`*Sync` services are the sole writers** of their tables (`RefundSync`, `CustomerSync`,
   `VaultSync`, `ConnectedAccountSync`, `TransferSync`, `PayoutSync`, …), using the atomic
   find/fill/save/catch-`UniqueConstraintViolation`/refetch idiom. The API path and the webhook
   path converge on **one** locked `persist()` so rows and events are identical.
4. **Opt-in, dual-gated schema modules.** New tables/columns live under
   `database/migrations/optional/<module>/` (never auto-loaded), behind
   `SchemaFeatures::enabled('<module>')`, and **every optional-column read is
   `Schema::hasColumn`-guarded** so an un-migrated install degrades rather than fatals. Register
   the module in `SchemaFeatures::MODULE_TABLES` (the single source of truth the publish loop and
   installer read).
5. **Additive, trailing-nullable growth only.** Grow DTOs/signatures with trailing nullable
   parameters (the ADDENDUM precedent); a default-off install must see byte-identical behavior.
6. **Events dispatch via `DB::afterCommit`.** Money is `Data\Money` (brick/money) — never raw
   ints/floats across boundaries.
7. **Idempotency is mandatory for money-creating ops** — a deterministic key (mirroring
   `cap:`/`void:`/`refund:`) or a row-first `uuid7`, so a transport retry never double-charges or
   double-moves money.
8. **Redact PII/PAN** in anything persisted or logged (`Redactor`).

## Adding things

- **A flow:** implement `Contracts\PaymentFlow` (+ `DescribesParams`), register it in the
  provider's flow registry, and name it in `config/payments.php`. Reuse existing state-machine
  edges — a new flow that needs a new `PaymentStatus` transition is a red flag; discuss first.
- **A gateway:** scaffold with `php artisan payments:make:gateway`, implement `GatewayDriver` +
  whichever optional side-interfaces it supports, and make it pass `DriverConformanceTest`
  (register your fixtures). `supports()` must be honest.
- **A schema module:** add the guarded migration + model (`HasPaymentsConnection`), register it
  in `SchemaFeatures::MODULE_TABLES` and the installer's module list, and gate all reads/writes.

## Pull requests

1. Branch from `main`.
2. Keep the change **proportionate** — the smallest edit that closes a real gap; no gold-plating.
3. Green standing gate (tests + Larastan L8 + Pint) and updated docs/CHANGELOG.
4. Conventional commit subject (`feat:` / `fix:` / `docs:` / `test:` / `refactor:`).
5. **SemVer:** additive/opt-in → minor; a behavior change to a shipped surface → major, with a
   CHANGELOG `BREAKING` note.

## Reporting security issues

Do **not** open a public issue for a vulnerability (idempotency/ledger, webhook signature/replay,
PII exposure, or money-movement routing). Email the maintainer privately.
