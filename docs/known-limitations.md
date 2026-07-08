# Known limitations & the v2 roadmap

`gulf/payments` 1.0.0 is a complete, tested payments platform, but a few shipped
features have deliberate operational edges worth knowing before you rely on them,
and a handful of capabilities are intentionally deferred to a later release. None
of these affect the default 2‑table install; they only matter once you opt into the
relevant module or flow.

## Operational caveats of shipped features

### 1. Off‑module webhook events claim the dedupe slot
Webhook events whose module is **off** are still verified, acknowledged, and their
(redacted) payload retained in `payment_webhook_events` — and they **consume the
`(gateway, event_id)` dedupe slot**. That retention is deliberate (it's what makes a
later backfill possible), but it means **enabling a module later will not
re‑process events that arrived before you enabled it** via gateway redelivery.

- **Refunds** have a recovery path today: `php artisan payments:backfill-refunds`
  rebuilds `payment_refunds` rows from the retained payloads.
- **Disputes and payouts** have **no** `backfill-disputes` / `backfill-payouts`
  command in 1.0 (planned for v2). If you intend to use those modules, enable them
  **before** going live so no dispute/payout event predates them.

### 2. Vaulted payment‑method card details are identity‑only in 1.0
When the `vault` module is on, `payment_methods` rows are upserted with their
identity (`gateway`, `gateway_reference`/`pm_…`, `payment_customer_id`), but the
descriptive columns (`brand`, `last4`, `exp_month`, `exp_year`, `fingerprint`,
`raw`) are **left null** — the save path only carries the payment‑method reference.
Driver‑backed enrichment (a `retrievePaymentMethod` primitive or a sync command) is
a v2 addition. The vault is fully functional for **off‑session reuse** (customer ↔
saved PM) today; only the display metadata is absent.

### 3. A `Processing` off‑session renewal does not auto‑advance the schedule
If an off‑session charge — a `deposit_balance` balance settlement or a `recurring`
subscription renewal — returns `Processing` (rather than `Succeeded`), the package
intentionally **does not** advance `next_charge_at` / `period_index` and does **not**
fabricate a captured amount. A later `Succeeded` observation (via
`ReconcilePendingPayments`, a webhook, or a manual re‑charge) is what advances the
schedule. For card‑only Stripe off‑session charges this is rare (they resolve
synchronously); it matters for delayed‑notification payment methods. Keep
`ReconcilePendingPayments` scheduled if you use these flows.

## Deferred to v2 (not shipped in 1.0)

These were reviewed and **deliberately deferred** — they are genuinely absent, not
half‑built. See `UPGRADING.md` → "Not in v1" for the versioning contract.

- **Real PayPal / Gulf‑PSP drivers** (Tap, PayTabs, Moyasar). The contract is proven
  sufficient for both — see `docs/gateways/paypal.md`, `docs/gateways/gulf-psp.md` —
  and `php artisan payments:make:gateway` scaffolds a new driver; only Stripe ships.
- **`payments:backfill-disputes` / `payments:backfill-payouts`** (see caveat #1).
- **Vault card‑detail enrichment** (see caveat #2).
- **First‑class marketplace / split payments** (`Capability::Transfer` /
  `SupportsTransfers`). The 1.0 path is the documented `->gatewayOptions()` escape
  hatch — see `docs/recipes/marketplace-destination-charges.md`.
- **FX / multi‑currency settlement columns** — amounts are stored in their charged
  currency only.
- **A Tier‑B (double‑entry) ledger** — the opt‑in `ledger` module is a Tier‑A
  append‑only transaction trail, not full double‑entry bookkeeping.
- **Vue / Livewire variants** of the frontend confirm kit — the framework‑free JS +
  Blade component ship in 1.0.
- **Companion admin packages** (Pulse / Filament / Nova) — every seam they need
  (model scopes, the status endpoint, the `Metrics` contract, the audit timeline)
  ships in 1.0; the panels themselves are separate future packages.

## Implementation note

The opt‑in `settle_attempts` column (which powers the deposit‑balance settlement
retry ceiling) ships with the **`subscriptions`** module migration, not the `audit`
module — it is additive, nullable, and `Schema::hasColumn`‑guarded on every read, so
its absence is exactly the pre‑ceiling behavior. Installing `--with=subscriptions`
is therefore what activates the deposit‑balance retry ceiling.
