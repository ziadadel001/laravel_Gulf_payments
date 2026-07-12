# PayTabs (mada / cards / KNET / GCC + MENA) — integration guide

PayTabs is the package's **seventh** real gateway (v2.8.0) and the **richest** regional
PSP so far: a hosted-page-first **card** gateway with **real hosted checkout AND a real
dedicated auth → capture (partial) → void → refund** primitive family — all on ONE
endpoint (`POST {region}/payment/request`) with a switching `tran_type`. So BOTH the
`hosted_checkout` flow AND the `authorize_capture` flow light up **config-only**. The
driver is **additive and zero-new-dependency** — it rides `Concerns\SendsHttpRequests`
(the Laravel HTTP client), so nothing is dragged into `vendor/` and the Stripe / Paymob /
MyFatoorah / Tabby / Tamara / Tap paths stay byte-identical. It targets PayTabs' **PT2
REST API** (`/payment/request`, `/payment/query`).

Posture: **hosted-checkout + real auth-then-capture card PSP**. Every disclaim is **loud**
(`supports()` honesty + `AbstractGateway`'s capability gate + a boot-time `ConfigValidator`
failure), never silent. The frozen `GatewayDriver` contract, `NormalizedEvent`, and the
`WebhookController` ingress are all **untouched** — PayTabs needed **zero shared-code
changes**.

---

## 1. Capability table (the honest `supports()`)

| `Capability` | Supported | Notes |
|---|---|---|
| `HostedCheckout` | ✅ | `createCheckoutSession()` → `POST /payment/request` (`tran_type:'sale'`) → `redirect_url`. PayTabs' primary integration mode → **boots config-only**. |
| `Authorize` | ✅ | `authorize()` → `POST /payment/request` (`tran_type:'auth'`) — an ENGAGING type: returns `redirect_url` like the sale; the hold lasts 7–14 days. |
| `Capture` / `PartialCapture` | ✅ | `capture()` → `POST /payment/request` (`tran_type:'capture'` + `tran_ref`), a **dedicated Direct capture type**, partial via `cart_amount`. A **required follow-up `POST /payment/query`** yields the CUMULATIVE captured (§4). |
| `Void` | ✅ | `void()` → `POST /payment/request` (`tran_type:'void'` + `tran_ref`) — un-captured holds only; a captured charge is reversed via `refund()` (the standard PSP split). |
| `Refund` / `PartialRefund` | ✅ | `refund()` → `POST /payment/request` (`tran_type:'refund'` + `tran_ref`), full + partial. |
| `ThreeDSecure` | ✅ **real card 3DS** | genuine card 3-D Secure / OTP folded into the hosted page, redirect-only — no separate client-confirm primitive to gate. |
| `Webhooks` | ✅ | **raw-body HMAC-SHA256** (hex) vs the `Signature` header (§7) — the make-or-break. Retried up to 5×, HTTPS-mandatory. |
| `SupportsReturnConfirmation` (side-interface) | ✅ | **sorted-querystring HMAC** vs the `signature` field, THEN retrieve-to-confirm (§6) — the tranRef on the return is the **gateway-side** id, so there is **no `PaymentRepository` coupling**. |
| **`CreateIntent`** | ❌ **DISCLAIMED** | no PaymentIntent / `client_secret` inline-confirm model; hosted-page-first. Boot-rejects `pay_now` / `payment_intent`. |
| **`ManageCustomers` / `OffSession` / `SetupIntent`** | ❌ **DISCLAIMED** | PayTabs has a **bare card-token** model (`tokenise` → a `token`), NOT a `cus_`-style customer vault — the Stripe-vault-shaped `Contracts\ManagesCustomers` does not fit (the Tap precedent); MIT is additionally **profile-gated** ("Recurring" mode). ConfigValidator boot-rejects `save_card` / `subscription` / `deposit_balance` wired to `paytabs`. |
| **`NativeIdempotency`** | ❌ **DISCLAIMED** | PayTabs documents no idempotency key; `cart_id` is a merchant-unique order id with **no dedupe contract**. The package's DB-unique `idempotency_key` ledger column is the sole guarantee; `cart_id` is correlation-only. |
| `NativeEventDedup` | ❌ | no event id, and the two confirmation channels share NO timestamp (the return carries none) — the parser **synthesizes** a deterministic eventId via `Support\EventDedup` with a fixed sentinel (§7). |
| `ConnectedAccounts` / `Transfers` / `Payouts` / `RefundManagement` | ❌ | no marketplace surface in this driver pass. |

