# Stripe (cards / 3-D Secure / hosted checkout / holds / Connect) — integration guide

Stripe is the package's **first** and **flagship** gateway (v1.0.0, extended through the
whole v2.0.0 wave series) and the **fullest-featured reference driver** — the one every
other gateway's `supports()` honesty is measured against. Where the four GCC/BNPL drivers
(Paymob / MyFatoorah / Tabby / Tamara) are honest hosted-checkout specialists that
**disclaim** most of the enum, `StripeGateway::supports()` is a blanket `return true`:
Stripe implements every capability the package can express, so it is the driver that
*proves* the "any flow, any option" claim.

Unlike the HTTP-only drivers, Stripe rides the **official `stripe/stripe-php` SDK** — a
`suggest` dependency pulled in on demand (§2), never forced into `vendor/`. The driver
exposes orchestration **primitives** only; the package's flows compose them. Each primitive
maps to a `StripeClient` call, catches `Stripe\Exception\ApiErrorException`, and rethrows
through `StripeErrorMapper` (§10); brick/money already yields integer minor units in
Stripe's expected shape (incl. 3-decimal KWD/BHD/OMR and zero-decimal JPY), so no bespoke
exponent handling lives in the driver.

Posture: **every capability true, everything reachable config-only.** Every flow, option,
customer/vault op, save-card, refund-lifecycle op, and full Stripe Connect marketplace
(direct / destination / separate charges + transfers + payouts) is reachable with **only**
config + the `Payments` facade + `payments:install` (+ the opt-in stubs) — **no application
PHP** beyond the one browser payment-initiation touchpoint that is app code *by design*
(§12). Signature failures, unmapped statuses, and misconfiguration all fail **loud**, never
silent.

---

## 1. Capability table (the honest `supports()`)

`StripeGateway extends nothing — it implements` `GatewayDriver, ManagesCustomers,
SupportsConnectedAccounts, SupportsConnectedAccountScoping, SupportsPayouts,
SupportsRefundManagement, SupportsSetupIntents, SupportsTransfers`. `supports(Capability)`
returns **`true` for every case** — the notes below say *how each is reached config-only*.

