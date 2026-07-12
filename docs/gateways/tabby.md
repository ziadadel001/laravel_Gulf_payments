# Tabby (BNPL — KSA / UAE / Kuwait) — integration guide

Tabby is the package's **fourth** real gateway (v2.4.0) and the first honest
**manual-capture BNPL** driver: the customer is redirected to Tabby's hosted
pay-in-4 page, Tabby scores + OTP-verifies them, and the payment lands **`AUTHORIZED`**
— money is only collected when you explicitly **`capture()`** on fulfillment. The
driver is **additive and zero-new-dependency** — it rides `Concerns\SendsHttpRequests`
(the Laravel HTTP client), so nothing is dragged into `vendor/` and the Stripe/Paymob/
MyFatoorah paths stay byte-identical. It targets Tabby's **v2 Checkout API**
(`/api/v2/checkout` + `/payments/{id}` captures/refunds/close).

Posture: **honest manual-capture BNPL** — `hosted_checkout` → webhook-landed
`RequiresCapture` → explicit `Payments::capture()` → close-as-void → refund-post-close
→ a retrieve-confirmed browser return. Every disclaim is **loud** (`supports()` honesty
+ `AbstractGateway`'s capability gate + a boot-time `ConfigValidator` failure), never
silent.

---

## 1. Capability table (the honest `supports()`)

| `Capability` | Supported | Notes |
|---|---|---|
| `HostedCheckout` | ✅ | `createCheckoutSession()` → `POST /api/v2/checkout` → redirect to `configuration.available_products.installments[0].web_url`. Tabby's ONLY integration mode. |
| `Capture` / `PartialCapture` | ✅ | `POST /payments/{id}/captures`; partials accumulate at Tabby until full (auto-`CLOSED`) or an explicit `close()`. |
| `Void` | ✅ (via `close`) | No dedicated void endpoint; `POST /payments/{id}/close` on a zero-capture `AUTHORIZED` payment = void / full-refund-to-customer. |
| `Refund` / `PartialRefund` | ✅ | `POST /payments/{id}/refunds` — **only valid once `CLOSED`**; a `409` is a disputed-conflict decline. |
| `Webhooks` | ✅ | **Static shared-secret header compare — NOT HMAC** (§7). |
| `SupportsReturnConfirmation` (side-interface) | ✅ | Retrieve-based `parseReturn()` (§6) — Tabby's own rule: NEVER trust the redirect/query params. |
| **`Authorize`** | ❌ **DISCLAIMED** | Tabby's `AUTHORIZED` is a real *state* but there is **no server `authorize()` primitive** — authorization happens inside Tabby's hosted OTP/scoring UI and is only *reported* by the webhook. Disclaiming boot-rejects any `authorize_capture`/`book_pay_later` flow wired to tabby (Tabby's manual-capture story is `hosted_checkout` + a later `Payments::capture()`, NOT the authorize_capture flow). The **`RequiresCapture` landing is a transitioner concern, orthogonal to the capability** — exactly Paymob's posture. |
| `ThreeDSecure` | ❌ | BNPL OTP is not card-3DS (honest, unlike Paymob/MyFatoorah). |
| `CreateIntent` | ❌ | No PaymentIntent-style API; `pay_now`/`payment_intent` flows fail at BOOT. |
| `OffSession` / `SetupIntent` / `ManageCustomers` | ❌ | Every charge needs the hosted flow; the checkout `token` is a single-session re-checkout convenience, not a vault. |
| `NativeIdempotency` | ❌ | No `Idempotency-Key` header; the mechanism is the required `reference_id` on capture/refund (§8). |
| `NativeEventDedup` | ❌ | The webhook has NO event id and NO `event`/`type` field — the parser SYNTHESIZES a deterministic eventId via `Support\EventDedup` (§6). |
| `ConnectedAccounts` / `Transfers` / `Payouts` / `RefundManagement` | ❌ | No marketplace / enriched-refund surface in the spec. |

`retrieve()` is implemented (it is not capability-gated). Calling any disclaimed
primitive throws `UnsupportedCapability`, and a flow that *requires* a disclaimed
capability (`pay_now`/`payment_intent` → `CreateIntent`; `book_pay_later`/
`authorize_capture` → `Authorize`) fails at **boot**, not on a live charge.

---

## 2. Configuration

```bash
php artisan payments:install --gateway=tabby   # writes the TABBY_* env keys + setup notes
```

Then uncomment the shipped `gateways.tabby` block in `config/payments.php`:

```php
'tabby' => [
    'driver' => \Gulf\Payments\Gateways\Tabby\TabbyGateway::class,
    'secret_key' => env('TABBY_SECRET_KEY'),           // Bearer on every call
    'merchant_code' => env('TABBY_MERCHANT_CODE'),     // issued by your Tabby account manager
    'webhook_secret' => env('TABBY_WEBHOOK_SECRET'),   // the header VALUE (a long random string YOU generate)
    'webhook_secret_header' => env('TABBY_WEBHOOK_SECRET_HEADER', 'X-Tabby-Webhook-Secret'), // the header TITLE
    'base_url' => env('TABBY_BASE_URL', 'https://api.tabby.ai'), // KSA: https://api.tabby.sa
    'currencies' => ['AED', 'SAR', 'KWD'],             // the currency allow-list (CONFIG DATA)
    'timeout' => env('TABBY_TIMEOUT', 30),
    'defaults' => [ /* the one-time zero-code block — see §9 */ ],
],
```

| Env key | Role |
|---|---|
| `TABBY_SECRET_KEY` | The ONE Bearer token on every call. **Environment is the KEY PREFIX** — `sk_test_...` selects test, `sk_live_...`/`sk_...` selects live, on the **same host** either way (there is deliberately **no `test_mode` flag**). |
| `TABBY_MERCHANT_CODE` | A **second identity dimension** — sent as a body field on `POST /checkout` and as the `X-Merchant-Code` header on `/webhooks` registration. Issued by your Tabby account manager (no self-serve generation). |
| `TABBY_WEBHOOK_SECRET` | The static header **VALUE** you generate and register with Tabby (§7). Empty ⇒ the verifier fails **closed**. |
| `TABBY_WEBHOOK_SECRET_HEADER` | The static header **TITLE**. Blank ⇒ `X-Tabby-Webhook-Secret`. Must equal what you registered. |
| `TABBY_BASE_URL` | Region host. Blank ⇒ `https://api.tabby.ai` (UAE / Kuwait). KSA ⇒ `https://api.tabby.sa`. |

### Region IS the base URL (test vs live is the KEY prefix)

Paths and payloads are **identical** across both hosts; there is **no separate sandbox
host** (test vs live is decided by the `sk_test_` / `sk_live_` key prefix). A
multi-store / multi-country merchant runs **one configured gateway block per
`merchant_code` + region** (or a tenancy resolver overriding credentials per request).

| Region | `base_url` |
|---|---|
| UAE / Kuwait — **shipped default** | `https://api.tabby.ai` |
| Saudi Arabia (KSA) | `https://api.tabby.sa` |

### Sandbox / test credentials

- **Test OTP** on the hosted page: `8888`.
- The buyer **EMAIL** selects the pre-scoring branch — `otp.success@tabby.ai`
  (approve) vs `otp.rejected@tabby.ai` (reject); the `...0002`-suffixed test phone
  simulates a background pre-scoring rejection.
- A rejected checkout is a **clean decline** (HTTP `200` + `status: "rejected"`), never
  an error (§4).
- Webhook source IPs (optional infra-level allowlisting): `34.166.36.90,
  34.166.35.211, 34.166.34.222, 34.166.37.207, 34.93.76.191, 34.166.128.182,
  34.166.170.3, 34.166.249.7`.

---

## 3. Webhook registration (via the API, at setup time)

Tabby's webhooks are registered through its **API**, not a dashboard toggle. Register
once per `merchant_code` + environment (test keys register test-payment webhooks,
production keys production ones — up to **4** per pair):

```bash
curl -X POST https://api.tabby.ai/api/v1/webhooks \
  -H "Authorization: Bearer $TABBY_SECRET_KEY" \
  -H "X-Merchant-Code: $TABBY_MERCHANT_CODE" \
  -H "Content-Type: application/json" \
  -d '{
        "url": "https://your-app.example.com/payments/webhook/tabby",
        "header": { "title": "X-Tabby-Webhook-Secret", "value": "'"$TABBY_WEBHOOK_SECRET"'" }
      }'
```

The registered `header.title`/`header.value` **MUST** equal
`TABBY_WEBHOOK_SECRET_HEADER`/`TABBY_WEBHOOK_SECRET`. The webhook URL must be HTTPS and
non-local (tunnel in dev). For the browser return, point Tabby's `merchant_urls` at
`GET /payments/webhook/tabby/return` and enable
`config('payments.webhooks.return_url_enabled')` (§6).

---

## 4. Supported flows

### `hosted_checkout` — the manual-capture BNPL lifecycle

```php
// config/payments.php
'flows' => [
    'pay_link_tabby' => [
        'gateway' => 'tabby',
        'strategy' => 'hosted_checkout',
        'params' => ['mode' => 'payment'],
    ],
],
```

```php
$pending = Payments::flow('pay_link_tabby')
    ->charge(Money::of('300.00', 'SAR'))
    ->idempotencyKey($order->uuid)        // → order.reference_id + the return's tabby_ref
    ->returnUrl(route('checkout.return')) // baked with ?tabby_ref=… (the return contract)
    ->execute();

return redirect($pending->redirectUrl());  // → the Tabby hosted pay-in-4 page (web_url)
```

The full happy path (zero new flow code, zero new statuses, zero migrations):

```
initiate() ──POST /checkout──▶ web_url redirect            row = Created
   webhook "authorized" ─────────────────────────────────▶ row = RequiresCapture   (PaymentAuthorized fires)
   Payments::capture($uuid) ──POST /captures + GET /payments/{id}──▶
        full  → Tabby auto-CLOSED  ──────────────────────▶ row = Succeeded          (PaymentCaptured fires)
        part  → still AUTHORIZED    ─────────────────────▶ row = RequiresCapture    (cumulative ledger overlay)
   Payments::void($uuid)    ──POST /close + GET──────────▶ row = Canceled (0-cap) / Succeeded (partial then close)
   Payments::refund($uuid)  ──POST /refunds──────────────▶ row = Refunded / PartiallyRefunded (ledger-resolved)
```

`AUTHORIZED` lands **`RequiresCapture`** (Paymob's precedent for the identical
"auth-held-awaiting-explicit-merchant-capture" condition) — the row stays capturable
while `amount_captured` climbs. Manual capture is inherent to BNPL, not a limitation:
the ergonomics are identical to the `authorize_capture` flow's own capture step.

### Capture (full + partial) — and the required follow-up retrieve

```php
Payments::capture($payment);                      // full — Tabby auto-CLOSES → Succeeded
Payments::capture($payment, Money::of('100.00', 'SAR')); // partial — stays RequiresCapture
```

Each capture does `POST /captures` **then a required `GET /payments/{id}`**. The
follow-up is not optional: the capture response alone cannot say whether the payment
auto-`CLOSED` (full) or stayed `AUTHORIZED` (partial), and the ledger **overlays**
`amount_captured` (SETs, never accumulates), so the driver returns the **CUMULATIVE
captured total** (Σ captures). A null (full) capture resolves the remaining from a
pre-retrieve, with a stable `'full'` idempotency component.

### `Payments::void()` — close-as-void

```php
Payments::void($payment);   // POST /close + retrieve
```

`close()` is Tabby's void **and** finalize primitive. The post-close retrieve
disambiguates: **zero captures** → the close was a void → `Canceled`; **captures > 0**
(partial-capture-then-close = "the rest won't ship") → `Succeeded` (money DID move —
`Canceled` is reserved for the zero-capture close). A `Payments::void()` on a
partially-captured Tabby payment therefore **finalizes it at the captured amount**.

### Refunds (full + partial) — post-close only

```php
Payments::refund($payment, Money::of('50.00', 'SAR'));  // partial — increment; manager accumulates
Payments::refund($payment);                             // full — resolves Σcaptures − Σrefunds
```

A refund is valid **only once `CLOSED`** (Tabby). In this design a refund is issued
against a `Succeeded` (== `CLOSED`) row, so the precondition is naturally satisfied; a
premature attempt surfaces Tabby's 4xx as a `refund_not_closed` decline, and the frozen
state machine independently forbids `requires_capture → refunded`. A **`409` is a
disputed-conflict decline** (`refund_disputed_conflict`, MUST-NOT-retry).

> **Capture-cumulative vs refund-increment asymmetry.** `capture()` returns the
> **cumulative** captured total (the ledger overlays it); `refund()` returns the
> **increment** of *this* call (the manager accumulates refunds itself). This mirrors
> the transitioner's two ledger semantics — do not confuse them.

---

## 5. The reference model — single-axis `payment.id`

The checkout response carries a session `id` **and** a `payment.id`. The ledger row is
keyed on **`payment.id`** (the session id rides losslessly in `raw()` and is never a
ledger key), and is **never re-keyed**. The same `payment.id` round-trips through every
channel, so `alternateReferences` is always `[]` (the ingress alternate-reference loop
never runs — byte-identical):

| Channel | Where `payment.id` appears |
|---|---|
| `POST /checkout` response | `payment.id` → the row's `gateway_reference` |
| Webhook | the payload IS the payment object → top-level `id` |
| Browser return | baked `tabby_ref` → ledger row → `gateway_reference` → `GET /payments/{id}` → `id` |
| `retrieve()` / capture / void / refund | keyed BY `payment.id`; echo `id` |

`order.reference_id` (= your idempotency key) is correlation metadata + the
return-channel recovery input — **never a ledger key**. `merchant_code` is config, not
a reference.

---

## 6. Browser return (`SupportsReturnConfirmation`) — retrieve-based, Design A

Tabby gives **no documented return query contract** and explicitly warns *"never trust
the redirect/query params alone."* So the driver bakes `tabby_ref={order.reference_id}`
onto every `merchant_urls` entry at checkout, and `parseReturn()` recovers the payment
id from **your own ledger**:

1. read `tabby_ref` (case-insensitively) — absent → `null` (unconfirmable → the ingress
   **200-ignores**; never a 400, never state);
2. `findByIdempotencyKey(tabby_ref)` → no row (forged/unknown ref), or a row without a
   `gateway_reference` → `null` (harmless — the **webhook remains authoritative**);
3. `GET /payments/{payment.id}` (the TLS retrieve IS the integrity signal — the
   `SupportsReturnConfirmation` contract sanctions exactly this). A transport failure →
   `GatewayUnavailableException` propagates (the return ingress 500s; webhook
   authoritative); a Tabby "incorrect ID" → `WebhookSignatureException` → **400** (a
   forged id must not 200);
4. normalize via the **same** `TabbyWebhookParser` owner as the webhook → the return
   **collapses onto the webhook's dedupe slot** (identical `type`
   `tabby.payment_updated`, identical eventId).

The read-only `PaymentRepository` ctor dependency is the ONE novel coupling — it is
driver-internal (no frozen-contract / ingress change) and tenant-safe (the idempotency
key is already tenant-namespaced).

> ### ⚠ Open Decision 1 — verify `merchant_urls` query-param preservation
>
> Design A bakes `tabby_ref=` onto the redirect URLs. Tabby's docs neither promise nor
> deny that merchant query params survive the redirect. **Sandbox-verify with a real
> hosted-flow round trip before the release tag.** If Tabby strips them, `parseReturn`
> finds no ref → returns `null` → **automatic Design-B degradation** (webhook-
> authoritative) everywhere — no code change needed, but the return route is then
> UX-only for Tabby.

Enable the package's own return route with
`config('payments.webhooks.return_url_enabled')` (→ `GET /payments/webhook/tabby/return`,
a bare 200), or publish the opt-in `TabbyReturnController` stub
(`payments:install --gateway=tabby --stubs`) to route the customer to your own
success/pending page.

---

## 7. Webhook verification — static shared-secret header (NOT HMAC)

Tabby **does not sign** webhooks. At registration you choose an arbitrary header
**name** (`title`) + a random **value**; Tabby echoes that exact header verbatim on
every delivery. Verification is a flat, **constant-time** (`hash_equals`) comparison of
the configured value against the received header — **there is no algorithm to
replicate; do NOT build an HMAC verifier.**

- **Fail-closed on an empty configured secret.** If `TABBY_WEBHOOK_SECRET` is unset,
  `TabbyWebhookVerifier` rejects **every** delivery with `missing_webhook_secret`
  **before** reading the header bag — `hash_equals('', '')` is `true`, so an empty
  expected value would let a request with no header at all "match". This adopts the
  MyFatoorah / Paymob fail-closed precedent verbatim.
- The configured title is read **case-insensitively** over Laravel's lower-cased header
  bag. Absent/empty received header → `missing_signature`; value mismatch →
  `signature_mismatch`. All are `WebhookSignatureException` → ingress **400**, state
  untouched.
- The retrieve-based **return channel needs no secret** (its integrity signal is the
  TLS retrieve) — the guard lives only on `fromWebhook`.

### Dedupe / eventId (the deterministic collapse)

Tabby has **no native event id** and **no per-transition timestamp shared across
channels**, so the timestamp axis is **excluded** from the dedupe key (a fixed sentinel
stands in), and per-logical-event uniqueness rides `payment.id` + a status component
with a cumulative money discriminator:

| Logical transition | component |
|---|---|
| authorized | `requires_capture` |
| closed, captures>0, refunds==0 | `succeeded:cap:{cumCapturedMinor}` |
| closed, captures==0 | `canceled` |
| closed, refunds>0 | `refunded:{cumRefundedMinor}` |
| rejected | `failed` |
| expired | `expired` |

Both channels compute the component off the same payment-object shape → identical by
construction, so a webhook and its retrieve-based return twin claim the **same** dedupe
slot (applied at most once). Two distinct partial refunds carry different cumulative →
distinct slots. `occurredAt` stays REAL (drives the monotonic stale guard only).

---

## 8. Amounts + idempotency

Tabby wants **major-unit decimals** as a **string** (`"300.00"` AED/SAR, `"12.500"`
KWD) — never minor units, never a PHP float, so a binary-float rounding error can never
touch a customer's money (brick/money's ISO-4217 exponent data is the precision source
of truth). Inbound amounts use `Money::of()` with `RoundingMode::UNNECESSARY`.