`retrieve()` is implemented (it is not capability-gated). Calling any disclaimed primitive
throws `UnsupportedCapability`, and a flow that *requires* a disclaimed capability (`pay_now`
/ `payment_intent` → `CreateIntent`; `save_card` → `SetupIntent` / `OffSession`) fails at
**boot**, not on a live charge. `authorize_capture` is **supported** (PayTabs has a real
`authorize()` → `capture()` → `void()`), unlike the BNPL drivers.

---

## 2. Configuration

```bash
php artisan payments:install --gateway=paytabs   # writes the PAYTABS_* env keys + setup notes
```

Then uncomment the shipped `gateways.paytabs` block in `config/payments.php`:

```php
'paytabs' => [
    'driver' => \Gulf\Payments\Gateways\PayTabs\PayTabsGateway::class,
    'profile_id' => env('PAYTABS_PROFILE_ID'),   // body field on every call (region-scoped)
    'server_key' => env('PAYTABS_SERVER_KEY'),   // raw `authorization` header + BOTH HMAC schemes
    'client_key' => env('PAYTABS_CLIENT_KEY'),   // OPTIONAL — client-side SDKs only
    'base_url' => env('PAYTABS_BASE_URL'),        // REQUIRED — your region host (NO default)
    'currencies' => ['SAR', 'AED', 'EGP', 'USD'], // config allow-list (match your profile's region)
    'timeout' => env('PAYTABS_TIMEOUT', 30),
    'defaults' => [ /* the one-time zero-code block — see §8 */ ],
],
```

| Env key | Role |
|---|---|
| `PAYTABS_PROFILE_ID` | A **BODY field on EVERY call** (never a header). Region-scoped: it pairs with the Server Key for ONE region host. A **test profile_id** selects sandbox — on the SAME host. |
| `PAYTABS_SERVER_KEY` | The **triple-duty** key: the **RAW `authorization` header** on every REST call (NOT `Bearer` — the driver uses `withHeaders`, never `withToken`) AND the HMAC secret for **BOTH** signature schemes (§7). There is deliberately **no separate webhook secret**. An empty key fails the driver AND fails **both** webhook schemes **closed**. |
| `PAYTABS_BASE_URL` | **REQUIRED — no default.** PayTabs has no single global host and the profile_id + Server Key are scoped to a region, so defaulting ANY host would silently pair most merchants' keys with the wrong region. The driver **fail-fasts pre-HTTP** when it is empty, listing the region hosts. |
| `PAYTABS_CLIENT_KEY` | OPTIONAL — client-side SDK / hosted-fields only (the Tap `pk_` / Stripe publishable analogue). This server-to-server driver **never uses it**. |

### The region host is REQUIRED (no silent default)

PayTabs has no single global host: `https://secure.paytabs.sa` (KSA) | `https://secure.paytabs.com`
(UAE) | `https://secure-egypt.paytabs.com` (Egypt) | `https://secure-global.paytabs.com`
(Global). The `profile_id` + Server Key are **scoped to exactly one** of these; a mismatch
surfaces as PayTabs' opaque **"(E): Authentication failed. Check profile ID and
authentication header"**. `PayTabsConfig` normalizes (`rtrim('/')`) but **never invents a
host** — an empty `base_url` fail-fasts before any HTTP (`GatewayConfigurationException`
listing the four hosts). Test-vs-live is the **PROFILE** (a test `profile_id` + its Server
Key) on the SAME host — there is no sandbox subdomain and no `test_mode` flag.

### Sandbox / test cards

Test cards live in the merchant **DASHBOARD** (Developers → Testing → Test Cards) — PayTabs
gates the exact PANs behind login (no Amex test cards). The test hosted page also offers
**authorize / reject simulation** buttons. The entire package test suite is
`Http::fake()`-driven (no live PayTabs).

