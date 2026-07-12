# MyFatoorah (Kuwait / GCC / MENA) — integration guide

MyFatoorah is the package's **third** real gateway (v2.3.0) and the first realization of
the **hosted-page-first PSP family**: the customer is redirected to MyFatoorah's own
invoice page and picks their method there (KNET, mada, Visa/Mastercard, Apple Pay, …).
The driver is **additive and zero-new-dependency** — it rides `Concerns\SendsHttpRequests`
(the Laravel HTTP client), so nothing is dragged into `vendor/` and the Stripe/Paymob
paths stay byte-identical. It targets MyFatoorah's **v2 API** (`SendPayment` /
`GetPaymentStatus` / `MakeRefund`); v3 (embedded sessions, idempotency keys) is out of
scope.

Posture: **smallest-viable-solid** — `hosted_checkout` + refunds (full / partial /
repeated partial) + Webhook V2 + a retrieve-confirmed browser return. Every disclaim is
**loud** (`supports()` honesty + `AbstractGateway`'s capability gate + a boot-time
`ConfigValidator` failure), never silent.

---

## 1. Capability table (the honest `supports()`)

| `Capability` | Supported | Notes |
|---|---|---|
| `HostedCheckout` | ✅ | `createCheckoutSession()` → `POST /v2/SendPayment` → redirect to `Data.InvoiceURL`. |
| `Refund` / `PartialRefund` | ✅ | `refund()` → `POST /v2/MakeRefund` by `InvoiceId`; repeated sequential partials until fully refunded. |
| `ThreeDSecure` | ✅ (implicit) | 3DS/OTP happens on the hosted page; the next-action is always `ActionType::Redirect`. |
| `Webhooks` | ✅ | Webhook V2, `MyFatoorah-Signature` verified (§7). |
| `CreateIntent` | ❌ | Embedded/intent is **v3-only**; MyFatoorah says not to use v2 for embedded. |
| `Authorize` / `Capture` / `PartialCapture` / `Void` | ❌ | v2 is capture-on-pay — **no `CapturePayment`/`VoidPayment` v2 endpoint** exists to implement. A webhook `Transaction.Status = AUTHORIZE` throws `UnmappedGatewayStatus` (a hold-mode account the driver does not model). |
| `NativeIdempotency` | ❌ | v2 has none. The package's DB-unique `idempotency_key` (echoed as `CustomerReference`) is the dedup. |
| `NativeEventDedup` | ❌ | The webhook `Event.Reference` is a delivery id, not a stable per-logical-event id — synthesized via `Support\EventDedup` (§6). |
| `OffSession` / `SetupIntent` / `ManageCustomers` | ❌ | No v2 customer/vault surface. |
| `ConnectedAccounts` / `Transfers` / `Payouts` / `RefundManagement` | ❌ | The Suppliers / marketplace subsystem is **deferred whole** (its own onboarding + webhook surface), never half-implemented via the `Suppliers[]` param. |

`retrieve()` is implemented (it is not capability-gated). Calling any disclaimed primitive
throws `UnsupportedCapability`, and a flow that *requires* a disclaimed capability
(`pay_now`/`payment_intent` → `CreateIntent`; `book_pay_later`/`authorize_capture` →
`Authorize`) fails at **boot**, not on a live charge.

---

## 2. Configuration

```bash
php artisan payments:install --gateway=myfatoorah   # writes the MYFATOORAH_* env keys + setup notes
```

Then uncomment the shipped `gateways.myfatoorah` block in `config/payments.php`:

```php
'myfatoorah' => [
    'driver' => \Gulf\Payments\Gateways\MyFatoorah\MyFatoorahGateway::class,
    'api_token' => env('MYFATOORAH_API_TOKEN'),           // Bearer; portal → Integration Settings → API Key
    'webhook_secret' => env('MYFATOORAH_WEBHOOK_SECRET'), // portal → Webhook Settings (V2; mandatory)
    'base_url' => env('MYFATOORAH_BASE_URL', 'https://apitest.myfatoorah.com'),
    'timeout' => env('MYFATOORAH_TIMEOUT', 30),
],
```

