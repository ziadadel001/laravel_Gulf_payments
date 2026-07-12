# Tamara (BNPL — KSA / UAE / Bahrain / Kuwait / Oman) — integration guide

Tamara is the package's **fifth and final** real gateway (v2.5.0) and the only one that
required an **additive shared-code change** — the **webhook-driven merchant-authorise
seam**. The customer is redirected to Tamara's hosted BNPL page and finishes there
(**`approved`**); then the *merchant* must fire an outbound
`POST /orders/{order_id}/authorise` — triggered by the **`order_approved` webhook**, not
the browser return — or the order wedges at `approved` and **expires at 72h**,
uncapturable. The package delivers that as a **post-commit, config-gated, queued
reactor** (`Listeners\AuthorizeApprovedOrder`), and only then does the payment land
**`RequiresCapture`**, capturable on fulfilment.

The driver is **additive and zero-new-dependency** — it rides `Concerns\SendsHttpRequests`
(the Laravel HTTP client) and the HS256 JWT verify is **hand-rolled** (no
`firebase/php-jwt`), so nothing is dragged into `vendor/` and the Stripe / Paymob /
MyFatoorah / Tabby paths stay byte-identical. The frozen `GatewayDriver` contract is
**untouched**, `NormalizedEvent` grows nothing, `WebhookController` / `PaymentTransitioner`
/ `ReconcilePendingPayments` are untouched. The **one** shared edit is a single additive
state-machine edge (§4).

Posture: `hosted_checkout` → `order_approved` lands **`Processing`** → the config-gated
queued reactor fires `POST /orders/{id}/authorise` → `order_authorised` lands
**`RequiresCapture`** → explicit `Payments::capture()` on fulfilment (cumulative) →
cancel-as-void (full, 409-in-approved surfaced distinctly) → post-capture refund
(increment) → a retrieve-confirmed browser return. Every disclaim is **loud**
(`supports()` honesty + `AbstractGateway`'s capability gate + a boot-time `ConfigValidator`
failure), never silent.

---

## 1. Capability table (the honest `supports()`)

`TamaraGateway extends AbstractGateway implements SupportsReturnConfirmation, SupportsOrderAuthorization`.

| `Capability` | Supported | Notes |
|---|---|---|
| `HostedCheckout` | ✅ | `createCheckoutSession()` → `POST /checkout` → redirect to `checkout_url`. Tamara's ONLY integration mode. |
| `Capture` / `PartialCapture` | ✅ | `POST /payments/capture` (order_id in the BODY) then a required `GET /orders/{id}`; cumulative `captured_amount`; auto-captures at 21 days. |
| `Void` | ✅ | `POST /orders/{id}/cancel` — a full cancel through the frozen no-amount `void()`; legal only while authorised, a `409` in `approved` is surfaced distinctly (§7). |
| `Refund` / `PartialRefund` | ✅ | `POST /payments/simplified-refund/{id}` — **post-capture only**; `comment` required. |
| `Webhooks` | ✅ | **Hand-rolled HS256 JWT (the `tamaraToken`)** — §5. |
| `SupportsReturnConfirmation` (side-interface, not a Capability) | ✅ | retrieve-confirmed browser return (§6). |
| **`SupportsOrderAuthorization`** (side-interface, not a Capability) | ✅ | `authorizeOrder()` → `POST /orders/{id}/authorise` — the authorise seam (§3). |
| **`Authorize`** | ❌ **DISCLAIMED** | The frozen `authorize(FlowContext)` is a **synchronous initiation-time** primitive; Tamara's authorise is **webhook-triggered, order-id-keyed, post-approval** — a *different shape*, expressed via the new side-interface (Tabby's disclaim precedent). Boot-rejects any `authorize_capture` / `book_pay_later` flow wired to tamara. |
| `CreateIntent` | ❌ | Hosted-only BNPL; no PaymentIntent surface. `pay_now` / `payment_intent` fail at **boot**. |
| `ThreeDSecure` / `OffSession` / `SetupIntent` / `ManageCustomers` | ❌ | No card-3DS / off-session / vault surface. |
| `NativeIdempotency` | ❌ | No `Idempotency-Key` header; correlation rides the driver-generated `order_reference_id`. |
| `NativeEventDedup` | ❌ | The webhook has no delivery id — the parser SYNTHESIZES a deterministic eventId via `Support\EventDedup` (§6). |
| `RefundManagement` / `CancelRefund` / `ConnectedAccounts` / `Transfers` / `Payouts` | ❌ | Not in Tamara's surface. |

