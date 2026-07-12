# Tap Payments (KNET / mada / GCC cards / Benefit / Apple Pay) — integration guide

Tap is the package's **sixth** real gateway (v2.7.0) and the cleanest additive card
PSP so far: a hosted-page-first **card** gateway with **real auth-then-capture**,
genuine **card 3-D Secure**, a native **24h idempotency** window, and both webhook +
browser-return confirmation. The driver is **additive and zero-new-dependency** — it
rides `Concerns\SendsHttpRequests` (the Laravel HTTP client), so nothing is dragged
into `vendor/` and the Stripe / Paymob / MyFatoorah / Tabby / Tamara paths stay
byte-identical. It targets Tap's **v2 REST API** (`/v2/charges`, `/v2/authorize`,
`/v2/refunds`) on the SINGLE host `https://api.tap.company`.

Posture: **pure hosted-checkout card PSP** — `hosted_checkout` (or `authorize_capture`
for auth-then-capture) → capture-on-authorize → void → refund → a retrieve-confirmed
browser return. Every disclaim is **loud** (`supports()` honesty + `AbstractGateway`'s
capability gate + a boot-time `ConfigValidator` failure), never silent. The frozen
`GatewayDriver` contract, `NormalizedEvent`, and the `WebhookController` ingress are all
**untouched** — Tap needed **zero shared-code changes**.

---

## 1. Capability table (the honest `supports()`)

| `Capability` | Supported | Notes |
|---|---|---|
| `HostedCheckout` | ✅ | `createCheckoutSession()` → `POST /v2/charges` (`source.id: src_all`) → `transaction.url` redirect. Tap's primary integration mode. |
| `Authorize` | ✅ | `authorize()` → `POST /v2/authorize` → `auth_…` hold (the `auto` VOID/CAPTURE timer). Hosted-redirect-first like the charge. |
| `Capture` / `PartialCapture` | ✅ | via **charge-on-authorize** (`POST /v2/charges` with `source.id = auth_…`), amount ≤ authorized. **There is NO `/capture` endpoint** (§4). |
| `Void` | ✅ | `void()` → `POST /v2/authorize/{id}/void` — un-captured `auth_` holds only. |
| `Refund` / `PartialRefund` | ✅ | `refund()` → `POST /v2/refunds` (`charge_id`, full/partial, `reason` enum). |
| `ThreeDSecure` | ✅ **real card 3DS** | genuine card 3-D Secure folded into the hosted page via the `threeDSecure` flag (default `true`), redirect-only — the opposite of Tabby's BNPL OTP. No separate client-confirm primitive to gate. |
| `NativeIdempotency` | ✅ **real 24h window** | a genuine native window via the body field `reference.idempotent` (charges / authorize / refunds), NOT a header. The driver forwards `ctx->idempotencyKey` on charge/authorize and **derives** a deterministic key for capture/refund (§8). |
| `Webhooks` | ✅ | `hashstring` HMAC-SHA256 (hex) verify (§7) — the make-or-break. |
| `SupportsReturnConfirmation` (side-interface) | ✅ | retrieve-based `parseReturn()` (§6) — the `tap_id` on the redirect query is the **gateway-side** id, so there is **no `PaymentRepository` coupling** (unlike Tabby). |
| **`CreateIntent`** | ❌ **DISCLAIMED** | no PaymentIntent / `client_secret` inline-confirm model; the Card SDK tokenizes to a `tok_` that still resolves to token+charge. Boot-rejects `pay_now` / `payment_intent`. |
| **`ManageCustomers` / `OffSession` / `SetupIntent`** | ❌ **DEFERRED** | Tap genuinely HAS a vault (`cus_` / `tok_` / `card_` / `save_card` / `payment_agreement`), but the frozen `Contracts\ManagesCustomers` interface is **Stripe-vault-shaped** (`pm_` attach/detach, Search API, `invoice_settings`) and 5 of its 11 methods have **no Tap analogue** — implementing it would force dishonest throws. Deferred to a dedicated **Tap-native** vault wave (§9). The precedent: all four prior regional drivers disclaim it. |
| `NativeEventDedup` | ❌ | Tap sends no delivery/event id, and `transaction.created` is CONSTANT across a charge's transitions — the parser **synthesizes** a deterministic eventId via `Support\EventDedup` (§7). |
| `ConnectedAccounts` / `Transfers` / `Payouts` / `RefundManagement` | ❌ | Tap has `merchant.id` + refund `destinations` (marketplace), but that surface is out of scope for this driver pass. |