The **webhook emits gateway-grade Money** (the whole payload rides the static-header /
TLS integrity envelope — Paymob's whole-body posture, not MyFatoorah's field-list one):
`authorized` → `amount_authorized`; `closed`-capture → cumulative `amount_captured`;
`closed`-refund → cumulative `amount_refunded`.

### Currency allow-list (a config axis)

Tabby's documented Checkout API enum is exactly **`AED | SAR | KWD`**, while its market
footprint (Egypt, Bahrain) suggests drift — so the allow-list is **config data**
(`'currencies' => ['AED','SAR','KWD']`), enforced as a **fast-fail guard** in
`createCheckoutSession()` (→ `GatewayConfigurationException` before any HTTP: a currency
you did not enable is a **misconfiguration**, not a customer decline). **Hardcode
nothing about EGP/BHD** — expansion is a config-default change only (re-check the live
`Currency` enum first).

### Idempotency — the derived `reference_id`

Tabby has **no `Idempotency-Key` header**; the mechanism is the **required
`reference_id`** on capture/refund (Tabby literally labels it "Idempotency key"). The
frozen `capture(string, ?Money)` / `refund(string, ?Money, ?string)` signatures carry
no caller key, so the driver **derives** one deterministically:

```php
$referenceId = 'gp_'.substr(hash('sha256', $operation.':'.$gatewayReference.':'.$amountComponent), 0, 40);
// $operation ∈ {capture, refund}; $amountComponent = $amount?->minorUnits() ?? 'full'
```