### Why `Capability::OrderAuthorization` was **rejected**

`SupportsOrderAuthorization` is an **ingress/internal seam gated by `instanceof`** — exactly
like `SupportsReturnConfirmation` (WebhookController) and `SupportsConnectedAccountScoping`
(ReconcilePendingPayments), neither of which has a `Capability` case. Appending a new enum
case would force `StripeGateway::supports()` (a blanket `return true`) to silently **claim**
`OrderAuthorization` while not implementing the interface — a `supports()` **lie**, the exact
dishonesty the package forbids, and fixing it would mean editing the shipped Stripe driver
(forbidden). The `instanceof` check is the real and only gate.

`retrieve()` is implemented (not capability-gated). Calling any disclaimed primitive throws
`UnsupportedCapability`, and a flow that *requires* a disclaimed capability fails at **boot**,
not on a live charge.

---

## 2. Configuration

```bash
php artisan payments:install --gateway=tamara   # writes the TAMARA_* env keys + setup notes
```

Then uncomment the shipped `gateways.tamara` block in `config/payments.php`:

```php
'tamara' => [
    'driver' => \Gulf\Payments\Gateways\Tamara\TamaraGateway::class,
    'api_token' => env('TAMARA_API_TOKEN'),                  // Bearer on every call
    'notification_token' => env('TAMARA_NOTIFICATION_TOKEN'), // the HS256 tamaraToken secret
    'base_url' => env('TAMARA_BASE_URL', 'https://api-sandbox.tamara.co'), // prod: https://api.tamara.co
    'currencies' => ['SAR', 'AED', 'BHD', 'KWD', 'OMR'],    // the currency allow-list (CONFIG DATA)
    // THE SEAM flag — default TRUE (blank/absent stays true; an explicit false/0/no/off disables it)
    'auto_authorise' => \Gulf\Payments\Gateways\Tamara\TamaraConfig::resolveAutoAuthorise(env('TAMARA_AUTO_AUTHORISE')),
    'timeout' => env('TAMARA_TIMEOUT', 30),
    'defaults' => [ /* the one-time zero-code block — see §8 */ ],
],
```

| Env key | Role |
|---|---|
| `TAMARA_API_TOKEN` | The ONE Bearer token on every REST call (Partners Portal → API Token). |
| `TAMARA_NOTIFICATION_TOKEN` | The HS256 secret Tamara signs every webhook's `tamaraToken` JWT with. Empty ⇒ the verifier fails **closed** (§5). |
| `TAMARA_BASE_URL` | **Environment IS the host** (no `test_mode` flag). Blank ⇒ SANDBOX `https://api-sandbox.tamara.co`. Production ⇒ `https://api.tamara.co`, set **consciously**. All 5 GCC markets ship from the one host. |
| `TAMARA_AUTO_AUTHORISE` | The authorise-seam flag (§3). **Default-ON** — `true` unless explicitly `false`/`0`/`no`/`off`; a blank value stays **`true`**. The installer writes `true`. |

### `auto_authorise` defaults **TRUE**

A default-false driver exhibits the stuck-at-`approved` → expired-at-72h failure on **every
payment** of a default install — failing the zero-code promise on the exact axis this driver
exists to solve. Default-true is safe in **both** Tamara modes: with Tamara-side
auto-authorisation the order jumps past `approved` (the reactor never fires, or 409s
benignly). Merchants doing deliberate manual review opt out consciously. The flag is read
**per-gateway** by `AuthorizeApprovedOrder::shouldQueue()`, so it is also the generic gate
for any future `SupportsOrderAuthorization` driver.