`retrieve()` is implemented (it is not capability-gated). Calling any disclaimed
primitive throws `UnsupportedCapability`, and a flow that *requires* a disclaimed
capability (`pay_now` / `payment_intent` → `CreateIntent`; `save_card` →
`SetupIntent` / `OffSession`) fails at **boot**, not on a live charge. `authorize_capture`
is **supported** (Tap has a real `authorize()`), unlike the BNPL drivers.

---

## 2. Configuration

```bash
php artisan payments:install --gateway=tap   # writes the TAP_* env keys + setup notes
```

Then uncomment the shipped `gateways.tap` block in `config/payments.php`:

```php
'tap' => [
    'driver' => \Gulf\Payments\Gateways\Tap\TapGateway::class,
    'secret_key' => env('TAP_SECRET_KEY'),         // sk_test_ / sk_live_ — Bearer + hashstring signing
    'base_url' => env('TAP_BASE_URL', 'https://api.tap.company'), // single host (override only for a proxy/mock)
    'merchant_id' => env('TAP_MERCHANT_ID'),       // OPTIONAL — marketplace/sub-merchant only
    'lang_code' => env('TAP_LANG_CODE', 'en'),     // hosted-page language (en|ar)
    'currencies' => ['KWD', 'SAR', 'AED', 'BHD', 'OMR', 'QAR', 'EGP', 'USD'], // config allow-list
    'timeout' => env('TAP_TIMEOUT', 30),
    'defaults' => [ /* the one-time zero-code block — see §8 */ ],
],
```

| Env key | Role |
|---|---|
| `TAP_SECRET_KEY` | The ONE `sk_…` key. It plays **two roles**: the Bearer token on every REST call AND the signing secret for the webhook `hashstring` (§7). **Environment IS the KEY PREFIX** — `sk_test_…` selects sandbox, `sk_live_…` selects production, on the **same host** either way (there is deliberately **no `test_mode` flag** and **no separate webhook secret**). An empty secret fails the driver AND fails the webhook **closed**. |
| `TAP_BASE_URL` | Blank ⇒ `https://api.tap.company` — a **single host** for BOTH environments (Tap has no separate sandbox host). Override only for a proxy/mock, never for region selection. |
| `TAP_MERCHANT_ID` | OPTIONAL `merchant.id` — needed only for marketplace / sub-merchant setups; sent only when non-empty. NOT a reference axis. |
| `TAP_LANG_CODE` | The hosted-page language (`en` \| `ar`). Blank ⇒ `en`. A header hint, not a credential. |

### Single host, key-prefix environment (test vs live is the KEY)

Paths and payloads are **identical** across both environments; there is **no separate
sandbox host**. `sk_test_` vs `sk_live_` selects the environment on the SAME host.

### Sandbox / test credentials

- KNET: `8888880000000001`, exp `09/30`, PIN `1234`.
- Visa (3DS): `4508750015741019`.
- mada: `4464040000000007`.
- CVV `100` = MATCH.
- A card **DECLINE is NOT a 4xx** — it is an HTTP `200` charge with `status:
  DECLINED/FAILED`, handled as a clean decline (§10).

---

## 3. Webhook + return registration

Tap posts the charge/authorize/refund object to the `post.url`. The package sets that
per-charge to `POST /payments/webhook/tap` on every `/v2/charges` and `/v2/authorize`
call, **or** you can configure it once globally in the Tap dashboard. For the browser
return, Tap appends `?tap_id=…` to your `redirect.url`; point it at
`GET /payments/webhook/tap/return` and enable
`config('payments.webhooks.return_url_enabled')` (§6). There is **no separate webhook
secret** — the `hashstring` is verified with the SAME `sk_…` key.

---

## 4. Supported flows + the capture-model wrinkle

### `hosted_checkout` — the card lifecycle

```php
// config/payments.php
'flows' => [
    'pay_link_tap' => ['gateway' => 'tap', 'strategy' => 'hosted_checkout', 'params' => ['mode' => 'payment']],
],
```

```php
$pending = Payments::flow('pay_link_tap')
    ->charge(Money::of('3.000', 'KWD'))   // MAJOR-unit decimals (KWD is 3-decimal)
    ->idempotencyKey($order->uuid)        // → reference.transaction/order/idempotent
    ->returnUrl(route('checkout.return')) // Tap auto-appends ?tap_id=…
    ->execute();

return redirect($pending->redirectUrl()); // → the Tap hosted card page (transaction.url)
```