| `Capability` | Supported | How it is reached (primitive → flow / facade) |
|---|---|---|
| `HostedCheckout` | ✅ | `createCheckoutSession()` → `POST /v1/checkout/sessions` → `RedirectAction(url)` → the **`hosted_checkout`** flow (shipped as `pay_link`). |
| `CreateIntent` | ✅ | `createIntent()` → `POST /v1/payment_intents` → the **`payment_intent`** flow (`pay_now`), and the engine of `deposit_balance` + `recurring`. |
| `Authorize` | ✅ | `authorize()` → a PaymentIntent with `capture_method: manual` → the **`authorize_capture`** flow (`book_pay_later`). |
| `Capture` / `PartialCapture` | ✅ | `capture(ref, ?Money)` → `POST /payment_intents/{id}/capture` (a non-null `Money` sends `amount_to_capture`) → `Payments::capture($uuid, ?Money)`. |
| `Void` | ✅ | `void(ref)` → `POST /payment_intents/{id}/cancel` → `Payments::void($uuid)` (and the `ExpireHeldPayments` auto-void sweep). |
| `Refund` / `PartialRefund` | ✅ | `refund(ref, ?Money, ?reason)` → `POST /v1/refunds` → `Payments::refund($uuid, …)` (byte-stable one-shot). |
| `RefundManagement` / `CancelRefund` | ✅ | `createRefund` / `retrieveRefund` / `cancelRefund` / `listRefunds` (`SupportsRefundManagement`) → the v2 lifecycle sub-manager `Payments::refunds()` (row-first `uuid7`). |
| `ThreeDSecure` | ✅ | The `sca` flow param → `request_three_d_secure: 'any'` on the PaymentIntent/SetupIntent; SCA finishes **client-side** with the `client_secret` the confirm-kit consumes (§6, §11). |
| `OffSession` | ✅ | `setup_future_usage: off_session` (+ `off_session: true` when confirming) → the engine of `deposit_balance`, `recurring`, and every saved-PM off-session charge. |
| `SetupIntent` | ✅ | `createSetupIntent` / `confirmSetupIntent` / `retrieveSetupIntent` (`SupportsSetupIntents`) → the **`save_card`** flow (`$0` row, keyed on the `seti_`) via `Payments::customers()->saveCard()`. |
| `ManageCustomers` | ✅ | Full customer + payment-method surface (`ManagesCustomers`) → `Payments::customers()`. **PLATFORM-ONLY** in v2.0.0 (a connected-account context is rejected — §12). |
| `Webhooks` | ✅ | `parseWebhook()` (main stream) + `parseConnectWebhook()` (Connect stream) — SDK signature verify **with tolerance** (§5). |
| `NativeIdempotency` | ✅ | The `Idempotency-Key` header, forwarded only when the manager's key is non-empty; the frozen follow-up primitives additionally send a **deterministic** key (§9). |
| `NativeEventDedup` | ✅ | Stripe supplies a stable `evt_` id on every webhook — passed through verbatim as `NormalizedEvent::$eventId` (no `Support\EventDedup` synthesis). |
| `ConnectedAccounts` | ✅ | Account CRUD + hosted onboarding/login links (`SupportsConnectedAccounts`) → `Payments::connect()`. |
| `DirectCharge` / `DestinationCharge` | ✅ | `applyConnect()` folds `$ctx->connect` into `createIntent`/`authorize` (Wave 4) → the builder verbs `->directTo()` / `->onBehalfOf()` / `->transferGroup()`. |
| `Transfers` | ✅ | `createTransfer` / `reverseTransfer` / `retrieveTransfer` / `listTransfers` (`SupportsTransfers`) → `Payments::connect()->transfer()` (the separate-charge money leg). |
| `Payouts` | ✅ | `createPayout` / `listPayouts` / `retrievePayout` + `refundApplicationFee` / `listApplicationFees` (`SupportsPayouts`) → `Payments::connect()`. |

> **What "every capability true" means.** `supports()` is unconditionally `true`, so the
> per-op capability gates in the driver (`requireTransfers()`, `requirePayouts()`,
> `requireConnectedAccounts()`, `guardCustomerOp()`) never throw `UnsupportedCapability`
> **for Stripe** — they exist only to keep the interface contract explicit and honest for
> lesser drivers. A flow's `requiredCapabilities()` are still checked against `supports()`
> at **boot** (`ConfigValidator`), so a misconfigured flow fails on deploy, not on a live
> charge — Stripe simply passes every check.

---

## 2. Configuration & install

```bash
php artisan payments:install --gateway=stripe   # env keys + core migrations + webhook route + notes
```