> **A queue worker is REQUIRED.** The authorise reactor is a **queued** listener — run
> `php artisan queue:work` in production so orders authorise in seconds, not on the next
> reconcile sweep. And **preserve the `Authorization` header** at your web server (Apache
> `CGIPassAuth On`) — the `tamaraToken` JWT arrives header-only (§5).

---

## 3. The authorise seam (`SupportsOrderAuthorization`)

### The problem

`POST /orders/{order_id}/authorise` MUST fire in reaction to the `order_approved` webhook
(server-to-server), within 72h, or the order stays `approved` and expires — *"If an order is
not authorised it would be stuck at approved… you will not be able to trigger the Capture
Order API."* But `parseWebhook()` is **pure** (verify + normalize), and the §5.4 webhook
ingest runs inside a `DB::transaction` holding the connection + the dedupe-slot unique-index
insert — an outbound HTTP call inside it would hold those across the network.

### The ratified wiring — a pure outbound reactor (Design 2)

**One new side-interface + one generic listener + one config flag. No new status, no new
event, no transitioner change, no controller change, no job change.**

```
NEW src/Contracts/SupportsOrderAuthorization.php
    authorizeOrder(string $gatewayReference): GatewayResponse   // outbound COMMAND; writes NOTHING

NEW src/Listeners/AuthorizeApprovedOrder.php  (generic core class, ShouldQueue)
    tries = 3, backoff = [60, 600, 3600]                        // 1m / 10m / 1h, then reconcile owns it
    shouldQueue(PaymentProcessing $event): bool                 // dispatch-time per-gateway auto_authorise read
    handle(PaymentProcessing $event): void                      // fresh-status re-check + instanceof gate + pure authorize

REGISTRATION — src/Gateways/Tamara/TamaraServiceProvider::boot()
    Event::listen(PaymentProcessing::class, AuthorizeApprovedOrder::class);
```

Three deliberate placements:

1. **Trigger = the EXISTING `PaymentProcessing`, not a new event.** Within Tamara's mapping
   `Processing` has exactly ONE source — `approved` (§4) — so *(gateway has auto_authorise,
   status == Processing)* is a bijective proxy for `order_approved`. A dedicated event would
   force a new `PaymentStatus` case (the `emitFor()` match is exhaustive with no default) +
   edges + a STUCK edit — all avoided. The listener additionally re-checks the fresh status,
   so even a pathological cross-source `PaymentProcessing` is harmless (it probes-and-409s
   benignly).
2. **Generic class, Tamara-scoped registration.** The listener gates on
   `instanceof SupportsOrderAuthorization` + the per-gateway flag, so any future BNPL reuses
   it. Registering it from the config-gated **Tamara** provider keeps every non-Tamara install
   byte-identical (the package registers zero durable listeners otherwise). *A SECOND such
   gateway must MOVE this registration to the core provider, not add a second `Event::listen`.*
3. **The reactor writes NOTHING.** Had it applied `Processing → RequiresCapture`, the later
   `order_authorised` webhook's same-state re-apply would double-emit `PaymentAuthorized`
   nondeterministically (`emitFor()` has no `from === to` guard; the drop-vs-apply depends on
   a timestamp race). With no reactor write the **webhook is the sole applier** — exactly one
   `PaymentAuthorized`, deterministically.

### The sequence

```
order_approved (JWT in Authorization)
  → parseWebhook: verify tamaraToken → GET /orders/{id} → normalize {status: Processing}
  → ingest (DB::transaction): Created → Processing                       row = Processing
  → COMMIT → DB::afterCommit → PaymentProcessing
      → AuthorizeApprovedOrder::shouldQueue() (auto_authorise? yes) → ENQUEUE
        → handle(): fresh row still Processing? instanceof? → POST /orders/{id}/authorise   (NO local write)

order_authorised
  → parseWebhook: verify → GET /orders/{id} → normalize {status: RequiresCapture}
  → ingest: Processing → RequiresCapture                                 row = RequiresCapture
  → COMMIT → PaymentAuthorized fires ONCE
```