```
createCheckoutSession() ─POST /v2/charges──▶ transaction.url redirect      row = Created
   webhook (CAPTURED)  ─────────────────────────────────────────────────▶ row = Succeeded
   Payments::refund()  ─POST /v2/refunds─────────────────────────────────▶ row = Refunded / PartiallyRefunded
```

### `authorize_capture` — real auth-then-capture

```php
'flows' => [
    'pay_auth_tap' => ['gateway' => 'tap', 'strategy' => 'authorize_capture', 'params' => ['capture' => 'manual']],
],
```

```
authorize() ─POST /v2/authorize──▶ transaction.url redirect                row = Created
   webhook (AUTHORIZED) ──────────────────────────────────────────────────▶ row = RequiresCapture   (PaymentAuthorized)
   Payments::capture($ref) ─POST /v2/charges{source.id:auth_} + GET /v2/authorize/{id}──▶
        full → CAPTURED →                                                   row = Succeeded         (PaymentCaptured)
        part → still AUTHORIZED →                                           row = RequiresCapture   (cumulative overlay)
   Payments::void($ref)   ─POST /v2/authorize/{id}/void──────────────────▶ row = Canceled
   Payments::refund($ref) ─resolve chg_ + POST /v2/refunds────────────────▶ row = Refunded / PartiallyRefunded
```

### ⚠ Capture = charge-on-authorize (there is NO `/capture` route)

`capture()` does NOT hit a `/capture` endpoint. It **creates a charge whose `source.id`
is the authorize id** (`POST /v2/charges`), THEN a **required follow-up
`GET /v2/authorize/{id}`**. The follow-up is not optional: the capture charge alone
cannot say whether the hold is now fully or partially captured, and the ledger
**overlays** `amount_captured` (SETs, never accumulates), so the driver returns the
**CUMULATIVE** captured total (Σ from the authorize retrieve). `void()` targets an
`auth_` hold only — a captured charge is reversed via `refund()`.

> **Capture-cumulative vs refund-increment asymmetry.** `capture()` returns the
> **cumulative** captured total (the ledger overlays it); `refund()` returns the
> **increment** of *this* call (`PaymentManager::refund` accumulates refunds itself,
> and `refundStatusFor` re-derives Refunded vs PartiallyRefunded from the ledger). Do
> not confuse them.

---

## 5. The reference model — single-axis PER FLOW

Tap keys a payment on the object the flow created, and the ledger row is **never
re-keyed** — so `alternateReferences` is always `[]` (the ingress alternate-reference
loop never runs — byte-identical):

| Flow | `gatewayReference` axis | Round-trips through |
|---|---|---|
| Charge / hosted checkout | the **charge id `chg_…`** | create response `id`; the return `tap_id` (= `chg_id`); the webhook object's top-level `id`; `retrieve()` / `refund()` key off it. |
| Authorize | the **authorize id `auth_…`** | create response `id`; the return `tap_id`; the auth webhook `id`; `capture()` / `void()` / `retrieve()` key off it (refund resolves the child `chg_` from a retrieve). |

**Refund-webhook normalization:** a refund object (`re_…`) posted to the refund's
`post.url` carries a `charge_id` pointing at the parent charge; the parser normalizes
its `gatewayReference` to that **parent `charge_id`** (the Paymob parent-transaction
analogue) — while still verifying the `hashstring` over the object's OWN `id`. No
alternate ref is needed (the parent `chg_` is already the row key).

`reference.transaction` / `reference.order` (= the idempotency key) are correlation
metadata only — never a ledger key. `merchant_id` is config, not a reference.

---

## 6. Browser return (`SupportsReturnConfirmation`) — retrieve-based, no repository

Tap appends `tap_id` (= the `chg_…` or `auth_…`) to your `redirect.url`. Because the id
is ON the return query (the MyFatoorah / Tamara posture), the return needs **no ledger
lookup** — the driver retrieves directly:

1. read `tap_id` (case-insensitively) — absent → `null` (unconfirmable → the ingress
   **200-ignores**; never a 400, never state);
2. prefix-branch `GET /v2/authorize/{id}` (`auth_`) or `GET /v2/charges/{id}` (else) —
   the TLS retrieve IS the integrity signal (the `SupportsReturnConfirmation` contract
   sanctions exactly this; **no `hashstring` is required on this channel**);
3. a transport failure → `GatewayUnavailableException` propagates (the return ingress
   500s; the webhook remains authoritative); a Tap "not found" → `WebhookSignatureException`
   → **400** (a forged id must not 200);
