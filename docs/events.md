# Domain events

Every payment lifecycle change dispatches a domain event. Listen to them to send
receipts, fulfil orders, notify sellers, or reconcile — without touching the
package's internals.

**Two guarantees hold for every event below** (except `WebhookReceived`, noted):

- **After commit.** Domain events fire via `DB::afterCommit` from the
  `PaymentTransitioner` (or the manager op / sync service), so a listener always
  observes a **durable** ledger row.
- **Redact before logging.** The raw provider payload reachable through the
  record MUST pass through `Support\Redactor` before it is logged — never write a
  raw payload straight to a log.

Scaffold a durable listener with `php artisan payments:make:listener
SendReceiptEmail --event=PaymentCaptured` (see [commands.md](commands.md)).

## Core payment lifecycle

These extend `Events\PaymentEvent` and carry a snapshot of the `PaymentRecord`
(`$event->payment`). They are emitted by the transitioner from the status the
transition resolved to (or explicitly by the manager for capture/balance).

| Event | Fires when | Carries |
| --- | --- | --- |
| `PaymentInitiated` | The `created` ledger row is first persisted (before the gateway call). | `PaymentRecord` |
| `PaymentProcessing` | The payment moves to `Processing` — money not yet settled (async confirm pending, hosted step completed). | `PaymentRecord` |
| `PaymentRequiresAction` | The payment needs a client-side step (SCA / next action) — status `RequiresAction`. | `PaymentRecord` |
| `PaymentAuthorized` | A hold is placed — status `Authorized` / `RequiresCapture` (funds held, not charged). | `PaymentRecord` |
| `PaymentCaptured` | A `Payments::capture()` succeeds (emitted explicitly by the manager, distinct from `PaymentSucceeded`). | `PaymentRecord` |
| `PaymentSucceeded` | Money is collected — status `Succeeded`. **Not** fired for a `save_card` row (see `CardSaved`). | `PaymentRecord` |
| `PaymentFailed` | The charge is declined / fails — status `Failed`. | `PaymentRecord` |
| `PaymentCanceled` | The payment is voided (manual `void` or `ExpireHeldPayments` auto-void) — status `Canceled`. | `PaymentRecord` |
| `PaymentExpired` | A hosted session or hold expired — status `Expired`. | `PaymentRecord` |
| `PaymentRefunded` | The payment is fully refunded (ledger-resolved) — status `Refunded`. | `PaymentRecord` |
| `PaymentPartiallyRefunded` | The payment is partially refunded — status `PartiallyRefunded`. | `PaymentRecord` |
| `PaymentDisputed` | A chargeback opens against the payment — status `Disputed`. | `PaymentRecord` |
| `PaymentBalanceCharged` | A `deposit_balance` balance settles off-session (`settleBalance()` / `SettleDueBalances`). | `PaymentRecord` |
| `PaymentBalanceSettlementExhausted` | A deferred settlement (balance or subscription renewal) hits its retry ceiling and won't be retried. | `PaymentRecord` |
| `PaymentTransitionRejected` | A transition was rejected as illegal / stale / out-of-order (a no-op that still ACKs). | `PaymentRecord` + `$reason` |
| `CardSaved` | A `save_card` row reaches `Succeeded` and yields a saved PM — **distinct** from `PaymentSucceeded` so a money-charge listener is never conflated with zero-amount vaulting. | `PaymentRecord` (flow `save_card`, `savedPaymentMethod()` = the `pm_`) |
| `ReconcileRepaired` | `ReconcilePendingPayments` polled the gateway and actually advanced a stuck row — an operational "a webhook was missed" signal. | `PaymentRecord` |

## Refunds (module: `refunds`)

Carry the `Models\PaymentRefund` (not a `PaymentRecord`). The payment-level
`PaymentRefunded` / `PaymentPartiallyRefunded` above still fire from the
transitioner for the parent ledger — there is no generic `RefundUpdated`.