Failure paths: transport/5xx on authorise → `GatewayUnavailableException` propagates → the
queue retries at 1m/10m/1h → exhausted → `failed_jobs` + the reconcile backstop re-emits
`PaymentProcessing` and the reactor re-fires. A `409`/decline-class → benign `report()`, no
retry (the order advanced some other way). A lost `order_authorised` webhook self-heals via
the reconcile `retrieve()` reading `authorised`. A blown 72h deadline → Tamara flips
`approved → expired` → reconcile `retrieve()` reads `expired` → `Processing → Expired` (§4).

---

## 4. Status mapping + the ONE constitution edit

`TamaraStatusMapper` is ONE case-folded table (Tamara spells the multi-word statuses
inconsistently — `fully_captured` vs `"fully captured"`) that fails LOUD
(`UnmappedGatewayStatus`) on the unrecognized:

| Tamara native | → `PaymentStatus` | New edge? |
|---|---|---|
| `new` | `Created` (initiation only; the parser 200-ignores it on webhook/return/retrieve) | — |
| `approved` | **`Processing`** — customer done, the merchant `authorise` still pending (what the §3 seam reacts to) | no |
| `authorised` | `RequiresCapture` (the manual-capture auth-hold; both emit `PaymentAuthorized`) | no |
| `partially_captured` | `RequiresCapture` (same-state; stays capturable while `captured_amount` climbs) | no |
| `fully_captured` | `Succeeded` | no |
| `partially_refunded` | `PartiallyRefunded` | no |
| `fully_refunded` | `Refunded` | no |
| `canceled` | `Canceled` | no |
| `updated` (partial cancel while authorised) | `RequiresCapture` (same-state; `amountAuthorized` re-projected to `total − canceled`) | no |
| `declined` | `Failed` | no |
| `expired` | `Expired` — from `new` (`created → expired`) AND **from `approved` (72h): `processing → expired`** | **YES — the one edge** |

### No new `PaymentStatus` case — `approved → Processing`

At `approved`, funds are **not** held, so the `isSuccessful()` states (`Authorized` /
`RequiresCapture`) would **lie**; `Processing.isSuccessful() === false` and its docblock
("async confirmation in flight") is the exact condition. It matches the shipped
"hosted-step-done, awaiting confirmation" vocabulary (Stripe `checkout.session.completed`,
MyFatoorah `PENDING`, Paymob `pending` → all `Processing`). A new case would touch the
exhaustive no-default `emitFor()` match, the constitution table + its verbatim test, the
STUCK set, and mint a new public event — 5 shared-code changes replaced by 0.

### The one edit: append `'expired'` to `ALLOWED['processing']`

```php
'processing' => ['succeeded', 'authorized', 'requires_capture', 'failed', 'canceled', 'expired'],
```

Without it, a Tamara order that expires after approval (72h not authorised) maps
`Processing → Expired`, which the machine would drop as illegal — the row wedges at
`Processing` forever, re-polled by reconcile indefinitely. The edit is **widening-only** and
provably **inert** for the other four gateways: a `Processing → Expired` is attempted only
when a driver PRODUCES `Expired` on a `Processing` row, and for Stripe/MyFatoorah/Paymob any
such currently-DROPPED legal expiry becomes an applied terminal — a latent-gap **fix**, not a
behavior break. No green-path transition of any shipped gateway changes (the Wave-1
refund-reversal-edges precedent).

---

## 5. Webhook verification — hand-rolled HS256 JWT (`TamaraJwtVerifier`)

Tamara signs every webhook with a `tamaraToken` JWT (HS256, key = your Notification Token),
delivered **both** as `?tamaraToken=` and as `Authorization: Bearer <jwt>`.

**Header-only verify.** `parseWebhook` receives only `(body, headers)` — the query string
never reaches it (the frozen signature), and the header is the recommended source anyway (the
query param leaks into logs/proxies). **Deployment caveat:** preserve the `Authorization`
header at the web server (Apache `CGIPassAuth On` / `SetEnvIf Authorization`). The browser
**return** (GET) channel needs **no** JWT — Tamara does not sign redirects; the return is
retrieve-confirmed (§6).

