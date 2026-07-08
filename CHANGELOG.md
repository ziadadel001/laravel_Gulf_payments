# Changelog

All notable changes to `gulf/payments` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.0] — Unreleased

The first stable release: a complete configuration-driven, multi-gateway
payment orchestration platform for Laravel, with Stripe as gateway #1 — the
fluent builder, five reference flows, an opt-in universal data model, business
presets, model traits, a frontend confirm kit, a full diagnostics/scaffolding
CLI, and a first-class testing fake. 375+ tests.

### Added

#### Public API

- `Payments` facade (and singular `Payment` alias) as the entrypoint:
  `flow()`, `charge()`, `forSubject()`, `find()`, `gateway()`, `extend()`,
  `registerFlow()`, `fake()`.
- Fluent `PendingPaymentBuilder` (`charge` / `hold` / `deposit` / `balance`,
  `expiresIn`, `settleBalanceAfter`, `for`, `customer`, `paymentMethod`,
  `currency`, `idempotencyKey`, `metadata`, `returnUrl` / `cancelUrl`, `via`,
  `recurEvery`, `withLineItems`, the `on*` sugar, `execute`) returning a
  `PendingPayment` result object.
- Manager operations: `capture()`, `void()`, `refund()`, `settleBalance()`,
  `chargeSubscription()`.

#### Flows (Stripe)

- `pay_now` (`payment_intent`) — charge now; `automatic` vs `manual`/`webhook`/
  `poll` confirmation.
- `book_pay_later` (`authorize_capture`) — authorize a hold; capture via
  `Payments::capture()` or auto-void via `ExpireHeldPayments`.
- `deposit_balance` (`deposit_balance`) — charge a deposit and save the PM
  off-session; settle the balance via `Payments::settleBalance()` or
  `SettleDueBalances`, with a linked `Failed` child row on a hard decline and
  an opt-in settlement retry ceiling.
- `hosted_checkout` (`hosted_checkout`, shipped as the `pay_link` flow) —
  redirect to a gateway-hosted page (Stripe Checkout / pay-by-link);
  `checkout.session.completed` → `Processing`, `payment_intent.succeeded` →
  `Succeeded`, `checkout.session.expired` → `Expired`.
- `subscription` (`recurring`) — the first off-session-saving charge of a
  recurring subscription; renewals are a manager operation
  (`chargeSubscription()`), not a flow re-run.

#### Core engine

- `GatewayDriver` primitives contract (`createIntent`, `createCheckoutSession`,
  `authorize`, `capture`, `void`, `refund`, `retrieve`, `parseWebhook`,
  `supports`), plus `Gateways\AbstractGateway` — a base that throws
  `UnsupportedCapability` for any primitive a driver doesn't implement, mixing
  in HTTP/retry, money-conversion and idempotency-forwarding plumbing.
- `PaymentFlow` strategy contract (+ optional `DescribesParams` for
  introspectable param schemas, surfaced by `payments:flows`); flows compose
  primitives.
- One canonical `PaymentStatus` enum (`Succeeded` non-terminal) plus a
  `PaymentStateMachine` whose transition table covers every case, and a
  `PaymentTransitioner` that writes status + amount ledger and emits domain events
  after commit.
- `Money` value object wrapping `brick/money` (3-decimal KWD/BHD/OMR, zero-decimal
  JPY correctness; no hand-rolled exponent tables).
- Owned `payments` ledger (amount ledger + additive nullable flow columns +
  self-referencing `parent_id`) behind a swappable `PaymentRepository`, and a
  `payment_webhook_events` dedupe table (unique `(gateway, event_id)`).
- DB-unique idempotency (single-column unique on `idempotency_key`, tenant-
  namespaced by the manager) with per-attempt and deterministic
  (`sub:<uuid>:p<period>:r<retry>`) keys for off-session retries and renewals.
- `Models\Payment` query scopes: `nonTerminal`, `stuck`, `expiringSoon`,
  `dueForSettlement`, `forSubject`, `failedChildrenOf` — the same definitions
  `payments:doctor` and the scheduled jobs use internally.