| Env key | Role |
|---|---|
| `MYFATOORAH_API_TOKEN` | The ONE Bearer token on every call (`Authorization: Bearer {token}`). Portal → **Integration Settings → API Key** (max 5 keys/account). **Country-scoped** — one token per enabled country. |
| `MYFATOORAH_WEBHOOK_SECRET` | Portal → **Webhook Settings** secret. **Mandatory for Webhook V2** — callbacks are unverifiable without it. Never transmitted (local HMAC recompute only). |
| `MYFATOORAH_BASE_URL` | The API host. **Blank ⇒ the SANDBOX** (`https://apitest.myfatoorah.com`). |

### Base URL is a config axis (test vs live is the token **and** the URL)

Unlike Paymob ("region is the base URL; test vs live is the KEYS"), MyFatoorah's sandbox
is a **different host**, and the token is **country-scoped** and must match its host.
There is deliberately **no `test_mode` flag** — the token + URL pair expresses it.

| Environment / Country | `base_url` |
|---|---|
| Sandbox (all countries) — **shipped default** | `https://apitest.myfatoorah.com` |
| Kuwait, Bahrain, Jordan, Oman | `https://api.myfatoorah.com` |
| UAE | `https://api-ae.myfatoorah.com` |
| Saudi Arabia | `https://api-sa.myfatoorah.com` |
| Qatar | `https://api-qa.myfatoorah.com` |
| Egypt | `https://api-eg.myfatoorah.com` |

A multi-country merchant runs **one configured gateway block per country** (or a tenancy
resolver overriding the credentials per request) — the config schema needs no new axis,
exactly like Paymob's region ruling.

### Sandbox

- Self-register a demo merchant at `https://registertest.myfatoorah.com/en/` (choose
  Kuwait, skip bank details) for your own test token, or use MyFatoorah's shared public
  sandbox token from their docs.
- Test cards (from MyFatoorah's docs — verify against your own sandbox):

  | Method | Card / Account | Expiry | CVV / OTP | Result |
  |---|---|---|---|---|
  | Visa/MC | `4508750015741019` | any | any | success |
  | KNET | `8888880000000001` | 09/30 | any 4-digit | captured |
  | mada | `4464040000000007` | 02/29 | 123 | capture |
  | AMEX | `345678901234564` | 05/21 | 1000 | decline (unspecified failure) |
  | Benefit | `4550120123456789` | — | — | expired-card decline |
  | STC Pay | mobile `0557877988` | — | OTP `1234` | — |

  Apple Pay sandbox testing rides Apple's own StoreKit tester accounts (no MyFatoorah
  test credential); it has no driver impact (the hosted page owns it).

---

## 3. Portal webhook (V2) + CallBackUrl setup

The things the package **cannot** configure remotely — do these in the MyFatoorah portal:

1. **Enable Webhook V2** — portal → Integration Settings → **Webhook Settings**: set an
   HTTPS endpoint (valid SSL cert, no self-signed), choose **Webhook Version = V2**, set
   the **secret** (into `MYFATOORAH_WEBHOOK_SECRET`), pick the **PAYMENT_STATUS_CHANGED**
   + **REFUND_STATUS_CHANGED** events, and set retries (max 5 / delay max 180s). The
   driver also sets a per-request `WebhookUrl`, but the portal feature must still be **ON**
   for events to be signed and delivered.
2. **Point `CallBackUrl` AND `ErrorUrl`** at the return route (§6). These URLs must be
   **≤ 254 chars** and **cannot be localhost** (use a tunnel in dev).

The package self-wires the webhook URL to `POST {webhooks.prefix}/myfatoorah` (default
`POST /payments/webhook/myfatoorah`).

---

## 4. Supported flows

### `hosted_checkout`

```php
// config/payments.php
'flows' => [
    'pay_link_myfatoorah' => [
        'gateway' => 'myfatoorah',
        'strategy' => 'hosted_checkout',
        'params' => ['mode' => 'payment'],
    ],
],
```

```php
$pending = Payments::flow('pay_link_myfatoorah')
    ->charge(Money::of('12.500', 'KWD'))   // MAJOR-unit decimals — KWD is 3-decimal
    ->idempotencyKey($order->uuid)         // → CustomerReference, echoed end-to-end
    ->execute();

return redirect($pending->redirectUrl());   // → Data.InvoiceURL (the hosted invoice page)
```