The verifier is pure, dependency-free, and closes the three hand-rolled-JWT footguns, in this
load-bearing order:

1. **Fail CLOSED on an empty `notification_token`** (`missing_webhook_secret`), before
   touching the header — `hash_hmac(…, '')` is attacker-computable (the Paymob/MyFatoorah/Tabby
   precedent).
2. Read `Authorization` case-insensitively; strip a case-insensitive `Bearer `; a bare token is
   accepted. Absent/empty → `missing_signature`.
3. Exactly three dot-separated segments, else `malformed_token`.
4. Decode the header; accept **only** `alg === 'HS256'` (strict), else `unexpected_alg` — this
   blocks the `alg:none` bypass **and** the RS256→HS256 key-confusion attack **before** any HMAC
   work.
5. Recompute `hash_hmac('sha256', h64.'.'.p64, secret, true)`, base64url-encode, **`hash_equals`**
   (timing-safe) → mismatch → `signature_mismatch`.
6. Decode the claims (strict base64 + JSON guard → `malformed_token`); enforce `exp`
   (`token_expired`) / `nbf` (`token_not_yet_valid`) when present.

The verified claims authenticate the delivery; `order_id` is resolved as
`claims['order_id'] ?? body['order_id']` and used ONLY as the GET key — the **retrieve is the
truth source** regardless. **No `firebase/php-jwt` — zero new Composer dependencies.**

---

## 6. Reference model, webhook-as-signal, dedupe, return

### Single-axis `order_id`

`gatewayReference = Tamara order_id` (a UUID) **always** — returned synchronously by
`POST /checkout`, so creation-time and confirmation-time keys are ONE axis. It round-trips
through every channel, so the row is never re-keyed, `alternateReferences` is always `[]`
(the ingress alternate-reference loop never runs — byte-identical), and every follow-up op
receives `order_id` straight off the row. The driver-generated `order_reference_id` (=
`ctx->idempotencyKey ?: uuid`) is correlation metadata + the return-channel recovery input —
**never a ledger key**.

### Webhook-as-signal → retrieve → normalize

Tamara's webhook body is a **signal**; its `data[]` amounts are documented-untrustworthy. So
`parseWebhook()` **verifies** the `tamaraToken` and resolves `order_id`, then the gateway does
the outbound `GET /orders/{id}` and hands the **retrieved order** to the parser's single
normalize owner (`fromOrder()`). This is safe because `parseWebhook` runs **before** the ingest
transaction — the read holds no lock (exactly why a parser READ is fine while the authorise
WRITE needs the §3 reactor). Amounts come from the order's first-class `{amount, currency}`
fields (`captured_amount` / `refunded_amount` / `total_amount` / `canceled_amount`) via
brick/money.

### Dedupe / eventId — fixed sentinel

No native event id and no per-transition timestamp shared across channels → the MyFatoorah /
Tabby fixed-sentinel design: the timestamp axis is **excluded** from the key (a
`DEDUPE_EPOCH` sentinel stands in), and per-logical-event uniqueness rides `order_id` + a
status component with a cumulative money discriminator:

| retrieved order status | component |
|---|---|
| `approved` | `approved` |
| `authorised` | `authorised` |
| `partially_captured` / `fully_captured` | `captured:{cumCapturedMinor}` |
| `partially_refunded` / `fully_refunded` | `refunded:{cumRefundedMinor}` |
| `canceled` | `canceled` |
| `updated` | `updated:{cumCanceledMinor}` |
| `declined` | `declined` |
| `expired` | `expired` |

`approved` and `authorised` are **distinct** components → distinct slots (two real
transitions — their interplay is the state machine's job, not dedupe's). Both channels compute
the component off the **same** retrieved order → identical eventId → the `(gateway, event_id)`
slot is claimed at most once. `occurredAt` stays REAL (drives the monotonic guard only).

### Browser return (`SupportsReturnConfirmation`) — retrieve-based, no JWT, no repository

`createCheckoutSession` bakes `tamara_ref={order_reference_id}` onto `merchant_url.success /
failure / cancel` (query-aware append). `parseReturn()`:

1. `?order_id` (any casing) present → `GET /orders/{order_id}`;
2. else the baked `?tamara_ref` → `GET /merchants/orders/reference-id/{ref}`;
3. else `null` (unconfirmable → the ingress **200-ignores**; never a 400, never state);
4. a Tamara "not found" 4xx → `WebhookSignatureException` → **400** (a forged id must not 200);
   a transport failure → `GatewayUnavailableException` propagates (the webhook stays
   authoritative);
5. normalized via the **same** `fromOrder()` owner as the webhook → the return **collapses onto
   the webhook's dedupe slot**.

Unlike Tabby, **no `PaymentRepository` coupling** is needed — Tamara has a first-class
by-reference GET, so the recovery is gateway-side.

---

## 7. Money primitives — capture / void / refund

Amounts are structured `{amount, currency}` objects in **major units**, emitted via
`ConvertsMoney::majorMoneyPayload()` — the exact-scale string (`"300.00"` SAR/AED, `"12.500"`
BHD/KWD/OMR), **never** a PHP float, **never** `Money::jsonSerialize()` (minor units).

### `capture(string $ref, ?Money $amount)` → `POST /payments/capture` **then** `GET /orders/{id}`

- Body: `{order_id, total_amount, shipping_info}` (`shipping_info` is documented-required with an
  unrecovered shape — pinned to `{shipped_at, shipping_company}` from config; **Open Decision 2**).
- `$amount === null` (full) → remaining = `total_amount − captured_amount` from a pre-retrieve.
- The **follow-up `GET /orders/{id}` is required**: the capture response alone can't say
  partial-vs-full, and the ledger **overlays** `amount_captured` (SETs), so the driver returns
  the **cumulative** `captured_amount`. `fully_captured → Succeeded`;
  `partially_captured → RequiresCapture` (same-state).