---

## 3. Webhook + return registration

PayTabs fires the callback / IPN (the snake_case transaction object) to the `callback` URL
*as soon as the transaction is completed*. The package sets it per-charge to
`POST /payments/webhook/paytabs` on every `/payment/request` call, **or** you can configure
it once in the dashboard (Developers → Payment Notification). The callback URL **MUST be
HTTPS or PayTabs sends an EMPTY body**, and PayTabs **retries the IPN up to 5×** until it
gets a 200 (the claimed dedupe slot makes a redelivery a clean 200 no-op).

For the browser **return**, PayTabs **POSTs** the customer's browser back to your `return`
URL (form-encoded, camelCase fields incl. `signature`). Enable
`config('payments.webhooks.return_url_enabled')` (registers `GET
/payments/webhook/paytabs/return`) and publish the opt-in **POST-forwarding stub**
(`payments:install --gateway=paytabs --stubs`) — it 302-forwards the POST to that GET route
verbatim (§6).

There is **no separate webhook secret** — both schemes are verified with the SAME Server Key.

---

## 4. Supported flows + the one-endpoint lifecycle

Every money movement is `POST /payment/request` with a switching `tran_type`
(`sale` / `auth` / `capture` / `void` / `refund`); `POST /payment/query` retrieves.

### `hosted_checkout` — the sale lifecycle

```php
'flows' => [
    'pay_link_paytabs' => ['gateway' => 'paytabs', 'strategy' => 'hosted_checkout', 'params' => ['mode' => 'payment']],
],
```

```
createCheckoutSession() ─POST /payment/request (sale)──▶ redirect_url        row = Created
   callback / return (A) ──────────────────────────────────────────────────▶ row = Succeeded
   callback (H/P)        ──────────────────────────────────────────────────▶ row = Processing (anti-fraud hold / APM pending)
   callback (E/D)        ──────────────────────────────────────────────────▶ row = Failed
   callback (X) / TTL    ──────────────────────────────────────────────────▶ row = Expired (20-min hosted-page TTL)
   Payments::refund()    ─POST /payment/request (refund)────────────────────▶ row = Refunded / PartiallyRefunded
```

### `authorize_capture` — real auth-then-capture

```php
'flows' => [
    'pay_auth_paytabs' => ['gateway' => 'paytabs', 'strategy' => 'authorize_capture', 'params' => ['capture' => 'manual']],
],
```

```
authorize() ─POST /payment/request (auth)──▶ redirect_url                    row = Created
   callback / return (A, auth) ─────────────────────────────────────────────▶ row = RequiresCapture   (PaymentAuthorized)
   Payments::capture($ref) ─POST (capture) + POST /payment/query──▶
        full → Succeeded;  partial → RequiresCapture (cumulative overlay)     (§4)
   Payments::void($ref)   ─POST /payment/request (void)─────────────────────▶ row = Canceled
   Payments::refund($ref) ─POST /payment/request (refund)───────────────────▶ row = Refunded / PartiallyRefunded
```

### ⚠ Capture = a Direct capture type + a REQUIRED follow-up query

`capture()` posts `tran_type:'capture'` + `tran_ref`, THEN a **required
`POST /payment/query`**. The follow-up is not optional: the capture response alone cannot
say whether the hold is now fully or partially captured, and the ledger **overlays**
`amount_captured` (SETs, never accumulates), so the driver returns the **CUMULATIVE**
captured total. `void()` targets an un-captured hold only — a captured charge is reversed
via `refund()`.

> **Capture-cumulative vs refund-increment asymmetry.** `capture()` returns the
> **cumulative** captured total (the ledger overlays it); `refund()` returns the
> **increment** of *this* call (`PaymentManager::refund` accumulates refunds itself, and
> `refundStatusFor` re-derives Refunded vs PartiallyRefunded from the ledger). Do not
> confuse them.

---

## 5. The reference model — single-axis `tran_ref`

PayTabs keys a payment on the originating transaction's `tran_ref` (the sale's on hosted
checkout, the auth's on the authorize flow), and the ledger row is **never re-keyed** — so
`alternateReferences` is always `[]` (the ingress alternate-reference loop never runs —
byte-identical):