A retry of the same logical op → identical `reference_id` → Tabby dedups. `'full'`
(not the resolved remainder) keeps a null-amount retry stable even after a
lost-response success; `reason` is excluded (free text).

> **Documented edge.** Two **intentionally-distinct** partial captures/refunds of the
> **identical** amount collide (Tabby treats the second as a duplicate) — the escape is
> a different amount or one combined op. This limit is imposed by the frozen signature,
> matches the package's honesty posture, and is strictly **safer** than no idempotency.

---

## 9. The zero-code claim — honest framing (Tier 1 / 2 / 3)

Tabby's `/checkout` body is the richest of the four gateways: required buyer
(`name`/`email`/`phone`), order (`reference_id`, `items[]`), `buyer_history`,
`order_history`, and `shipping_address` — none of which `FlowContext` carries. The
driver fills them in three tiers:

- **Tier 1 — synthesized defaults** (in the driver): `buyer.name ← customer.name ??
  'Customer'`, one synthetic order line covering the full amount, `order_history ← []`,
  etc.
- **Tier 2 — the one-time `tabby.defaults` config block** (~5 static lines set ONCE):
  `buyer_email`, `buyer_phone`, `shipping`, `registered_since`, `loyalty_level`,
  `item_title`, `item_category`, `lang`. **This is the honest core of the claim.**