- Gating is Tamara-side: a capture at `approved` 4xxes → `capture_not_authorised` decline (the
  machine doesn't pre-block `processing → succeeded` — the gateway is the gate).

### `void(string $ref)` → `POST /orders/{id}/cancel` **then** `GET /orders/{id}`

- The frozen no-amount signature ⇒ ALWAYS a full cancel (body `total_amount` = the full
  remaining, from a pre-retrieve). Result `canceled → Canceled`. The partial-cancel `updated`
  outcome is **unreachable** through `void()` — it exists only via webhook/retrieve observation of
  a merchant-portal partial cancel (`RequiresCapture` same-state).
- **A `409` in `approved`** ("Cannot cancel orders in approved state") → a **specific**
  non-retryable `cancel_not_authorised` decline ("authorise first / wait for the reactor"), never
  a generic error (the machine allows `processing → canceled` — the gateway is the gate).

### `refund(string $ref, ?Money $amount, ?string $reason)` → `POST /payments/simplified-refund/{id}`

- Body: `{total_amount, comment, merchant_refund_id}` — `comment` is required by Tamara
  (`$reason ?? defaults.refund_comment ?? "Refund for order {id}"`); `merchant_refund_id` is a
  deterministic `gp_{sha256}` correlation key.
- Returns **this call's INCREMENT** — `PaymentManager::refund` accumulates and re-derives
  `PartiallyRefunded`-vs-`Refunded` from the ledger. Returning the order's cumulative
  `refunded_amount` would double-count. `$amount === null` (full) → increment =
  `captured_amount − refunded_amount` from one retrieve.
- Post-capture only, double-gated: the machine forbids `requires_capture → refunded` AND Tamara
  4xxes → `refund_not_captured` decline.

> **Capture-cumulative vs refund-increment asymmetry.** `capture()` returns the **cumulative**
> captured total (the ledger overlays it); `refund()` returns the **increment** of *this* call
> (the manager accumulates). Do not confuse them.

---

## 8. The zero-code claim — honest framing (Tier 1 / 2 / 3)

Tamara's `/checkout` body requires `consumer` (4 fields), `country_code`, `description`,
`items[]`, `shipping_address`, and `merchant_url` (4 URLs) — none of which `FlowContext`
carries. Filled in three tiers:

- **Tier 1 — synthesized** (in the driver): name split on the first space →
  `first_name`/`last_name`; `consumer.email ← customer.email ?? defaults.consumer_email`;
  `order_reference_id ← idempotencyKey ?: uuid`; `total_amount` + `shipping_amount`(0) +
  `tax_amount`(0); ONE synthesized item covering the full amount; `country_code` from the
  currency map (`SAR→SA, AED→AE, BHD→BH, KWD→KW, OMR→OM`).
- **Tier 2 — the one-time `tamara.defaults` config block** (~6 static lines): `phone_number`
  (REQUIRED by Tamara, no FlowContext source), `shipping_address`, `locale`, etc. **The honest
  core of the claim.**
- **Tier 3 — per-charge `->withGatewayOptions([...])`** (real consumer / address / items /
  `payment_type` / `instalments` / `risk_assessment` for production approval rates), with the
  **protected driver-owned keys re-asserted AFTER the merge**: `total_amount`, `shipping_amount`,
  `tax_amount`, `order_reference_id`, and all four `merchant_url` entries can never be hijacked.

> **Honest framing.** "zero-code" for Tamara = **zero per-charge code + a one-time defaults
> block** — a slightly weaker claim than Stripe/Paymob. Placeholder consumer/address data is
> safe (an eligibility decline is a clean async `declined`, never a crash) but **raises the
> decline rate** — fill `defaults` once and pass real Tier-3 data for production.

Initiation: `POST /checkout` 200 → `GatewayResponse(gatewayReference: order_id, status: Created,
action: RedirectAction(checkout_url, GET, Redirect), raw: body incl. checkout_id)`. The row
stays `Created` while the redirect is pending. Eligibility declines are **async** (`declined`
via webhook/GET), so unlike Tabby there is no 200-decline branch at create; a non-enabled
currency is a **misconfiguration** (`GatewayConfigurationException`) caught by the `currencies`
fast-fail **before** any HTTP.

---

## 9. Error mapping (`TamaraErrorMapper`)

Customer eligibility decline is **never** a sync error — it surfaces as async order status
`declined` → a clean `Failed`. The mapper only ever sees a genuine non-2xx; it keys
status-code-first, with the caller's `operation` hint disambiguating same-status conflicts:

| Input | → Exception |
|---|---|
| 5xx / 429 (defensive; pre-caught by the trait) | `GatewayUnavailableException` (retryable) |
| 401 / 403 | `GatewayConfigurationException` (token / sandbox-vs-prod host pairing hint) |
| **409 on cancel** ("cannot cancel orders in approved state") | `PaymentDeclinedException` `cancel_not_authorised` — MUST-NOT-retry |
| **4xx on authorise** (already authorised / not in approved state) | `PaymentDeclinedException` `order_not_authorisable` — MUST-NOT-retry (the reactor treats this decline-class as benign-final) |
| 4xx on capture (not authorised) | `PaymentDeclinedException` `capture_not_authorised` |
| 4xx on refund (not captured) | `PaymentDeclinedException` `refund_not_captured` |
| 400 Unsupported Country/Currency (mostly pre-empted by the fast-fail) + any other 4xx | `GatewayConfigurationException` |

---

## 10. Reconcile safety net — zero job changes

`ReconcilePendingPayments` is untouched. Three Tamara behaviors are **emergent** from the job's
existing `STUCK = [created, processing, requires_action]` scan + unconditional same-state
`applyEvent`:

1. **Stuck-approved authorise re-trigger** — a row wedged at `Processing` past the reuse window:
   `retrieve()` reads `approved` → `Processing` same-state apply re-emits `PaymentProcessing`
   post-commit → the reactor re-fires `authorizeOrder()` (409-benign if already handled). The
   queue-level retries (1m/10m/1h) are the PRIMARY retry surface; reconcile is the coarse backstop.
2. **72h expiry detection** — `retrieve()` reads `expired` → `Processing → Expired` via the §4
   edge (required by this path — otherwise an illegal-drop wedge).
3. **Decline/expire of never-finished checkouts** — a stuck `Created` row → `retrieve()` reads
   `declined` → `Failed` / `expired` → `Expired`. This is the PRIMARY decline/expire mechanism:
   `order_declined` / `order_expired` webhooks are unconfirmed — never rely on them. Schedule the
   job at **≤ every 10 minutes**.

---

## 11. Deferred / disclaimed (loud, not silent)

- `payment_intent` / `authorize_capture` (**CreateIntent** / **Authorize**), `save_card` /
  `subscription` / `deposit_balance` — rejected by `ConfigValidator` at **boot**.
- `payment_type` / `instalments` / `risk_assessment` / `discount` / `billing_address` /
  real multi-item baskets — Tier-3 `gatewayOptions` passthrough only; no first-class params.
- `order_declined` / `order_expired` webhook subscription — unconfirmed; reconcile is the primary
  mechanism (if they arrive they flow the mainline path anyway).
- A webhook self-registration artisan command — deferred (one curl at setup; notes only).
- `RefundManagement` surface / Public Key / promotional widgets — out of driver scope.

---

## 12. Open decisions (sandbox-verify before the release tag)

1. **⚠ Amount string-vs-number** — the driver emits `"300.00"`; the docs say JSON number. One live
   `POST /checkout` round-trip; the only sanctioned fallback is a contained numeric cast at the
   payload boundary (the money core never floats).
2. **⚠ Capture `shipping_info` shape** — required field, shape unrecovered; pinned to
   `{shipped_at, shipping_company}`. Isolated to one `shippingInfoPayload()` owner.
3. **Return query params** — does Tamara append `order_id` to `merchant_url.*`, and do baked
   `tamara_ref` params survive? Worst case → webhook-authoritative degradation, code unchanged.
4. **JWT claims content** — does the `tamaraToken` carry `order_id`? Falls back to `body['order_id']`;
   the retrieve is the truth source regardless.
5. **Authorise response body** — the reactor ignores it (no write); any shape works. Verify for
   `raw` completeness only.
6. **`updated_at` presence on GET /orders** — the occurredAt chain absorbs absence
   (`updated_at ?? created_at ?? now-UTC`).
7. **409 wording** on cancel-in-approved / double-authorise — pin the ErrorMapper needles from real
   sandbox bodies (status-code-first mapping limits the blast radius).
8. **`new`-expiry behavior** — confirm the sandbox emits `expired` on abandoned checkouts so the
   reconcile `created → expired` path is exercised end-to-end.

---

## 13. Testing

Every test is **network-free** (`Http::fake()`) and every webhook callback carries a
**genuinely-signed** `tamaraToken` (via `TamaraJwtVerifier::sign()`), never a hand-pasted token:

- `tests/Feature/Conformance/TamaraDriverConformanceTest.php` — the inherited conformance kit:
  the disclaim half (CreateIntent/Authorize throw), status-mapping totality, the single-axis
  reference round-trip, and the retrieve-based return+webhook eventId **collapse** (Assertion 5b).
- `tests/Feature/TamaraDriverFlowTest.php` — end-to-end through the real plumbing: initiate → row
  keyed on `order_id` → `order_approved` webhook → `Processing` → the reactor fires
  `authorizeOrder()` → `order_authorised` → `RequiresCapture` (exactly ONE `PaymentAuthorized`) →
  full/partial capture → void (+ the 409-in-approved branch) → partial+full refund → the return
  collapse → bad-JWT 400 → hostile-gatewayOptions guard → disclaimed flow fails at boot.
- `tests/Feature/TamaraReconcileTest.php` — the emergent safety net: stuck-Processing → approved
  re-emit / authorised → RequiresCapture / expired → Expired (the new edge); stuck-Created →
  declined/expired.
- `tests/Unit/Tamara{Config,StatusMapper,JwtVerifier,ErrorMapper,WebhookParser,Installer}Test.php`
  and `tests/Unit/AuthorizeApprovedOrderTest.php` (the seam reactor's gating + no-write property).