4. normalize via the **same** `TapWebhookParser` owner as the webhook → the return
   **collapses onto the webhook's dedupe slot** (identical `type` `tap.payment_updated`,
   identical eventId).

Degrades to webhook-authoritative automatically when `tap_id` is absent. Enable the
package's own return route with `config('payments.webhooks.return_url_enabled')`, or
publish the opt-in `TapReturnController` stub
(`payments:install --gateway=tap --stubs`).

---

## 7. Webhook verification — the `hashstring` (HMAC-SHA256 hex)

Tap signs each delivery with an **HMAC-SHA256 (hex)** over an ordered, `x_<name>`-labelled
field concatenation (the direct analogue of Paymob's HMAC), delivered in the
**`hashstring`** HTTP header and signed with the **Secret API Key** (`sk_…` — the SAME
key as Bearer auth). The covered order is **VERBATIM**:

```
"x_id" . id
      . "x_amount" . <amount, CURRENCY-DECIMAL-FORMATTED>   ← the trap
      . "x_currency" . currency
      . "x_gateway_reference" . reference.gateway           ← '' if absent, the LABEL stays
      . "x_payment_reference" . reference.payment
      . "x_status" . status
      . "x_created" . transaction.created                   ← Unix-ms string, verbatim
```

### ⚠ The amount-formatting trap

The `amount` MUST be decimal-formatted to the **currency's ISO-4217 scale** BEFORE
hashing: a 1 KWD charge hashes `x_amount3.000` (3 decimals: **KWD / BHD / OMR / JOD**), a
2 SAR charge hashes `x_amount2.00` (2 decimals: **AED / QAR / SAR / USD / EUR / GBP /
EGP**). The driver formats it **float-free via brick/money** (no hand-rolled table). A
naive verifier that hashes the raw JSON amount (`x_amount3`), or **drops the empty
`x_gateway_reference` label**, rejects EVERY real webhook.

- **Fail-closed on an empty configured secret.** `hash_hmac(…, '')` is
  attacker-computable, so `TapWebhookParser::fromWebhook` rejects **every** delivery with
  `missing_webhook_secret` **before** touching the body when `secret_key` is unset (the
  Paymob / MyFatoorah / Tabby precedent).
- The `hashstring` header is read **case-insensitively**. Absent/empty → `missing_signature`;
  `hash_equals` mismatch → `signature_mismatch`. All are `WebhookSignatureException` →
  ingress **400**, state untouched.
- `parseWebhook` is a PURE verify+normalize — **no inline retrieve** (no HTTP inside the
  ingest transaction). The retrieve-based return channel needs no secret.
- **Invoice** webhooks use a DIFFERENT field order (`x_id . x_amount . x_currency .
  x_updated . x_status . x_created`) — this driver handles charges/authorize/refunds only;
  invoices are **deferred** and never verified here.

### Dedupe / eventId (the deterministic collapse)

Tap sends **no native event id**, and `transaction.created` is the charge's CREATION
time — **identical on every transition** of that charge — so the timestamp axis is
**excluded** from the dedupe key (a fixed sentinel stands in), and per-logical-event
uniqueness rides the canonical reference + a status component with a cumulative money
discriminator:

| Logical transition | component |
|---|---|
| CAPTURED (charge success / full capture) | `succeeded:{capturedMinor}` |
| AUTHORIZED (auth hold) | `requires_capture` |
| VOID / VOIDED / CANCELLED | `canceled` |
| ABANDONED / TIMEDOUT | `expired` |
| FAILED / DECLINED / RESTRICTED | `failed` |
| refund object, refunds cumulative | `refunded:{refundedMinor}` |

Both channels compute the component off the same object shape → identical by
construction, so a webhook and its retrieve-based return twin claim the **same** dedupe
slot (applied at most once). Two distinct partial refunds carry different cumulative →
distinct slots. `occurredAt` stays REAL (drives the monotonic stale guard only).

---

## 8. Amounts + idempotency + zero-code

### Amounts

Tap wants **major-unit decimals** as a **string** (`"3.000"` KWD, `"2.00"` SAR) — never
minor units, never a PHP float (brick/money's ISO-4217 exponent data is the precision
source of truth; `Money::of` throws `RoundingMode::UNNECESSARY` on over-precision). Tap's
create minimum is `0.100`.

### Currency allow-list (a config axis)

`gateways.tap.currencies` (default `KWD/SAR/AED/BHD/OMR/QAR/EGP/USD`) is **config data**,
enforced as a **fast-fail guard** in `createCheckoutSession()` / `authorize()` →
`GatewayConfigurationException` **before any HTTP** (a currency you did not enable is a
**misconfiguration**, not a customer decline). Method/currency locks (KNET↔KWD, mada↔SAR)
are gated by this list + the `src_all` default — **never hardcoded in driver logic**.

### Idempotency — the native 24h `reference.idempotent` window

`supports(NativeIdempotency) = true` — a genuine native window. On charge/authorize the
driver forwards `ctx->idempotencyKey` into `reference.idempotent` (empty key attaches
nothing — the `ForwardsIdempotency` philosophy). Capture/refund carry no caller key, so
the driver **derives** one:

```php
$key = 'gp_'.substr(hash('sha256', $operation.':'.$gatewayReference.':'.$amountComponent), 0, 40);
// $operation ∈ {capture, refund}; $amountComponent = $amount?->minorUnits() ?? 'full'
```

A retry of the same logical op → identical key → Tap's 24h window dedups. `'full'` keeps a
null-amount retry stable; `reason` is excluded. **Documented edge:** two
**intentionally-distinct** partial ops of the **identical** amount collide — the escape is
a different amount or one combined op. The package ledger remains the PRIMARY dedupe
guarantee; Tap's window is belt-and-braces.

### The zero-code claim — honest framing (Tier 1 / 2 / 3)

Tap's `/v2/charges` body needs `customer{first_name, email, phone{country_code, number}}`,
`source{id}`, `redirect{url}`, `post{url}` — some of which `FlowContext` does not carry.

- **Tier 1 — synthesized defaults** (in the driver): `customer.first_name ←
  splitName(customer.name)[0] ?? 'Customer'`, `source.id ← 'src_all'`, `redirect.url ←
  returnUrl`, `post.url ← url({webhooks.prefix}/tap)`, `threeDSecure ← true`.
- **Tier 2 — the one-time `tap.defaults` config block** (~5 static lines set ONCE):
  `customer_email`, `customer_phone`, `source_id`, `three_d_secure`, `description`, `lang`,
  `post_url`, `auto`. **This is the honest core of the claim.**
- **Tier 3 — per-charge `->withGatewayOptions([...])`** for real data. Every key shallow-
  replaces its synthesized top-level field; **PROTECTED, never overridable:** `amount`,
  `currency`, `reference.idempotent`, `redirect.url`, `post.url` (re-asserted AFTER the
  merge). `source`, `customer`, `threeDSecure`, `description`, `metadata`, `auto` (authorize)
  ARE overridable.

> **Honest framing.** "zero-code" for Tap = **zero per-charge code + a one-time defaults
> block**. Placeholder customer/phone data is accepted (Tap does not KYC-score like BNPL),
> but real data via Tier 3 is recommended for Apple Pay / saved-source paths.

---

## 9. Error mapping (`TapErrorMapper`) + deferred surfaces

A card DECLINE is **NOT an error** — it is an HTTP `200` charge with `status:
DECLINED/FAILED`, handled as a clean decline by the status mapper. `TapErrorMapper` only
ever sees a genuine non-2xx:

| Input | → Exception |
|---|---|
| 5xx / 429 (defensive; normally pre-caught by the trait) | `GatewayUnavailableException` (retryable) |
| 401 / 403 | `GatewayConfigurationException` (bad `sk_` key) |
| void against a missing/unvoidable authorize (Tap code `1115`) | `PaymentDeclinedException` `void_authorize_not_found` (MUST-NOT-retry) |
| refund against a non-captured charge | `PaymentDeclinedException` `refund_precondition` |
| other business needles ("declined" / "insufficient" / "exceed" / "already …") | `PaymentDeclinedException` `business_rule_rejected` |
| any other 4xx | `GatewayConfigurationException` |

**Deferred (loud, not silent):**

- `pay_now` / `payment_intent` (**CreateIntent**), `save_card` / `subscription` /
  `deposit_balance` (**SetupIntent / OffSession**) — rejected by `ConfigValidator` at boot.
- The **`cus_` / `tok_` / `card_` / `save_card` / `payment_agreement` vault** — genuinely
  Tap-shaped and genuinely valuable, but it does not fit the Stripe-vault-shaped
  `ManagesCustomers` interface (§1), so it is deferred to a **Tap-native** vault wave (a
  forced fit would require five dishonest throws).
- **Invoices** (a different `hashstring` order, §7), marketplace `merchant.id` /
  `destinations`, and refund-object CRUD — out of scope for this pass.

---

## 10. Status mapping

Tap uses one UPPERCASE status enum on both the webhook and the REST retrieve.
`TapStatusMapper` fails LOUD (`UnmappedGatewayStatus`) on the unrecognized:

| Native `status` | → `PaymentStatus` |
|---|---|
| `CAPTURED` | `Succeeded` |
| `AUTHORIZED` | `RequiresCapture` (the manual-capture auth-held state) |
| `VOID` / `VOIDED` / `CANCELLED` | `Canceled` |
| `ABANDONED` / `TIMEDOUT` | `Expired` |
| `FAILED` / `DECLINED` / `RESTRICTED` | `Failed` |
| `INITIATED` | the **parser 200-ignores** it (`isIgnorableStatus`); `fromStatus()` throws by design |
| `UNKNOWN` / anything else | **throws** `UnmappedGatewayStatus` (routes to the reconcile sweep, never a guess) |

The **create-response axis** is separate: `fromCreateResponse()` maps `INITIATED`→`Created`,
`AUTHORIZED`→`RequiresCapture`, `CAPTURED`→`Succeeded`, `FAILED`/`DECLINED`→`Failed`.

---

## 11. Open decisions (sandbox-verify before the release tag)

1. **⚠ `GET /v2/authorize/{id}` shape** — does it surface (a) the cumulative captured
   amount and (b) the child charge id(s) for the multi-partial-capture cumulative (§4) and
   the authorize-flow refund's `chg_` resolution? The single-capture common case is solid
   regardless (cumulative = this capture; `chg_` = the capture response's own id). The
   driver already tries a first-class `captured_amount` then sums the child
   `transactions[]`/`charges[]` — verify the real field names.
2. **Refund-webhook `x_id` source** — for a refund object (`re_…`), is `x_id` the refund id
   or the parent `charge_id`? The parser verifies over the object AS RECEIVED and normalizes
   to the parent `charge_id` regardless (§5). Pin the needle from a real sandbox refund.
3. **`tap_id` prefix on the authorize-flow return** — confirm the return `tap_id` is the
   `auth_…` (so the `str_starts_with('auth_')` retrieve branch fires). Either way the
   retrieve resolves.
4. **`UNKNOWN` charge status** — mapped to `UnmappedGatewayStatus` (loud) rather than a
   guessed terminal; confirm the sandbox never emits it on a resolved terminal.
5. **`transaction.created` epoch units** — pinned as Unix **milliseconds** (`(int)($ms/1000)`
   for `occurredAt`). A wrong epoch never breaks the collapse (the dedupe uses the fixed
   sentinel; `occurredAt` falls back to now-UTC).
6. **`auto` object on authorize** — confirm the `{type, time}` hours range (1–168) and that
   omitting it defaults sensibly. Config-defaulted (`defaults.auto`).

---

## 12. Testing

Every test is **network-free** (`Http::fake()`) and every callback carries a genuinely-
signed `hashstring` (`TapHashstring::sign`, never a hand-pasted digest):

- `tests/Feature/Conformance/TapDriverConformanceTest.php` — the inherited driver
  conformance kit: the disclaim half (CreateIntent throws), the UPPERCASE status table +
  the VOID/CANCELLED/ABANDONED/FAILED buckets, the single-axis reference round-trip, and
  the retrieve-based return+webhook eventId **collapse** (Assertion 5b).
- `tests/Feature/TapDriverFlowTest.php` — end-to-end through the real plumbing: charge
  initiate → row keyed on `chg_` → signed CAPTURED webhook → Succeeded; authorize →
  RequiresCapture → full capture (cumulative Succeeded) + partial (same-state) + two
  sequential partial captures → cumulative; void → Canceled; refund (partial →
  PartiallyRefunded → full → Refunded) increment accumulation; bad / absent hashstring →
  400; empty-secret fail-closed; the retrieve-confirmed return collapses onto the same
  slot; hostile gatewayOptions protected-key re-assertion; a disclaimed flow fails at boot.
- `tests/Unit/Tap{Config,Hashstring,StatusMapper,ErrorMapper,WebhookParser,Installer}Test.php`
  — the unit locks (the `x_`-labelled worked examples + the amount-format trap, the status
  table, the error split, fail-closed empty-secret, the refund→parent normalization, the
  dedupe cumulative discriminators, `alternateReferences === []`).
