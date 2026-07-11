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

### 2. Vaulted payment‑method card details — CLOSED in v2.0.0 (Wave 2)
**Historical (1.0):** when the `vault` module was on, `payment_methods` rows were
upserted with their identity (`gateway`, `gateway_reference`/`pm_…`,
`payment_customer_id`) only; the descriptive columns (`brand`, `last4`,
`exp_month`, `exp_year`, `fingerprint`, `type`) were left null.

**v2.0.0 (Wave 2) closes this.** `Services\VaultSync` (the sole writer of
`payment_methods`) now populates those columns from a `Data\PaymentMethodResult`
across every write path — the `Payments::customers()->attach()` / `paymentMethods()`
ops (via the driver's `retrievePaymentMethod` / `listPaymentMethods` card
enrichment), the `payment_method.attached`/`automatically_updated` webhook side
branch, and the enriched `recordSavedPaymentMethod` save path when the gateway
response carries an expanded card hash. All new‑column writes stay
`Schema::hasColumn`‑guarded, so a partially‑migrated table degrades gracefully; the
save path still upserts identity‑only when no card detail is available. See
[`customers.md`](customers.md) and [`save-card.md`](save-card.md).

### 3. A `Processing` off‑session renewal does not auto‑advance the schedule
If an off‑session charge — a `deposit_balance` balance settlement or a `recurring`
subscription renewal — returns `Processing` (rather than `Succeeded`), the package
intentionally **does not** advance `next_charge_at` / `period_index` and does **not**
fabricate a captured amount. A later `Succeeded` observation (via
`ReconcilePendingPayments`, a webhook, or a manual re‑charge) is what advances the
schedule. For card‑only Stripe off‑session charges this is rare (they resolve
synchronously); it matters for delayed‑notification payment methods. Keep
`ReconcilePendingPayments` scheduled if you use these flows.

### 4. The legacy `refund()` primitive can't issue two identical partial refunds
This caveat now applies **only to the legacy `Payments::refund($uuid, $amount,
$reason)` primitive** (and the driver-level `->gateway()->refund()` it calls). That
path sends a **deterministic** idempotency key derived from the reference +
amount + reason, so two *distinct* partial refunds of the **same** amount and
reason collide on the gateway's idempotency store — the second silently dedupes
to the first and no second refund is issued.

The v2 sub-manager **`Payments::refunds()`** does **not** have this limitation:
it mints a **row-first `uuid7`** per intended refund (a retry reuses the row's
key; a genuinely new refund gets a fresh one), so two identical partial refunds
both land. Prefer `Payments::refunds()->of($uuid)->amount(...)->execute()` when
you may issue same-amount partials — see [`refunds.md`](refunds.md). The primitive
keeps the deterministic key deliberately (it is the safe default for bypassing
callers who retry without a persisted row).

#### Reserved idempotency-key patterns (Connect + multi-tenant)

The effective idempotency key that is persisted and sent to the gateway is
composed from your key plus **reserved, length-prefixed segments** the package
appends for isolation, so **an integrator-minted key must not itself use these
shapes** or it could alias a package-reserved key:

- **Tenant boundary** — under a resolved tenant the key is **prefixed**
  `"<len>:<tenantId>:<yourKey>"`. The length prefix makes the join unambiguous
  (tenant `a:b` + key `c` never collides with tenant `a` + key `b:c`), so
  **distinct tenants are always separated**.
- **Connected-account dimension** — a **direct** charge (and its follow-ups)
  **suffixes** `"|a<len>:<acct>"` after the tenant segment, so two sellers'
  same-tenant, same-underlying-key charges never share a global key — **distinct
  accounts are always separated**. Follow-up ops additionally scope the
  deterministic `cap:` / `void:` / `refund:` keys with the same acct dimension.

Do **not** end an integrator-supplied idempotency key with a `"|a<len>:<acct>"`-shaped
suffix (or embed a `"<len>:"` tenant-shaped prefix that would collide with the
tenant segment). These patterns are reserved; distinct tenants/accounts always
resolve to distinct keys regardless.

## Deferred to v2 (not shipped in 1.0)

These were reviewed and **deliberately deferred** — they are genuinely absent, not
half‑built. See `UPGRADING.md` → "Not in v1" for the versioning contract.

- **Real PayPal / Gulf‑PSP drivers** (Tap, PayTabs, Moyasar). The contract is proven
  sufficient for both — see `docs/gateways/paypal.md`, `docs/gateways/gulf-psp.md` —
  and `php artisan payments:make:gateway` scaffolds a new driver; only Stripe ships.
- **`payments:backfill-disputes` / `payments:backfill-payouts`** (see caveat #1).
- **Vault card‑detail enrichment** (see caveat #2).
- **First‑class marketplace / split payments** — **CLOSED for Stripe in v2.0.0
  (Waves 4–5).** The three Connect charge models are first-class builder verbs
  (`->directTo()` / `->onBehalfOf()` / `->transferGroup()`), and money movement is
  `Payments::connect()->transfer()` / `->reverseTransfer()` / `->createPayout()` /
  `->refundApplicationFee()` via `Capability::Transfers` / `Capability::Payouts` +
  `Contracts\SupportsTransfers` / `SupportsPayouts`, with the full refund-on-connect
  matrix. The old `gatewayOptions` escape hatch still works but is no longer required —
  see `docs/connect/choosing-a-charge-model.md`, `docs/connect/money-movement.md`,
  `docs/connect/refunds-on-connect.md`, and the updated
  `docs/recipes/marketplace-destination-charges.md`. (A gateway-agnostic transfer
  abstraction across a *second* PSP remains future work.)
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