The Stripe block ships **uncommented and active** in `config/payments.php` (it is gateway
#1 — the four GCC drivers ship commented as opt-in templates):

```php
'stripe' => [
    'driver' => \Gulf\Payments\Gateways\Stripe\StripeGateway::class,
    'secret' => env('STRIPE_SECRET'),               // sk_... — every server call
    'publishable' => env('STRIPE_KEY'),             // pk_... — client-side confirm (Stripe.js)
    'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),   // whsec_... — the MAIN webhook stream
    'api_version' => env('STRIPE_API_VERSION'),     // blank ⇒ the driver's pinned version
    'timeout' => env('STRIPE_TIMEOUT', 30),
    // Marketplace only: the SEPARATE signing secret for the /connect webhook stream.
    'connect' => [
        'webhook_secret' => env('STRIPE_CONNECT_WEBHOOK_SECRET'),
    ],
],
```

| Env key | Role |
|---|---|
| `STRIPE_SECRET` | The `sk_...` secret key — every server-side call. **Environment is the key prefix** (`sk_test_` vs `sk_live_`); there is no `test_mode` flag. |
| `STRIPE_KEY` | The `pk_...` publishable key — used **client-side** by the confirm kit's Stripe.js adapter, not by the driver's server calls. |
| `STRIPE_WEBHOOK_SECRET` | The `whsec_...` signing secret of your **main** webhook endpoint. Empty ⇒ the verifier fails **closed** (`no_webhook_secret_configured`, §5). |
| `STRIPE_CONNECT_WEBHOOK_SECRET` *(Connect only)* | The **DISTINCT** signing secret of a **second**, Connect webhook endpoint. Blank ⇒ the `POST {prefix}/stripe/connect` route **never registers**. Surfaced by the installer only when the `connected_accounts` module is on. |
| `STRIPE_API_VERSION` *(optional)* | Overrides the driver's pinned version. Blank ⇒ `StripeGateway::API_VERSION` (`2025-08-27.basil`). Unpinned drivers break silently when Stripe rotates an account default — this constant is the single pin. |
| `STRIPE_TIMEOUT` *(optional)* | Request + connect timeout (seconds, default `30`), applied to the shared cURL client. |

`StripeConfig` is an immutable typed view built via `fromArray()` at **resolve time**, so a
tenancy package can override credentials per-request before the driver is built. The webhook
`tolerance` lives under the top-level `webhooks` block (default `300s`) and is folded into
`StripeConfig` by the provider.

### The SDK requirement (`stripe/stripe-php`) — and the v2.5.1 auto-install offer

The driver requires **`stripe/stripe-php:^16.0`**. It is **NOT** in the package's own
`require` — the constructor's `guardSdk()` throws `GatewaySdkMissing::for('stripe',
'stripe/stripe-php', '^16.0')` if the SDK is absent, so a project that never selects Stripe
never drags it into `vendor/` (this is exactly what keeps the four HTTP-only gateways
zero-dependency).

As of **v2.5.1**, `payments:install --gateway=stripe` closes the last manual step: in an
**interactive** run it detects the missing SDK and — behind a **confirm** — runs
`composer require stripe/stripe-php:^16.0` **for you** (streaming composer's output), instead
of only printing the line. The version constraint is passed as an argv array, so a
`^`-prefixed constraint is never shell-interpreted (incl. on Windows). CI / `--no-interaction`
/ `--dry-run` keep the **safe instruct-only** path (they never shell out), and declining the
prompt still surfaces the exact command to run yourself. `install()` itself never shells out.

---

## 3. Supported flows (all light up config-only)

Every shipped flow is wired to Stripe out of the box — point a `flows.*` block's `gateway`
at `stripe`, or use one of the six shipped entries. No custom strategy class is ever needed.

| Flow (config key) | Strategy | Stripe primitive(s) | What it does |
|---|---|---|---|
| `pay_now` | `payment_intent` | `createIntent()` | Create + confirm a PaymentIntent. `params.confirmation` picks `automatic` (sync `Succeeded`) vs `manual`/`webhook`/`poll` (return the `client_secret`, terminal state arrives later). |
| `book_pay_later` | `authorize_capture` | `authorize()` → `capture()` / `void()` | A `capture_method: manual` hold (`RequiresCapture`, funds held not charged); capture on fulfilment or auto-void at `expires_at`. |
| `deposit_balance` | `deposit_balance` | `createIntent()` (off-session) | Charge a deposit now saving the PM (`setup_future_usage: off_session`); settle the balance later off-session (two charges, one row). |
| `pay_link` | `hosted_checkout` | `createCheckoutSession()` | Redirect to Stripe Checkout / a pay-by-link page; confirm asynchronously via webhook. `params.mode` ∈ `payment | setup | subscription`. |
| `subscription` | `recurring` | `createIntent()` (off-session) | First period charged off-session-saving the PM; renewals charged by `SettleDueSubscriptions` (needs the `subscriptions` module). |
| `save_card` | `save_card` | `createSetupIntent()` | Tokenize a card against a customer with **no money movement** (`$0` row, keyed on the `seti_`); via `Payments::customers()->saveCard()`. |

Each flow declares `requiredCapabilities()` (e.g. `authorize_capture` needs
`Authorize + Capture + Void`; `save_card` needs `SetupIntent + OffSession`) — all satisfied
by Stripe's blanket `supports()`.

---

## 4. Amounts, the reference model & idempotency

### Amounts — brick/money integer minor units

Every amount is `Money::minorUnits()` (an integer) with the currency lower-cased — Stripe's
exact expected shape, including 3-decimal (KWD/BHD/OMR) and zero-decimal (JPY) currencies,
with **no bespoke exponent handling** in the driver (brick/money's ISO-4217 table is the
precision source of truth). The `wrap*` helpers read amounts back via `Money::ofMinor()`:
`amount_capturable` → `amountAuthorized`; `amount_received` → `amountCaptured`;
`amount_refunded` → `amountRefunded`.

### Single-axis `pi_` reference

The ledger row is keyed on the PaymentIntent id (`pi_...`) and the webhook parser normalizes
**every** payment-class object to that `pi_` (a `charge.*` / `refund.*` / `dispute.*` object
carries a `payment_intent` field), so the ledger keys consistently across event shapes. The
non-PaymentIntent objects key on their own id and are routed around the payment-matching
pipeline by `WebhookController`'s side branches:

| Object | Reference | Routing |
|---|---|---|
| `payment_intent` | own `pi_` | mainline transitioner |
| `setup_intent` (save_card) | own `seti_` | mainline (`findByReference(seti_)` matches the `$0` row) |
| `checkout.session` with no `payment_intent` | own `cs_` | mainline; **upgraded `cs_ → pi_`** on completion |
| `charge` / `refund` / `dispute` | parent `pi_` | mainline (charge.refunded) or the refund/dispute **side branch** |
| `customer` / `payment_method` | own `cus_` / `pm_` | Customer/Vault **side branch** (never the transitioner) |
| `payout` / `transfer` | own `po_` / `tr_` | Payout/Transfer **side branch** |

`occurredAt` comes from the event's own `created` timestamp — the monotonic guard against
out-of-order delivery.

### Idempotency — non-empty header + deterministic follow-up keys

Per-request options carry an `idempotency_key` **only when the manager's key is non-empty**
(idempotency disabled ⇒ `''` ⇒ the header is omitted entirely). Because the frozen
`capture` / `void` / `refund` signatures carry no caller key, those primitives (and the
Wave-5 money-movement ops) send a **deterministic** key derived from the operation +
reference + amount, so a retried/concurrent duplicate is deduped by Stripe rather than
double-acting on real money:

| Op | Deterministic key shape |
|---|---|
| capture | `cap:{ref}:{minor|full}` (`cap:{acct}:…` when connected-scoped) |
| void | `void:{ref}` (`void:{acct}:…` when scoped) |
| refund (frozen) | `refund:{ref}:{minor|full}:{reason}` |
| transfer | `transfer:{destination}:{minor}:{group}` |
| reverse transfer | `reverse:{ref}:{minor|full}` |
| payout | `payout:{acct}:{minor}` |
| application-fee refund | `appfeerefund:{ref}:{minor|full}` |
| confirm setup intent | `seti_confirm:{ref}:{pm}` |

> **Accepted limitation (frozen primitive).** Two **distinct** partial refunds/captures of
> the **same** amount+reason on the same intent share a key, so Stripe dedupes the second.
> The escape is to vary the amount/reason — or, for refunds, use the v2 sub-manager
> `Payments::refunds()`, whose **row-first `uuid7`** idempotency lets two identical partial
> refunds both land (see [docs/refunds.md](../refunds.md)).

---

## 5. Webhook verification — SDK signature with tolerance (main + connect streams)

`StripeWebhookParser` verifies via the SDK's own `Stripe\Webhook::constructEvent($payload,
$signature, $secret, $tolerance)` — the canonical HMAC-SHA256-over-`t.payload` scheme with a
timestamp **tolerance** (default `300s`, from `webhooks.tolerance`). **There is no
hand-rolled crypto** — the SDK is the verifier.

- **Fail-closed on an empty secret.** A `null`/empty secret throws
  `WebhookSignatureException::for('stripe', 'no_webhook_secret_configured')` **before** any
  verify — the same fail-closed posture the four GCC drivers adopt.
- The `Stripe-Signature` header is read case-insensitively over Laravel's header bag.
- A bad signature (`SignatureVerificationException`) or an unparseable body
  (`UnexpectedValueException` → `invalid_payload`) becomes a `WebhookSignatureException` the
  ingress turns into **`400`**, state untouched. An unrecognized/irrelevant event type →
  `null` → the ingress **200-ignores** it.

### Two separate streams — main vs Connect

| Stream | Route | Secret | Parser |
|---|---|---|---|
| Main | `POST /payments/webhook/stripe` | `STRIPE_WEBHOOK_SECRET` | `parse()` → `parseWebhook()` |
| Connect (marketplace) | `POST /payments/webhook/stripe/connect` | `STRIPE_CONNECT_WEBHOOK_SECRET` (**distinct**) | `parseConnect()` → `parseConnectWebhook()` |

`parseConnect()` verifies against the **connect** secret only and carries the event's
top-level `account` (the `acct_`) onto `NormalizedEvent::$connectedAccountId`, which the
connect ingress folds into an **acct-prefixed** dedupe key (`"$acct:$evt"`) — so the same
`evt_` id under two accounts never collides, with **zero core migration**. Only
`account.updated` / `account.application.deauthorized` are normalized (routed to
`ConnectedAccountSync`); every other `account.*` subtype returns `null` (a clean 200-ignore).
The `/connect` route stays **unregistered** until the distinct secret is set — the installer
emits the two extra wiring notes only when the `connected_accounts` module is on.

### Handled event types (`fromEventType`)

`payment_intent.succeeded|processing|payment_failed|requires_action|amount_capturable_updated|canceled`,
`checkout.session.completed|expired`, `charge.refunded`, `charge.refund.updated`,
`refund.created|updated|failed`, `charge.dispute.created|updated|closed`,
`payout.paid|failed|updated`, `transfer.created|reversed|updated`,
`setup_intent.succeeded|setup_failed|requires_action|canceled|processing`,
`customer.created|updated|deleted`, `payment_method.attached|detached|automatically_updated`.
Anything else falls to `null` (200-ignored). Refund/dispute/payout/transfer/customer/PM
events carry a **nominal placeholder** status because `WebhookController` routes them to a
**side branch** (RefundSync / DisputeSync / PayoutSync / TransferSync / CustomerSync /
VaultSync) instead of the transitioner — only `charge.refunded` still moves the refund ledger
through the transitioner. `setup_intent.created` is **deliberately omitted** (like
`payment_intent.created`) so a `save_card` row is not advanced past `Created` before
confirmation.

---

## 6. The return channel — webhook-authoritative (no `SupportsReturnConfirmation`)

**Stripe does NOT implement `Contracts\SupportsReturnConfirmation`** — a deliberate,
honest difference from the BNPL drivers (Tabby / Tamara), whose browser return is a
retrieve-confirmed integrity signal. For Stripe:

- **`hosted_checkout` (`pay_link`):** the `success_url` / `cancel_url` point at **your own
  app pages** — the package registers **no** landing routes. Money-truth flows **only** via
  the webhook: `checkout.session.completed` → `Processing` (money **not** yet moved) →
  `payment_intent.succeeded` → `Succeeded`; `checkout.session.expired` → `Expired`.
- The generic return-URL ingress (`GET {prefix}/{gateway}/return`, enabled by
  `webhooks.return_url_enabled`) returns **`404` for `stripe`** because the driver does not
  implement the return interface — that route is for redirect-first gateways (Tap/PayTabs/
  PayPal-style), not Stripe.
- **Client-present SCA** (`pay_now` / `save_card` with 3DS) is finished **client-side** with
  the `client_secret` (`RedirectAction`), driven by the confirm kit + the Stripe.js adapter
  — not a redirect back to a package route. See §11.

---

## 7. Connect / marketplace (the full surface)

Stripe is the only driver with a marketplace surface, all reachable via `Payments::connect()`
+ the charge-model builder verbs (opt-in `connected_accounts` / `transfers` schema modules).

### Charge models (Wave 4) — same PaymentIntent lifecycle, runtime params

`applyConnect()` folds a trailing-nullable `FlowContext.$connect` into the **frozen**
`createIntent()` / `authorize()` primitives — a charge with **no** connect verb is
**byte-identical** to a platform charge (the no-connect path emits identical params + key).

| Model | Builder verb | Stripe params | Where the `pi_` lives |
|---|---|---|---|
| **Direct** | `->directTo($acct, $fee)` | `application_fee_amount` + **`Stripe-Account` header** | ON the connected account |
| **Destination** | `->onBehalfOf($acct, transferTo:, fee:)` | `transfer_data[destination]` (+ optional `amount`) + `on_behalf_of` + `application_fee_amount` (+ optional `transfer_group`); **no header** | on the PLATFORM |
| **Separate** | `->transferGroup($group)` | `transfer_group` tag only; **no header** | on the PLATFORM (move funds via `connect()->transfer()`) |

A **direct** charge persists `payments.connected_account_id` (opt-in module column) and the
driver's **one-shot `forConnectedAccount()` scope** (Wave 4.1) replays the `Stripe-Account`
header on the next `capture` / `void` / `refund` / `retrieve` (the scope is consumed **and
reset** even on exception, so a singleton driver can never strand a prior charge's scope).
The `Stripe-Account` id is always a **header on the platform api_key** — never a swapped
secret. A flow carrying a `connect` block **fails at boot** if the driver disclaimed
`DirectCharge`/`DestinationCharge` (Stripe never does).

### Money movement + payouts (Wave 5)

```php
use Gulf\Payments\Data\{Money, TransferRequest};