| Channel | Where the original `tran_ref` appears |
|---|---|
| `POST /payment/request` (sale/auth) response | top-level `tran_ref` → stamped at initiation |
| Callback / IPN (mainline) | the object's `tran_ref` |
| Callback / IPN (refund/void CHILD) | `previous_tran_ref` → normalized to the PARENT |
| Browser return | the `tranRef` form field → signature-verified → `POST /payment/query` → the same transaction |
| `capture()` / `void()` / `refund()` / `retrieve()` | keyed BY the original `tran_ref`; follow-up ops mint a CHILD `tran_ref` that rides in `raw` only |

**Child-transaction normalization.** A capture/void/refund IPN carries `previous_tran_ref`
→ the parser normalizes its `gatewayReference` to that **parent** `tran_ref` (the Paymob
parent-transaction analogue), WITHOUT an alternate ref (the parent is already the row key):

- a **capture child** → **200-ignored (null)**: its IPN cannot classify full-vs-partial, and
  mapping it to Succeeded would prematurely close a partially-captured hold (`requires_capture
  → succeeded` is legal, so nothing downstream would catch it). The synchronous `capture()`
  API path (which DOES the disambiguating follow-up query) + reconcile own capture truth.
- a **refund child** → status-confirm with **`amountRefunded = null`** (the Tap F1 posture):
  a per-refund figure written to the ABSOLUTE overlay slot would regress the cumulative on
  the 2nd+ partial (the MyFatoorah-blocker class). The child's own `tran_ref` is kept ONLY as
  the dedupe discriminator so two distinct partial refunds never collide.
- a **void / release child** → Canceled.