| Event | Fires when |
| --- | --- |
| `RefundCreated` | A per-refund row is recorded (API path + `charge.refunded` webhook). |
| `RefundSucceeded` | A refund reaches `succeeded`. |
| `RefundFailed` | A refund fails. |
| `RefundCanceled` | A `requires_action` refund is canceled (triggers the ledger reversal recompute). |

See [refunds.md](refunds.md).

## Disputes (module: `disputes`)

Carry the `Models\PaymentDispute`.

| Event | Fires when |
| --- | --- |
| `DisputeOpened` | A chargeback opens (`charge.dispute.created`), via `DisputeSync`. |
| `DisputeEvidenceDue` | A dispute's evidence deadline is approaching (dispatched by the `RemindDisputeEvidence` sweep). |
| `DisputeClosed` | A dispute is resolved (won / lost). |

## Customers & vault (modules: `customers`, `vault`)

| Event | Carries | Fires when |
| --- | --- | --- |
| `CustomerCreated` | `PaymentCustomer` | A gateway customer row is recorded for the first time (once per genuine INSERT, whichever convergent site observed it — API create or `customer.created` webhook). |
| `CustomerUpdated` | `PaymentCustomer` | A gateway customer's details change. |
| `CustomerDeleted` | `PaymentCustomer` | A gateway customer is deleted. |
| `PaymentMethodAttached` | `PaymentMethod` | A payment method is vaulted for the first time (attach op / `payment_method.attached` / the enriched save path). |
| `PaymentMethodDetached` | `PaymentMethod` | A vaulted payment method is removed. |
| `PaymentMethodUpdated` | `PaymentMethod` | A vaulted payment method's details change (e.g. Stripe auto-update). |

See [customers.md](customers.md) and [save-card.md](save-card.md).

## Connect (modules: `connected_accounts`, `transfers`)

| Event | Carries | Fires when |
| --- | --- | --- |
| `ConnectedAccountCreated` | `PaymentConnectedAccount` | A connected account row is recorded for the first time. |
| `ConnectedAccountUpdated` | `PaymentConnectedAccount` | A connected account's onboarding state changes (`account.updated`). |
| `ConnectedAccountReady` | `PaymentConnectedAccount` | An account becomes fully usable — `charges_enabled && payouts_enabled` flips false→true (fired **exactly once**). |
| `ConnectedAccountRestricted` | `PaymentConnectedAccount` | An account is restricted / requirements are due. |
| `ConnectedAccountDeauthorized` | `PaymentConnectedAccount` | An account deauthorizes the platform (`account.application.deauthorized`). |
| `TransferCreated` | `PaymentTransfer` | A platform → connected transfer is first recorded (API op or `transfer.created`). |
| `TransferReversed` | `PaymentTransfer` | A transfer is reversed (carries the updated cumulative reversal). |
| `PayoutReceived` | `PaymentPayout` (module: `payouts`) | A gateway settlement row is recorded/updated from a payout webhook. |
| `ApplicationFeeRefunded` | `$applicationFeeReference`, `$refundReference`, `Money $amount` (module: `fees`) | An application fee is refunded on a connected charge. |

See the [Connect docs](connect/onboarding.md) and
[connect/money-movement.md](connect/money-movement.md).

## Ingress & operational

| Event | Carries | Fires when |
| --- | --- | --- |
| `WebhookReceived` | `$gateway`, `NormalizedEvent` | **Synchronously, before** any transition — the moment a webhook is verified + normalized. The one event **not** dispatched after commit and **not** carrying a `PaymentRecord`; audit/observe raw ingress only. |
| `WebhookUnmatched` | `$gateway`, `$gatewayReference`, `$eventId` | A verified webhook arrived before its ledger row existed (the `202` race) — no dedupe slot consumed; the redelivery or reconcile poll applies it later. |

See [webhooks.md](webhooks.md).