The `SendPayment` body carries `InvoiceValue` (exact-scale MAJOR-unit string),
`DisplayCurrencyIso`, `CustomerName` (falls back to `"Customer"`), `NotificationOption =
LNK` (response-body only — the package performs the redirect itself), `CustomerReference`
(= your idempotency key), `CallBackUrl`/`ErrorUrl` (= the flow's return/cancel URLs) and
the self-wired `WebhookUrl`. Extra fields (`UserDefinedField`, `Language`, `InvoiceItems`,
`CustomerMobile`, …) ride through `->withGatewayOptions([...])` — merged additively, the
explicit keys always win.

### Refunds (full + partial + repeated partial)

```php
Payments::refund($payment, Money::of('5.000', 'KWD'));   // partial — MakeRefund by InvoiceId
Payments::refund($payment);                              // full — resolves InvoiceValue via one retrieve()
```

`MakeRefund` is keyed on the **original `InvoiceId`** (the row key never changes). A
**null (full) refund** resolves `Data.InvoiceValue` via one `GetPaymentStatus` first.
`GetPaymentStatus` does not expose refunded-so-far, so a **full refund after prior
partials is rejected by MyFatoorah** (→ a `refund_exceeds_remaining` decline) — **pass
explicit amounts when chaining partials**.

> **No idempotency on v2 `MakeRefund`.** MyFatoorah warns "send one refund request each
> time to avoid duplicate partial refunds." The package's ledger/dedup layer is the guard
> — never retry a refund blindly.

> **The `REFUND_STATUS_CHANGED` webhook is a status confirmation, not an amount write.**
> The `MakeRefund` API path is the authoritative writer of the cumulative `amount_refunded`
> ledger; the Code-2 refund webhook only confirms the refund reached `REFUNDED`. Its signed
> `Amount.ValueInBaseCurrency` is a **per-refund delta**, and the ledger slot is **absolute**
> (built for Stripe's cumulative `charge.refunded`), so writing the delta there would regress
> the cumulative on the 2nd+ partial — the webhook therefore emits **no** `amountRefunded`.
> A **portal-initiated refund** (done outside this package) is not reflected in the amount
> ledger by the webhook alone; `retrieve()` / reconcile is the authority for those.

---

## 5. The reference model — single-axis `InvoiceId`

The ledger row is keyed on the `InvoiceId` and is **never re-keyed**. The same `InvoiceId`
round-trips through every channel, so `alternateReferences` is always `[]` (the ingress
alternate-reference loop never runs — byte-identical):

| Channel | Where the `InvoiceId` appears |
|---|---|
| `SendPayment` response | `Data.InvoiceId` → the row's `gateway_reference` |
| `PAYMENT_STATUS_CHANGED` webhook | `Data.Invoice.Id` (HMAC-covered) |
| `REFUND_STATUS_CHANGED` webhook | `Data.ReferencedInvoice.Id` (HMAC-covered) — the ORIGINAL invoice |
| Browser return | `?paymentId` → `GetPaymentStatus` → `Data.InvoiceId` |
| `retrieve()` | queried by `InvoiceId`; echoes `Data.InvoiceId` |

`CustomerReference` (= your idempotency key) / `UserDefinedField` are correlation metadata
only (echoed everywhere, HMAC-covered as `Invoice.ExternalIdentifier` on the payment
webhook) — never a lookup axis (`CustomerReference` is not guaranteed unique). `PaymentId`
(per-attempt) is the return-channel input key and a dedupe component, never a ledger key.

---

## 6. Browser return (`SupportsReturnConfirmation`) — retrieve-based

MyFatoorah 302s the browser back to your `CallBackUrl`/`ErrorUrl` with **`?paymentId=…`
appended, UNSIGNED**. There is no HMAC over the query, so the integrity signal is a
**server-side retrieve**: `parseReturn()` reads `paymentId` (case-insensitively), calls
`GetPaymentStatus` by `PaymentId`, and normalizes the authoritative response.

- no `?paymentId` → returns `null` (unconfirmable → the ingress **200-ignores**);
- a "not found / invalid key" MyFatoorah error → `WebhookSignatureException` → **400** (a
  forged `paymentId` must never 200);
- a transport failure → `GatewayUnavailableException` propagates (the return ingress 500s;
  the **webhook remains the authoritative channel**).

The return and its webhook for the same transition synthesize the **identical**
`EventDedup` id, so they collapse onto **one dedupe slot** (applied at most once). Because
MyFatoorah shares no timestamp between the two channels, the dedupe key excludes the time
axis (a fixed sentinel stands in) and keys on `InvoiceId` + `"{status}:{PaymentId}"` —
`Transaction.PaymentId` is HMAC-covered on the webhook and IS the return's own query
input, so both channels compose the identical string.

Enable the package's own return route with `config('payments.webhooks.return_url_enabled')`
(→ `GET /payments/webhook/myfatoorah/return`, a bare 200), or publish the opt-in
`MyFatoorahReturnController` stub (`payments:install --gateway=myfatoorah --stubs`) to
route the customer to your own success/pending page after the confirmation.

---

## 7. HMAC verification (the highest-risk area)

**Algorithm** — `MyFatoorah-Signature` = `base64(HMAC-SHA256(message, secret))`, where the
message is an **event-type-specific ordered `Key=Value,…` list** (NOT the raw body). A
null/missing field keeps its key with an empty value (`Key=`), never the literal `null`,
never dropped. The header is read case-insensitively; a bad/absent signature →
`WebhookSignatureException` → 400 (state untouched).

**Fail-closed on a missing secret.** If `MYFATOORAH_WEBHOOK_SECRET` is unset (empty),
`parseWebhook()` rejects **every** delivery with `missing_webhook_secret` → 400 before
looking at the body — an empty HMAC key is computable by anyone, so verifying against it
would accept attacker-forged `Succeeded` confirmations. (The retrieve-based return channel
needs no secret; it carries no HMAC and confirms via a TLS `GetPaymentStatus`.) This
matches the Stripe/Paymob precedent. `parseWebhook()` dispatches on
`Event.Code` (with an `Event.Name` fallback) **before** verifying — codes 3–7
(`BALANCE_TRANSFERRED`, `SUPPLIER_*`, `RECURRING_UPDATES`, `DISPUTE_*`) return `null`
(200-ignored, unverified by necessity — no field list is implemented for them, and `null`
never reaches state).

Field orders (the working assumption — isolated to `MyFatoorahHmac`):

- **`PAYMENT_STATUS_CHANGED` (Code 1):** `Invoice.Id, Invoice.Status, Transaction.Status,
  Transaction.PaymentId, Invoice.ExternalIdentifier`
- **`REFUND_STATUS_CHANGED` (Code 2):** `Refund.Id, Refund.Status,
  Amount.ValueInBaseCurrency, ReferencedInvoice.Id`

> ### ⚠ Open Decision 1 — verify the HMAC field order against your sandbox before production
>
> MyFatoorah's docs publish **two conflicting** payment-event field lists: the compact
> 5-field per-event list above (the Payment Status Data Model page — the working
> assumption, being the more specific/recent source) vs a 20-field alphabetical list on
> the general Webhook Signature page (likely the legacy v1 shape). **Neither is trusted
> blindly.** Before going live, capture a REAL signed `PAYMENT_STATUS_CHANGED` delivery
> (portal test/resend trigger), and confirm both the field set **and** the numeric value
> rendering (`"30"` vs `"30.0"`) match `MyFatoorahHmac::PAYMENT_FIELDS`. Pinning it is a
> **one-const change** plus the worked-example unit test — the field lists live ONLY in
> `MyFatoorahHmac::PAYMENT_FIELDS` / `::REFUND_FIELDS` and are never re-derived at runtime.

The refund query-param casing (`?paymentId`) is likewise unverified — the driver reads it
case-insensitively, so any casing resolves. Capture the real redirect in the same sandbox
pass.

---

## 8. Amounts — decimal MAJOR units

MyFatoorah wants **major-unit decimals** (`InvoiceValue: 12.500` KWD, never `12500` fils).
The driver sends the exact-scale decimal **string** from `Money::amount()` (`"12.500"`
KWD, `"100.00"` USD, `"500"` JPY) — never a PHP float, so a binary-float rounding error can
never touch a customer's money. brick/money's ISO-4217 exponent data is the precision
source of truth (there is no hand-rolled exponent table). Inbound amounts use
`Money::of()` with `RoundingMode::UNNECESSARY`, so an over-precise amount is dropped to
`null` (reconcile then supplies truth) rather than silently rounded.

Money discipline on the payment webhook: **no amount field is HMAC-covered** on
`PAYMENT_STATUS_CHANGED`, so the event emits **no** gateway-grade `Money` — the flow
advances on the row's own amount and `retrieve()`/reconcile (or the retrieve-based return)
supplies the authoritative captured amount. `REFUND_STATUS_CHANGED` **also emits no**
`amountRefunded`: although its `Amount.ValueInBaseCurrency` is HMAC-covered, that value is a
**per-refund delta** while the ledger slot is **absolute/cumulative**, so writing it would
regress the cumulative on the 2nd+ sequential partial. The refund webhook is a status
confirmation only — the `MakeRefund` API path owns the authoritative cumulative and
`retrieve()`/reconcile backstops portal-initiated refunds (the per-refund figure stays
observable in the raw payload).

---

## 9. Status mapping (two vocabularies)

The v2 REST response and the Webhook V2 payload use **different status vocabularies**, so
there are two tables. Both fail LOUD (`UnmappedGatewayStatus`) on the unrecognized — they
never guess.

**Webhook (`fromWebhook`)** — transaction status first, invoice rollup as fallback:

| Input | → `PaymentStatus` |
|---|---|
| `Transaction.Status = SUCCESS` | Succeeded |
| `Transaction.Status = FAILED` | Failed |
| `Transaction.Status = CANCELED` | Canceled |
| `Transaction.Status = AUTHORIZE` | **throws** (holds are disclaimed) |
| no txn status, `Invoice.Status = PAID` | Succeeded |
| no txn status, `Invoice.Status = PENDING` | Processing |

**REST inquiry (`fromInquiry`)**:

| Input | → `PaymentStatus` |
|---|---|
| `InvoiceStatus = Paid` | Succeeded |
| `InvoiceStatus = Expired` | Expired |
| `InvoiceStatus = Canceled` | Canceled |
| `InvoiceStatus = Pending`, matched txn `Succss`\|`Success` | Succeeded |
| `InvoiceStatus = Pending`, matched txn `Failed` | Failed |
| `InvoiceStatus = Pending`, matched txn `InProgress` / none | Processing |

Both `Succss` (the docs' own misspelling) and `Success` map to Succeeded defensively —
sandbox-confirm which your live accounts emit.

---

## 10. Deferred / disclaimed (loud, not silent)

- `pay_now`/`payment_intent` (**CreateIntent**), `book_pay_later`/`authorize_capture`
  (**Authorize/Capture/Void**), `deposit_balance`/`subscription`/`save_card`
  (**OffSession/SetupIntent**) — rejected by `ConfigValidator` at boot.
- **Suppliers / marketplace** (`Suppliers[]`, `MakeSupplierRefund`, supplier webhooks) —
  deferred whole, as a subsystem.
- **Embedded / v3** sessions, `ExecutePayment` direct-method flows, `InitiatePayment`
  method discovery, `GetWebhooks` backfill — out of v2.3.0 scope.
- A `REFUND_STATUS_CHANGED` with `Refund.Status = CANCELED` returns `null` (200-ignored) —
  a refund-cancel is a ledger down-correction handled by reconcile/`retrieve()` in v2.3.0.

---

## 11. Testing

Every test is **network-free** (`Http::fake()`) and every signed callback is built through
`MyFatoorahHmac::signPayment()` / `signRefund()` (genuinely-valid fixtures, never
hand-pasted signatures):

- `tests/Feature/Conformance/MyFatoorahDriverConformanceTest.php` — the inherited driver
  conformance kit: the disclaim half (CreateIntent/Authorize/Capture/Void throw), both
  status vocabularies, the single-axis reference round-trip, and the retrieve-based
  return+webhook eventId **collapse** (Assertion 5b).
- `tests/Feature/MyFatoorahDriverFlowTest.php` — end-to-end through the real plumbing:
  initiate → row keyed on `InvoiceId` → signed webhook → Succeeded → the retrieve-confirmed
  return collapses onto the same slot → bad-signature 400 → refund (full + partial) →
  disclaimed flow fails at boot.
- `tests/Unit/MyFatoorah{Hmac,StatusMapper,ErrorMapper,Config,WebhookParser,Installer}Test.php`
  — the unit locks (the `MyFatoorahHmacTest` worked examples are the pin for Open Decision 1).