`cart_id` (= the ledger's idempotency key) is correlation metadata echoed on every channel —
**never a ledger key**.

---

## 6. Browser return (`SupportsReturnConfirmation`) — signed AND retrieve-confirmed

Unlike Tap / MyFatoorah (a signed GET query), PayTabs **POSTs** the browser back (form-encoded,
camelCase fields incl. `signature`). The package return ingress is a GET route, so the app-side
**POST-forwarding stub** 302-forwards every posted field verbatim to `GET
/payments/webhook/paytabs/return` — **lossless** because the return signature is over the
field KEY/VALUE PAIRS, not the transport bytes. Then `parseReturn()`:

1. **verifies** the sorted-querystring signature (fail-closed on an empty server key FIRST;
   a non-PayTabs return → `null` → 200-ignore; a missing signature → 400; a mismatch → 400);
2. because the signed return carries **NO `tran_type` and NO amount** (and PayTabs marks the
   channel non-authoritative), **retrieve-confirms** via `POST /payment/query` and normalizes
   through the **same** owner as the webhook → the return **collapses onto the webhook's dedupe
   slot** (identical `type` `paytabs.payment_updated`, identical eventId);
3. a transport failure → `GatewayUnavailableException` propagates (the return ingress 500s;
   the webhook remains authoritative); a PayTabs "not found" → `WebhookSignatureException` →
   **400** (a forged id must not 200).

There is **no `PaymentRepository` coupling** — the id (`tranRef`) is ON the return. Degrades
to webhook-authoritative automatically when the route is disabled or the stub is not installed.

---

## 7. Webhook verification — the TWO HMAC-SHA256 schemes (the make-or-break)

ONE algorithm (**HMAC-SHA256, hex, Server Key, `hash_equals` ALWAYS**) but **TWO pre-images
routed by channel** — the direct structural analogue of `PaymobHmac`. Both are reproduced
**VERBATIM** from PayTabs' own published PHP (the compatibility contract). Using the wrong
pre-image on the wrong channel rejects (or worse, accepts) every real event.

### Scheme 1 — Callback / IPN: hash the ENTIRE RAW BODY (the `Signature` header)

The pre-image is **the raw JSON bytes AS RECEIVED** — never a decode/re-encode round-trip
(key order, unicode escaping, and whitespace all change the digest). The frozen `parseWebhook`
signature hands exactly this raw string (`$request->getContent()`), so the plumbing already
fits — the Stripe raw-body posture, hand-rolled. Delivered in the custom **`Signature`** HTTP
header (read case-insensitively).

### Scheme 2 — Return URL: hash the REBUILT, SORTED QUERY STRING (the `signature` field)

PayTabs' own published verification, reproduced verbatim — **quirks included**:

1. drop the `signature` field;
2. `array_filter()` with PHP's default falsy callback — `''`, `null`, `0` **AND the string
   `'0'`** are ALL dropped (bug-compatible by design; a verifier that keeps empties, hashes
   the raw form body, or "fixes" the `'0'`-drop fails every real return);
3. `ksort()` by key, ascending;
4. `http_build_query()` with PHP DEFAULTS (RFC1738 — `'#'` → `%23`, `'@'` → `%40`, space → `+`).

The pre-image is built from the KEY/VALUE PAIRS, not the transport bytes — which is exactly
why the POST→GET forwarding stub (§6) is lossless.

### Fail-closed + routing

- **Fail-closed on an empty configured server key — FIRST, on BOTH channels.** `hash_hmac(…, '')`
  is attacker-computable, so `fromWebhook` / `fromReturn` reject **every** delivery with
  `missing_webhook_secret` before touching the body (the Paymob dual-channel precedent).
- Absent signature → `missing_signature`; `hash_equals` mismatch → `signature_mismatch`. All
  are `WebhookSignatureException` → ingress **400**, state untouched.
- **The amount is NOT part of any signature pre-image** (unlike Tap's `x_amount` trap) — the
  raw-body scheme covers whatever bytes PayTabs sent, and the return scheme covers no amount at
  all — so per-currency decimal formatting is NOT a hashing hazard here. Key state off
  `response_status`, never off amount formatting.
- `parseWebhook` is a PURE verify + normalize — **no inline retrieve** (no HTTP inside the
  ingest transaction).

### Dedupe / eventId (the deterministic collapse)

PayTabs sends **no native event id**, and the two channels share **no timestamp at all** (the
return POST carries none) — so the timestamp axis is **excluded** from the dedupe key (a fixed
sentinel stands in), and per-logical-event uniqueness rides the canonical `tran_ref` + a status
component with a cumulative-money / child-`tran_ref` discriminator:

| Logical transition | component |
|---|---|
| `A` + sale / capture-mainline (captured) | `succeeded:{capturedMinor}` |
| `A` + auth (hold placed) | `requires_capture` |
| `H` / `P` (review / pending) | `processing` |
| `V` / void-child | `canceled` |
| `E` / `D` | `failed` |
| `X` | `expired` |
| refund child | `refunded:{childTranRef}` |

Both channels compute the component off the SAME snake_case object shape → identical by
construction, so a webhook and its retrieve-confirmed return twin claim the **same** dedupe
slot (applied at most once). Two distinct partial refunds carry different child `tran_ref` →
distinct slots. `occurredAt` stays REAL (drives the monotonic stale guard only).

---

## 8. Amounts + idempotency + zero-code

### Amounts

PayTabs wants **major-unit decimals** as a string (`"200.00"` SAR/AED/EGP, `"12.500"`
KWD/BHD/OMR) — **never minor units**, never a PHP float (brick/money's ISO-4217 exponent data
is the precision source of truth; `Money::of` throws `RoundingMode::UNNECESSARY` on
over-precision). Min `0.01`, max `9999999999.99`.

### Currency allow-list (a config axis)

`gateways.paytabs.currencies` (default `SAR/AED/EGP/USD`) is **config data**, enforced as a
**fast-fail guard** in `createCheckoutSession()` / `authorize()` → `GatewayConfigurationException`
**before any HTTP** (a currency you did not enable is a **misconfiguration**, not a customer
decline). Method/currency locks (mada↔SAR, KNET↔KWD) are acquirer-enforced and gated by this
list — **never hardcoded in driver logic**.

### Idempotency — the package ledger ONLY

PayTabs documents no idempotency key. `cart_id ← ctx->idempotencyKey` (a generated UUID when
empty) is a **correlation** round-trip only — the package's DB-unique `idempotency_key` column
is the sole dedupe guarantee, and `GatewayUnavailableException` retries reuse the same ledger key.

### The zero-code claim — the LIGHTEST body of the seven (Tier 1 / 2 / 3)

PayTabs' `customer_details` is **optional** (the hosted page collects what it needs), so Tier 1
synthesis covers everything and the defaults block is genuinely tiny.

- **Tier 1 — synthesized** (in the driver): `cart_id ← idempotencyKey`; `cart_currency/cart_amount
  ← ctx->amount`; `cart_description ← defaults.cart_description ?? 'Order payment'`; `tran_class ←
  defaults.tran_class ?? 'ecom'`; `customer_details ← {name: customer.name ?? 'Customer', email:
  customer.email ?? defaults.customer_email, street1: defaults.customer_street}` — emitted ONLY
  when an email is resolvable; `return ← ctx->returnUrl`; `callback ← defaults.callback_url ??
  url({webhooks.prefix}/paytabs)`; `paypage_lang ← defaults.paypage_lang ?? 'en'`; `hide_shipping
  ← defaults.hide_shipping ?? true`.
- **Tier 2 — the one-time `paytabs.defaults` config block**: `customer_email`, `customer_street`,
  `cart_description`, `paypage_lang`, `callback_url`, `hide_shipping`, `tran_class` — set ONCE.
- **Tier 3 — per-charge `->withGatewayOptions([...])`** for real data. Every key shallow-replaces
  its synthesized top-level field; **PROTECTED, never overridable** (re-asserted AFTER the merge):
  `profile_id`, `tran_type`, `tran_ref`, `cart_amount`, `cart_currency`, `cart_id`, `callback`,
  `return`. `customer_details`, `shipping_details`, `cart_description`, `paypage_lang`,
  `hide_shipping`, `config_id`, `tokenise`, `user_defined` ARE overridable.

> **Honest framing.** PayTabs "zero-code" = **zero per-charge code + an optional ~3-line
> defaults block** — the STRONGEST zero-code claim of the regional drivers (customer data is
> optional at the API level; the hosted page collects what it needs).

---

## 9. Error mapping (`PayTabsErrorMapper`) + the 200-body decline trap

PayTabs has TWO error surfaces. `map()` handles a genuine non-2xx; a Direct op (capture /
void / refund) can also return **HTTP 200 whose `payment_result.response_status` is `E`/`D`**
— the driver branches on the BODY and routes that to `declineFromResult()` explicitly (the
Tabby "never trust the HTTP code alone" rule).

| Input | → Exception |
|---|---|
| 5xx / 429 (defensive; normally pre-caught by the trait) | `GatewayUnavailableException` (retryable) |
| 401 / 403 / an "Authentication failed. Check profile ID…" message | `GatewayConfigurationException` — pins the THREE-way pairing: `profile_id` + `server_key` + region `base_url` must ALL belong to the same profile (a region mismatch is the #1 cause) |
| a Direct-op business rejection ("not available" / "capture" / "void" / "refund" / "exceed") | `PaymentDeclinedException` (`capture_unavailable` / `void_unavailable` / `refund_exceeds_remaining` / `refund_unavailable` / `business_rule_rejected`) |
| a **200-body `E`/`D`** Direct-op result | `PaymentDeclinedException` (classified by needle; defaults to `declined`) |
| any other 4xx | `GatewayConfigurationException` |

---

## 10. Status mapping

`PayTabsStatusMapper` keys on the authoritative `payment_result.response_status` (never
`response_code`, which is diagnostic-only), branched on a case-folded `tran_type` where `A`
is polysemous. It fails LOUD (`UnmappedGatewayStatus`) on anything outside the authoritative
`A/H/P/V/E/D/X` set:

| Native | → `PaymentStatus` |
|---|---|
| `A` + sale / capture (default) | `Succeeded` |
| `A` + auth | `RequiresCapture` (the manual-capture auth-held state) |
| `A` + void / release | `Canceled` |
| `A` + refund | `Refunded` |
| `H` / `P` | `Processing` (anti-fraud hold / acquirer-pending) |
| `V` | `Canceled` |
| `E` / `D` | `Failed` |
| `X` | `Expired` |
| anything else (incl. a stray `C`) | **throws** `UnmappedGatewayStatus` (routes to the reconcile sweep, never a guess) |

---

## 11. Open decisions (sandbox-verify before the release tag)

1. **⚠ Test-card PANs are dashboard-gated** — PayTabs keeps the exact PANs behind the merchant
   dashboard login (no Amex test cards; the test page offers authorize/reject simulation). The
   entire suite is `Http::fake()`-driven; sandbox-verify the standard-network-PAN assumption
   only if live smoke-testing is wanted.
2. **IPN body exact shape** — assumed = the `/payment/query` transaction shape (snake_case,
   `tran_ref` / `payment_result.*` / `cart_id`, `previous_tran_ref` on children). `fromTransaction`
   reads defensively; a child with no parent pointer → 202-unmatched, slot preserved. Capture a
   real sandbox IPN and pin the fixture.
3. **`/payment/query` on an auth after capture(s) — the cumulative seam.** Does the query on the
   ORIGINAL `tran_ref` surface the captured breakdown for multi-partial cumulative? The
   single-capture common case is solid regardless (cumulative = this op's amount). The driver
   reads a first-class `captured_amount`/`captured`, else sums a `captures[]`/`transactions[]`
   list — verify the real field names. It deliberately does **not** read `tran_total` (that is
   the transaction's own total, not the order's cumulative captured — reading it would
   premature-close a first partial capture).
4. **Refund target on the authorize flow** — the driver refunds by the ORIGINAL `tran_ref` first
   (PayTabs chains via `previous_tran_ref`); if the sandbox rejects it, resolving the capture
   child is a one-method change.
5. **`X` (Expired) emission** — confirm whether an abandoned hosted page emits an `X` IPN or goes
   silent (the 20-min TTL). Either way the package's expiry sweep handles it.
6. **Return field-set drift across regions** — extra/renamed camelCase fields self-handle: the
   pre-image is rebuilt from WHATEVER arrived, and normalization never reads the return fields
   beyond `tranRef`/`signature`. The worked example locks the algorithm, not a field list.
7. **`http_build_query` encoding lock** — PHP defaults (RFC1738, `&`) reproduce PayTabs' own
   sample; a single sandbox return with a space/`+`-bearing value would confirm. A flip to
   RFC3986 is a one-arg change in ONE method.

---

## 12. Testing

Every test is **network-free** (`Http::fake()`) and every callback carries a genuinely-signed
`Signature` header (`PayTabsSignature::signRawBody` over the EXACT raw bytes) / signed return
(`signReturnFields`), never a hand-pasted digest:

- `tests/Feature/Conformance/PayTabsDriverConformanceTest.php` — the inherited driver
  conformance kit: the disclaim half (CreateIntent throws), the `(response_status × tran_type)`
  status table, the single-axis reference round-trip, and the signed + retrieve-confirmed
  return + webhook eventId **collapse** (Assertion 5b).
- `tests/Feature/PayTabsDriverFlowTest.php` — end-to-end through the real plumbing: sale
  initiate → row keyed on `tran_ref` → signed sale IPN → Succeeded; authorize → RequiresCapture
  → full capture (cumulative Succeeded) + partial (same-state) + two sequential partial captures
  → cumulative; void → Canceled; refund (partial → PartiallyRefunded → full → Refunded) increment
  accumulation; bad / absent Signature → 400; empty-server-key fail-closed; the signed return +
  `/payment/query` retrieve-confirm collapses onto the same slot; hostile gatewayOptions
  protected-key re-assertion; both flows boot + a disclaimed flow fails at boot.
- `tests/Unit/PayTabs{Config,Signature,StatusMapper,ErrorMapper,WebhookParser,Installer}Test.php`
  — the unit locks (the TWO worked-example verification schemes incl. the `'0'`-drop quirk + the
  never-re-serialize rule, the status table, the error split + the 200-body decline, fail-closed
  empty-key on both channels, the child-transaction routing, the fixed-sentinel dedupe
  discriminators, `alternateReferences === []`).
