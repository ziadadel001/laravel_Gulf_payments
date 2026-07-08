# Webhooks

A single package route ingests every gateway callback:

```
POST /payments/webhook/{gateway}     e.g. POST /payments/webhook/stripe
```

The route is registered by the service provider **only** when
`config('payments.webhooks.enabled')` is `true`. The `{gateway}` segment selects
the driver. Configure the prefix, middleware and signature tolerance under
`webhooks` in `config/payments.php`.

## Setup (Stripe)

1. In the Stripe Dashboard → Developers → Webhooks, add an endpoint pointing at
   `https://your-app.test/payments/webhook/stripe`.
2. Copy the endpoint's **signing secret** (`whsec_...`) into
   `STRIPE_WEBHOOK_SECRET`.
3. Subscribe the endpoint to the events below.

## Events handled

| Stripe event                                  | Resulting status                        |
| --------------------------------------------- | --------------------------------------- |
| `payment_intent.succeeded`                    | `Succeeded`                             |
| `payment_intent.processing`                   | `Processing`                           |
| `payment_intent.payment_failed`              | `Failed`                               |
| `payment_intent.requires_action`             | `RequiresAction`                       |
| `payment_intent.amount_capturable_updated`   | `RequiresCapture`                      |
| `payment_intent.canceled`                     | `Canceled`                             |
| `checkout.session.completed`                  | `Processing` (await `payment_intent.succeeded`) |
| `checkout.session.expired`                    | `Expired`                              |
| `charge.refunded` / `charge.refund.updated`  | `Refunded` (ledger decides `PartiallyRefunded` vs `Refunded`) |
| `charge.dispute.created`                      | `Disputed`                             |

`checkout.session.completed` is deliberately **not** treated as paid — the
money-moved truth is `payment_intent.succeeded`. Refund/dispute events carry a
`charge`, normalized back to the `pi_...` reference so the ledger keys
consistently. Any other event type is acknowledged and ignored.

## The ingress pipeline (SPEC §5.4)

`WebhookController` runs: **verify → dedupe → advance → commit → emit**.

```
POST /payments/webhook/{gateway}
  1. resolve the driver named by {gateway}
  2. driver->parseWebhook(raw body, headers)
       ├─ bad signature      → 400  (state untouched)
       └─ unknown event type → 200  (ignored)
  3. event(WebhookReceived)  — sync, audit only, pre-transition
  4. DB::transaction:
       a. findByReference(event->gatewayReference)
       b. no row yet         → 202  "unmatched", NO dedupe insert
       c. (gateway,event_id) already processed → 200 "duplicate"
       d. resolve flow → advance() → transitioner->applyEventResult()
       e. applied            → insert dedupe slot + persist
       f. not applied (stale/out-of-order/illegal) → NO dedupe insert, still 200
  5. DB::afterCommit         → emit domain events for the applied transition
```

### Guarantees

- **Signature-verified.** A bad signature (or missing secret) returns `400` and
  never touches state.
- **Deduped, but slot consumed only on apply.** The `(gateway, event_id)` slot is
  inserted **only** after a real, persisted transition (step e). This is what makes
  the race below safe.
- **Race-safe (`202`).** A webhook that arrives *before* its ledger row exists
  returns `202` and does **not** consume the dedupe slot — so the redelivery, or
  `ReconcilePendingPayments`, applies it later. Flows persist the `created` row
  before the first gateway call to make this the rare case, not the norm.
- **Out-of-order-safe.** A stale/older event (monotonic `occurredAt` guard) is a
  no-op that still ACKs `200` — no dedupe insert, no retry storm.
- **Events after commit.** Domain events fire via `DB::afterCommit`, so listeners
  always observe a durable row.

## Turning webhooks off

Set `webhooks.enabled = false` (or `PAYMENTS_WEBHOOKS=false`). The ingress route
is not registered; confirmation then relies entirely on the reconcile poll:

```php
use Gulf\Payments\Jobs\ReconcilePendingPayments;

$schedule->job(new ReconcilePendingPayments)->everyTenMinutes();
```

`ReconcilePendingPayments` polls `driver->retrieve()` for rows stuck in an early
non-terminal state past `idempotency.reuse_window` and applies the authoritative
gateway status through the same transitioner a webhook would use.

## Local testing

Use the Stripe CLI to forward events to your local endpoint:

```bash
stripe listen --forward-to localhost:8000/payments/webhook/stripe
```

The CLI prints a `whsec_...` secret — put it in `STRIPE_WEBHOOK_SECRET` for the
local run.
