# Connected accounts — the `/connect` webhook ingress

> v2.0.0 **Wave 3**. The Stripe **Connect** webhook stream is verified against a
> **separate** signing secret and ingested on a **separate route** that reuses the
> SPEC §5.4 pipeline verbatim.

## The route

```
POST {payments.webhooks.prefix}/{gateway}/connect     e.g. POST payments/webhook/stripe/connect
```

It sits **beside** the main `POST {prefix}/{gateway}` route and **registers only when
both** hold:

1. `config('payments.webhooks.enabled')` is true (the whole route file loads), **and**
2. `config('payments.gateways.stripe.connect.webhook_secret')` is **non-empty**.

So a v1 / non-connect install has **no dead `/connect` route**. Point a Stripe
**Connect** webhook endpoint (Dashboard → Developers → Webhooks → *Connect*) at it
and copy its signing secret into `STRIPE_CONNECT_WEBHOOK_SECRET`.

```env
STRIPE_CONNECT_WEBHOOK_SECRET=whsec_...   # DISTINCT from STRIPE_WEBHOOK_SECRET
```

`payments:doctor` warns (`connect_webhook_secret`) when the `connected_accounts`
module is on but this secret is empty — the route would then never register and
`account.*` events would go silently un-ingested.

## The separate secret (dual-secret, not dual-secret-on-one-route)

`WebhookController::connect()` selects the **connect** secret and calls
`driver->parseConnectWebhook()` (**not** `parseWebhook()` — a single route trying
both secrets was rejected). `parseConnectWebhook` verifies with
`Webhook::constructEvent($payload, $sig, connect.webhook_secret, tolerance)` and
sets `NormalizedEvent::$connectedAccountId` from the event's **top-level `account`**
field (the `acct_`). It is the **only** producer of a non-null `connectedAccountId`.

A driver that does not implement `Contracts\SupportsConnectedAccounts` returns
**404** on `/connect` (the frozen `GatewayDriver` contract is untouched). A bad
connect signature is a **400** with state untouched; an unrecognized payload is a
**200-ignore**.

## The pipeline is reused verbatim

`connect()` hands the parsed event to the **same** `ingest()` the main webhook and
the return-URL ingress use, so every §5.4 invariant is preserved:
claim-first dedupe, events-after-commit, the Redactor over persisted payloads, and
the transitioner as the sole ledger writer.

`account.*` events are a **side branch** (the payout/customer-class precedent): they
carry no `payments` row to advance, so they route to `ConnectedAccountSync` and
**never** `findByReference` a payment and **never** reach the transitioner:

| Connect event | Routing (Wave 3) |
| --- | --- |
| `account.updated` | claim-first → `ConnectedAccountSync` upsert → **200** |
| `account.application.deauthorized` | claim-first → `ConnectedAccountSync` deauthorize (stamps `deauthorized_at`) → **200** |
| everything else (`transfer.*` / `payout.*` / `pi_` / `charge.*` on the connect stream) | no handler in Wave 3 → the existing unmatched/ignored path (safe — no connect charges exist yet) |

Because the `202-no-consume` guarantee for a genuine **payment** event lives on the
main-route path, and an `account.*` event never enters that path, that guarantee is
**byte-identical** — the connect branch only changes the **inserted dedupe value**,
not the ordering.

## Acct-prefixed dedupe (zero core migration)

Connect delivers the **same** `evt_...` id to the platform once **per connected
account**. To dedupe correctly **without** widening the `(gateway, event_id)` unique
index (rejected) or adding a core column (Wave 4), the ingress composes the **stored**
`event_id`:

```
connectedAccountId !== null   →   "$acct:$evt"      (connect stream)
connectedAccountId === null   →   "$evt"            (platform / main stream — BYTE-IDENTICAL)
```

The `(gateway, event_id)` unique still holds. The **only** change is the inserted
value.

### The no-collision proof

| Delivery | Stored `event_id` |
| --- | --- |
| platform `evt_x` (main route) | `evt_x` |
| account **A** `evt_x` (`/connect`) | `acct_A:evt_x` |
| account **B** `evt_x` (`/connect`) | `acct_B:evt_x` |

All three are **distinct**, so the same `evt_x` under two different accounts is
**stored and processed independently** (both mirrors upsert). A **same-account**
redelivery composes the **identical** string and serializes on the unique index →
a 200 duplicate no-op. Claim-first ordering is unchanged; the 202-no-consume path
still returns **before** any insert.

This is asserted end-to-end in `tests/Feature/ConnectWebhookIngressTest.php`
(*"the SAME evt_ id under two different accounts does NOT collide"*).

## `ConnectedAccountReady` fires exactly once

`ConnectedAccountSync` derives readiness **inside** the upsert transaction from the
`before→after` flip of `(charges_enabled && payouts_enabled)` `false→true`. There is
**no marker column**: the webhook-layer event-id dedupe **plus** that before/after
compare make redelivery safe, so a steady-state `account.updated` where the account
was already ready does **not** refire. The implementation is pinned so it cannot
drift into fire-every-update.

`ConnectedAccountRestricted` likewise fires on the transition where
`requirements.past_due` becomes non-empty **or** `disabled_reason` becomes non-null.

**Concurrency (FU-4).** The webhook-layer `event_id` dedupe stops a *redelivery* of
the **same** `evt_`, but two **distinct** deliveries for one account (e.g.
`account.updated` A then `account.updated` B), or an API `syncAccount()` **overlapping**
a webhook, race the before/after compare. `ConnectedAccountSync` reads the
`before` snapshot **under a row lock** (`SELECT ... FOR UPDATE`) taken **inside** the
upsert transaction, so those concurrent writers **serialize** on the row: each sees
the other's committed state as its `before`, and the `false→true` (or
`past_due`/`disabled_reason`) transition is observed by exactly **one** of them —
so `ConnectedAccountReady` / `ConnectedAccountRestricted` still fires **once**, never
zero or twice. This holds on MySQL/Postgres (row-level locking); SQLite is a single
writer, so the transactions serialize trivially.

## Reference-of-record for `account.application.deauthorized`

That event's `data.object` is the **Application** (`ca_...`), **not** the account —
so the `acct_` reference is taken from the event's top-level `account`
(`NormalizedEvent::$connectedAccountId`), never `object.id`. The deauthorize path
stamps `deauthorized_at` once and fires `ConnectedAccountDeauthorized` once (a
redelivery is a no-op).

## PII at rest

Persisted connect payloads pass through the `Redactor` before the dedupe/audit row
is written, exactly like the main stream, so no `requirements` PII / secrets are
stored at rest.

See [`docs/connect/onboarding.md`](onboarding.md) for the account CRUD + link
surface.