- **Tier 3 — per-charge `->withGatewayOptions([...])`** for real approval-rate data.
  Reserved top-level keys `lang`/`token` are honored; every other key targets the
  `payment` node and **replaces** the synthesized sub-object shallowly (`buyer`,
  `order`, `buyer_history`, `order_history`, `shipping_address`, `description`, `meta`,
  `attachment`). **Protected, never overridable:** `payment.amount`, `payment.currency`,
  `payment.order.reference_id`, `merchant_code`, `merchant_urls`.

> **Honest framing.** "zero-code" for Tabby = **zero per-charge code + a one-time
> defaults config block** — a slightly weaker claim than Stripe/Paymob. Fully-
> placeholder data is safe (Tabby pre-scoring → a clean `200` + `rejected` decline,
> never a crash) but **raises the decline rate**; Tier 3 raises approval.

---

## 10. Error mapping (`TabbyErrorMapper`)

The **eligibility rejection is NOT an error** — it is HTTP `200` + `status:"rejected"`,
handled as a clean decline inside `createCheckoutSession()` (§4). The mapper only ever
sees a genuine non-2xx:

| Input | → Exception |
|---|---|
| 5xx / 429 (defensive; normally pre-caught by the trait) | `GatewayUnavailableException` (retryable) |
| 401 / 403 | `GatewayConfigurationException` (region-pairing hint: `sk_test_`/`sk_live_` + `api.tabby.ai` vs `api.tabby.sa`) |
| **409** (refund disputed conflict) | `PaymentDeclinedException` `refund_disputed_conflict` — MUST-NOT-retry (status wins over any message) |
| refund-before-close needles ("not closed" / "Closed status") | `PaymentDeclinedException` `refund_not_closed` |
| other business needles ("exceed" / "captured" / "expired") | `PaymentDeclinedException` `business_rule_rejected` |
| any other 4xx | `GatewayConfigurationException` |