- An opt-in settlement retry ceiling (`config('payments.settlement.*')`)
  bounding off-session retries for deposit balances and subscription dunning,
  firing `PaymentBalanceSettlementExhausted` on exhaustion.

#### Stripe driver

- `StripeGateway` implementing every primitive, with a pinned API version and an
  SDK-missing guard (`GatewaySdkMissing` carrying the exact composer line).
- Exhaustive `StripeStatusMapper` / `StripeErrorMapper` (unknown status →
  `UnmappedGatewayStatus`, never a silent default) and `StripeWebhookParser`
  (signature + tolerance verification, `pi_...` reference normalization).

#### Webhooks & return-URL ingress

- Single ingress route `POST /payments/webhook/{gateway}`, registered only when
  `webhooks.enabled`. Verify → dedupe → advance → commit → emit: `400` on bad
  signature, `202` (no dedupe consumption) on webhook-before-initiate, `200`
  duplicate, stale/out-of-order no-op, dedupe slot consumed only on an applied
  transition.
- Opt-in `GET {prefix}/{gateway}/return` (`webhooks.return_url_enabled`) for
  redirect-first gateways, running the same verify → dedupe → advance →
  commit → emit pipeline through `WebhookController::return()`. `404` for a
  driver not implementing `Contracts\SupportsReturnConfirmation`.

#### Scheduling

- `ExpireHeldPayments`, `SettleDueBalances`, `ReconcilePendingPayments` (the
  poll safety net that heals the `202` race and drives confirmation when
  webhooks are disabled), `SettleDueSubscriptions` (recurring renewals + the
  dunning ladder), and `RemindDisputeEvidence` (evidence-deadline reminders).
- Optional auto-registration via `config('payments.schedule.auto_register')` +
  `Support\ScheduleRegistrar`, with a shared queue/connection and per-job cron
  overrides; the subscription and dispute-reminder sweeps only auto-register
  when their respective schema module is enabled.

#### Events

- Lifecycle: `PaymentInitiated`, `PaymentRequiresAction`, `PaymentProcessing`,
  `PaymentAuthorized`, `PaymentCaptured`, `PaymentSucceeded`, `PaymentFailed`,
  `PaymentCanceled`, `PaymentExpired`, `PaymentRefunded`,
  `PaymentPartiallyRefunded`, `PaymentDisputed`, `PaymentBalanceCharged`,
  `PaymentBalanceSettlementExhausted`, `PaymentTransitionRejected` — all
  dispatched after commit.
- Ingress/audit-only: `WebhookReceived`, `WebhookUnmatched`.
- Opt-in-module: `DisputeOpened`, `DisputeClosed`, `DisputeEvidenceDue`,
  `RefundCreated`, `PayoutReceived`, `ReconcileRepaired`.

#### Installer

- `php artisan payments:install` — publishes core config + migrations
  (idempotent), a Laravel Prompts multiselect of registered gateways, with
  `--gateway=*`, `--all` and `--dry-run`. The SDK step **instructs** the exact
  composer line and never shells out (CI-safe).
- `--with=<module>` / `--full` publish the opt-in universal-schema module
  migrations (standalone from gateway selection); an interactive run also
  offers a module multiselect.
- `--preset=<key>` prints a business-preset's config fragment as guidance —
  never writes PHP.

#### Business presets

- `Contracts\ConfigPreset` + `Support\PresetRegistry`, with six built-in
  presets (`ecommerce`, `saas`, `bookings`, `donations`, `invoicing`, `gulf`)
  merged as a config **floor**: preset defaults apply, then the app's actual
  customizations always win. Selected via `config('payments.preset')` /
  `PAYMENTS_PRESET`.

#### The opt-in universal schema

- Ten dual-gated modules (`config('payments.schema.<module>')` flag **and**
  the table existing, via `Support\SchemaFeatures`): customers, vault,
  refunds, disputes, line_items, ledger (Tier-A transaction audit), audit
  (status-transition timeline), payouts, fees, subscriptions. With every flag
  at its default the package runs on 2 tables and zero extra queries.