$tr = Payments::connect()->transfer(new TransferRequest(
    amount: Money::of('90.00','USD'), currency: 'USD',
    destinationAccount: 'acct_seller', transferGroup: 'order_9021',
));                                                             // platform → connected
Payments::connect()->reverseTransfer($tr->reference, Money::of('30.00','USD')); // DELTA
Payments::connect()->createPayout('acct_seller', Money::of('90.00','USD'));      // connected → bank
Payments::connect()->refundApplicationFee('fee_123', Money::of('10.00','USD'));
```

- `reverseTransfer()` creates the reversal **then re-reads the parent transfer** so the
  envelope carries the updated cumulative `amount_reversed` (`TransferSync` derives the DELTA).
- `createPayout()` rides the `Stripe-Account` header on the platform key.
- **Empty-account guard (money-safety):** `createPayout('', …)` / a `''` transfer destination
  **throw** — an empty ref would silently run on the **platform** balance.

Full guides: [docs/connect/onboarding.md](../connect/onboarding.md),
[docs/connect/choosing-a-charge-model.md](../connect/choosing-a-charge-model.md),
[docs/connect/money-movement.md](../connect/money-movement.md),
[docs/connect/refunds-on-connect.md](../connect/refunds-on-connect.md),
[docs/connect/webhooks.md](../connect/webhooks.md).

---

## 8. Customers, the vault & save-card

`Payments::customers()` (Wave 2, opt-in `customers` / `vault` modules) rides the OPTIONAL
`ManagesCustomers` side-interface — the frozen `GatewayDriver` is untouched. Full customer
CRUD + search + a payment-method vault (`attach` fills brand/last4/exp/fingerprint via
`wrapPaymentMethod`, closing the v1 vault-null caveat); `setDefault` writes
`invoice_settings.default_payment_method` (Stripe's only durable default).

- **PLATFORM-ONLY (v2.0.0).** `guardPlatformOnly()` rejects a non-null connected-account
  context on any customer op with a clear `GatewayConfigurationException` — Connect-customer
  support is deferred to v2.1. This is a real config-only gap, noted in §12.
- **`save_card`** uses `createSetupIntent` (a `$0` PaymentIntent is invalid on Stripe): a
  `$0` row keyed on the `seti_`, traversing only pre-existing state-machine edges
  (`Created → RequiresAction/Processing → Succeeded`), firing the distinct **`CardSaved`**
  (never `PaymentSucceeded`) so `isPaid()` / `->onSucceeded` never treat it as a charge.

Full guides: [docs/customers.md](../customers.md), [docs/save-card.md](../save-card.md).

---

## 9. Error mapping (`StripeErrorMapper`)

Translates `Stripe\Exception\*` into the package hierarchy, holding the load-bearing
**decline-vs-transport** split. Every mapped exception preserves the Stripe request-id +
error code in its context bag (redact before logging) and chains the original as `previous`.

| Stripe exception | → Package exception | Retry? |
|---|---|---|
| `CardException` (declines) | `PaymentDeclinedException` (carries `declineCode` + `providerCode`) | **MUST NOT** |
| `RateLimitException` | `GatewayUnavailableException` (`rate_limited`) | retryable, same key |
| `ApiConnectionException` | `GatewayUnavailableException` (`connection_error`) | retryable |
| `IdempotencyException` | `IdempotencyConflictException` | — |
| `AuthenticationException` / `PermissionException` | `GatewayConfigurationException` | no |
| `InvalidRequestException`, 429 / 5xx | `GatewayUnavailableException` (`server_error`) | retryable |
| `InvalidRequestException`, other | `GatewayConfigurationException` | no |
| any other `ApiErrorException`, 5xx/429 vs other | `GatewayUnavailableException` vs `GatewayConfigurationException` | per status |

> **Ordering note.** `RateLimitException extends InvalidRequestException`, so it is matched
> **before** the generic `InvalidRequest` branch. `isRetryableHttpStatus()` is `≥ 500 || 429`.

---

## 10. Status mapping (`StripeStatusMapper`)

Four exhaustive `match` tables; an unknown native token throws **`UnmappedGatewayStatus`**
rather than defaulting — a silently guessed state is worse than a loud failure.

| Source | Native → `PaymentStatus` |
|---|---|
| **PaymentIntent** | `requires_payment_method`/`requires_confirmation` → `Created`; `requires_action` → `RequiresAction`; `processing` → `Processing`; `requires_capture` → `RequiresCapture`; `succeeded` → `Succeeded`; `canceled` → `Canceled` |
| **SetupIntent** (save_card) | as PaymentIntent **minus** `requires_capture` (a SetupIntent moves no money) |
| **Checkout Session** | `open` → `Processing`; `complete` → `Processing` (**deliberately non-terminal** — money-truth is `payment_intent.succeeded`); `expired` → `Expired` |
| **Event type** | see §5 (the mainline + side-branch nominal placeholders) |

`checkout.session.completed → Processing` is intentional: the hosted page finishing is **not**
the money moving — the linked `payment_intent.succeeded` is. This matches the "hosted-step-
done, awaiting confirmation" vocabulary shared with MyFatoorah `PENDING` and Paymob `pending`.

---

## 11. The zero-code "any flow, any option" story

Stripe is the driver that makes the headline promise literal. **Every** capability is reached
with only **config + the `Payments` facade + `payments:install` (+ opt-in stubs)** — no
application PHP:

- **Any flow** — the six shipped flows all bind to Stripe in config; duplicate/rename freely
  or point a new `flows.*` block at any strategy. Sub-modes are config `params`
  (`confirmation`, `capture`, `mode`, `usage`, `settle`, …).
- **3-D Secure, config-only** — `params.sca: 'any'` forces `request_three_d_secure: 'any'`;
  `'required'` (or omitted) leaves Stripe's automatic engine to decide. The **only** 3DS knob,
  shared by `payment_intent` and `save_card` — no custom gateway.
- **Any option, config-only** — the reserved **`gateway_options`** passthrough (config
  `params.gateway_options` or the facade `->withGatewayOptions([...])`, builder wins on
  conflict) merges verbatim into the outgoing PaymentIntent / Checkout Session / SetupIntent
  payload: `statement_descriptor`, `receipt_email`, `payment_method_types`,
  `allow_promotion_codes`, `customer_email`, etc. **Protected, driver-owned keys** (`amount`,
  `currency`, `metadata.pkg_idem`, the connect/idempotency scoping) are re-asserted, so a
  passthrough can never hijack the money or the ledger key.
- **Follow-ups are facade calls** — `Payments::capture/void/refund/settleBalance/
  chargeSubscription`, `Payments::refunds()`, `Payments::customers()`, `Payments::connect()`.
- **The frontend, code-free** — enable + gate the status endpoint, `vendor:publish
  --tag=payments-frontend` (ships `confirm.js`, `<x-payments::confirm>`, and the opt-in
  `stripe-confirm.js` adapter binding `confirmCardPayment`/`confirmCardSetup`).

Unlike the BNPL drivers, Stripe needs **no** `defaults` config block — `FlowContext` already
carries everything a PaymentIntent/Checkout Session requires, so Stripe's zero-code claim is
the **strongest** of the five (pure config, no one-time defaults block).

---

## 12. Limitations & genuine zero-code gaps (loud, not papered over)

1. **Browser payment-INITIATION is app code by design.** The one browser touchpoint that is
   *not* pure config is **creating** a charge from a browser — the amount must come from a
   server-authoritative record, never the client. `payments:install --gateway=stripe --stubs`
   publishes `app/Http/Controllers/Payments/CheckoutController.php` (+ its route), which you
   **bind to your own order/invoice model**. This is a deliberate money-safety boundary,
   identical across all five gateways, not a Stripe shortfall. Server-side charges
   (`Payments::flow('pay_now')->charge(...)->execute()` from your own code/jobs) need none of
   this.
2. **No return-URL confirmation for Stripe.** Stripe does not implement
   `SupportsReturnConfirmation`; `hosted_checkout` confirmation is **webhook-only** and the
   `GET {prefix}/stripe/return` route 404s (§6). A webhook endpoint (or the reconcile poll if
   `webhooks.enabled=false`) is therefore **required** for hosted checkout to reach `Succeeded`.
3. **Connect-scoped customer ops rejected (v2.0.0).** `Payments::customers()` is
   platform-only; a connected-account context throws `GatewayConfigurationException`
   (deferred to v2.1). Vaulting a card **on** a connected account is not yet reachable
   config-only.
4. **`createPayout()` sends no idempotency key (v2.0.0).** A retried payout is a
   double-payout hazard — reconcile via `listPayouts()` before retrying (an optional caller
   key is planned for v2.1). Transfers/reversals/app-fee-refunds **do** send deterministic keys.
5. **Same-amount partial refund/capture on the frozen primitive** dedupes the second call
   (§4) — use `Payments::refunds()` (row-first `uuid7`) for two identical partial refunds.
6. **Everything else is reachable** — any raw primitive not surfaced by a flow/sub-manager
   is still callable via `Payments::gateway('stripe')->…` (a raw-driver escape hatch, one
   line, never a custom gateway class).

---

## 13. Testing

Every Stripe test is **network-free** (the Stripe SDK's `StripeClient` is faked / the HTTP
client stubbed) and every webhook callback carries a **genuinely-signed** `Stripe-Signature`
(never a hand-pasted signature), exercising the real `Webhook::constructEvent` tolerance path:

- `tests/Feature/Conformance/` — the inherited `DriverConformanceTest` kit: the reference
  round-trip (`pi_`/`seti_`/`cs_`), status-mapping totality, and the signature/dedupe
  contract.
- The flow feature tests drive each shipped flow end-to-end through the real plumbing:
  `pay_now` (sync + SCA), `book_pay_later` (authorize → capture/partial → void/auto-void),
  `deposit_balance` (deposit → settle), `pay_link` (redirect → `checkout.session.completed`
  → `payment_intent.succeeded`), `save_card` (`seti_` → `CardSaved`), and the Connect waves
  (direct/destination/separate charges, transfers, reversals, payouts, refunds-on-connect).
- The unit locks cover `Stripe{Config,StatusMapper,ErrorMapper,WebhookParser,Installer}` —
  the API-version pin, the loud `UnmappedGatewayStatus`, the decline-vs-transport split, the
  fail-closed empty-secret, and the `cs_ → pi_` reference upgrade.

See [docs/testing.md](../testing.md) for the package-wide testing fake (`Payments::fake()`).