---

## 11. Status mapping

Tabby's vocabulary is **lowercase on the webhook, UPPERCASE on REST** — the SAME words.
`TabbyStatusMapper` is **ONE case-folded table** that fails LOUD
(`UnmappedGatewayStatus`) on the unrecognized:

| Native `status` | → `PaymentStatus` |
|---|---|
| `authorized` / `AUTHORIZED` | `RequiresCapture` |
| `closed` / `CLOSED`, Σcaptures>0, Σrefunds==0 | `Succeeded` |
| `closed` / `CLOSED`, Σcaptures==0 | `Canceled` (zero-capture void) |
| `closed` / `CLOSED`, Σrefunds>0 | `Refunded` (transitioner re-derives Refunded vs PartiallyRefunded from the amount ledger) |
| `rejected` / `REJECTED` | `Failed` |
| `expired` / `EXPIRED` | `Expired` |
| `created` | the **parser 200-ignores** it (`isIgnorableStatus`); `fromPayment()` throws by design (never guesses) |
| anything else | **throws** `UnmappedGatewayStatus` |

The **checkout-session eligibility axis** is separate: `fromCreateSession()` maps
`created`→`Created`, `rejected`→`Failed`, and throws LOUD on the tokenized-only
`expired`/`approved` (RESEARCH §2).