- `PendingPaymentBuilder::withLineItems()` (opt-in `line_items` snapshot) and
  opportunistic customer/vault upserts alongside the existing saved-PM
  recording.

#### Model traits

- `Concerns\HasPayments` (read: `payments()`, `payment()`, `paymentStatus()`,
  `isPaid()`, `isPaymentPending()`, `totalPaid()`, `totalRefunded()`),
  `Concerns\Payable` (write sugar: `pay()`, `holdPayment()`,
  `depositPayment()`), `Concerns\HasPaymentMethods` (vault reads:
  `paymentCustomers()`, `paymentMethods()`, `defaultPaymentMethod()`), and
  `Concerns\HasPaymentsConnection` (routes an optional-module model onto the
  configured payments connection).

#### Frontend confirm kit & status endpoint

- `config('payments.http.status_endpoint')` — an opt-in, disabled-by-default
  `GET {prefix}/{uuid}` JSON endpoint that hard-refuses to register without an
  auth guard in its middleware (auth is not ownership — `payments:doctor`'s
  `status_endpoint_auth` rule warns on the bare `['web','auth']` default).
- A zero-dependency `resources/js/confirm.js` (`confirmPayment()`/`autoBind()`)
  and a `<x-payments::confirm>` Blade component, published under the
  `payments-frontend` tag.

#### Diagnostics & tooling CLI

- `payments:doctor` (`--prod`, `--json`, `--strict`) — a network-free health
  check composed of pluggable `DoctorRule`s.
- `payments:flows` (`--flow=`, `--json`) — read-only flow/param/schema
  introspection.
- `payments:status {uuid}` (`--json`) — a read-only record inspector (ledger,
  expiry/balance, saved PM, parent/child linkage).
- `payments:webhook:listen` (`--gateway=`, `--url=`) — prints Stripe
  CLI/replay guidance; never spawns a process.
- `payments:config:diff` (`--json`) — report-only diff of the package's
  reference config against the app's published file; never writes.
- `payments:backfill-refunds` (`--dry-run`) — best-effort backfill of
  `payment_refunds` from retained webhook payloads.
- `payments:make:listener`, `payments:make:gateway`, `payments:make:flow` —
  scaffolding generators that print (never write) the config/registration
  lines the integrator still adds by hand.

#### Testing

- `Payments::fake()` (`FakePaymentManager`) running the real builder + flows +
  state machine against a network-free `FakeGatewayDriver`, with
  `assertInitiated`, `assertCaptured`, `assertVoided`, `assertRefunded`,
  `assertBalanceSettled`, `assertSubscriptionCharged`, `assertNothingCharged`,
  `recordedInitiations()`, a programmable driver, and `travel()` to jump the
  frozen test clock past a hold/balance/subscription deadline.
- `Gulf\Payments\Testing\DriverConformanceTest` — an inherited CI checklist
  every gateway driver (built-in or third-party) can extend.

#### Configuration & tooling

- `config/payments.php`: default flow, `preset`, `money`, `idempotency`,
  `webhooks` (+ `return_url_enabled`), `persistence`, `tenancy`, `schema.*`
  (10 modules), `logging`, `metrics`, `schedule` (+ auto-register), `doctor`
  thresholds, `validation.strict_params`, `settlement` retry ceiling,
  `http.status_endpoint`, `gateways.stripe`, and five `flows` — with the
  webhook-or-not and idempotency-or-not toggles.
- `ConfigValidator` boot-time flow↔capability validation, PII/PAN `Redactor`
  for logged payloads, a channel-routed `PaymentsLogger`, and a
  `Contracts\Metrics` seam (no-op by default).

### Requirements

- PHP `^8.3`, Laravel `^11.0 || ^12.0`.
- `brick/money`; `stripe/stripe-php` `^16.0` only when the Stripe gateway is used.