---

## 12. Deferred / disclaimed (loud, not silent)

- `pay_now`/`payment_intent` (**CreateIntent**), `book_pay_later`/`authorize_capture`
  (**Authorize**), `save_card`/`subscription`/`deposit_balance`
  (**OffSession/SetupIntent**) — rejected by `ConfigValidator` at boot.
- **Tokenized re-checkout** (`token`, session `approved`/`expired` statuses) — a distinct
  Tabby integration type; out of scope.
- `PUT /payments/{id}` (reference_id patch), `GET /payments` list (reporting), and an
  artisan `payments:tabby:register-webhook` command — deferred (registration is one curl
  at setup time).
- Durable `failure_reason` persistence — a future optional-module enhancement, NOT a
  Tabby prerequisite (the decline *outcome* is durable; the reason string is readable
  synchronously off `raw()`).

---

## 13. Open decisions (sandbox-verify before the release tag)

1. **⚠ `merchant_urls` query-param preservation** [unverified] — see §6. Isolated to one
   seam: a stripped param degrades Design A → B with zero code risk.
2. **Webhook delivery matrix** [partially verified] — `authorized`/`closed`/`rejected`/
   `expired` observed; whether a `created` webhook fires (parser null-ignores it
   regardless) and whether `closed_at` is present on every closed delivery (occurredAt
   falls back `created_at` → now-UTC).
3. **Empty `order_history: []` acceptance** [unverified] — the field is required; an empty
   list is the assumed no-history encoding.
4. **Capture/refund response shape on partial** [low risk] — pinned to the follow-up
   retrieve as the sole truth source.
5. **Currency enum drift (EGP/BHD)** [tracked] — config-driven allow-list; any expansion is
   a config-default change only.
6. **Identical-amount partial-op collision** (§8) — pinned + documented.

---

## 14. Testing

Every test is **network-free** (`Http::fake()`) and every callback carries a genuinely-
matching static header (never a hand-pasted signature):

- `tests/Feature/Conformance/TabbyDriverConformanceTest.php` — the inherited driver
  conformance kit: the disclaim half (CreateIntent/Authorize throw), both status
  casings + the three CLOSED disambiguations, the single-axis reference round-trip, and
  the retrieve-based return+webhook eventId **collapse** (Assertion 5b).
- `tests/Feature/TabbyDriverFlowTest.php` — end-to-end through the real plumbing:
  initiate → row keyed on `payment.id` → 200+rejected clean decline → authorized webhook
  → RequiresCapture → full capture (Succeeded, cumulative) + partial capture
  (RequiresCapture same-state) → void (Canceled) → refund (partial → PartiallyRefunded →
  full → Refunded) + the 409 branch → the retrieve-confirmed return collapses onto the
  same slot → bad-header 400 → disclaimed flow fails at boot.
- `tests/Unit/Tabby{Config,StatusMapper,WebhookVerifier,ErrorMapper,WebhookParser,Installer}Test.php`
  — the unit locks (case-fold, CLOSED disambiguation, fail-closed empty-secret, dedupe
  cumulative discriminators, `alternateReferences === []`).
