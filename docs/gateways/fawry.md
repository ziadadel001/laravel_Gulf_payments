# Fawry / FawryPay (Egypt) — integration guide

Fawry is the package's **ninth** real gateway (v2.10.0) — Egypt's dominant "pay-anywhere" network:
a hosted card page, mobile wallets, and the reference-code **`PayAtFawry`** cash-at-outlet model.
You integrate it with **config + facade calls only** — zero application code, the same "any flow,
any option" contract as every other driver.

Two things make Fawry distinctive, and neither needs a core change:

1. **The long-lived pending-reference (cash) model.** A `PayAtFawry` charge returns **no redirect**:
   the driver hands back a `referenceNumber` and the row sits at the existing **`processing`**
   status — for **days** — until the customer pays cash at any Fawry outlet / ATM / app; only the
   Notification V2 webhook flips it to `PAID`. This is a state **duration**, not a new operation
   (§4).
2. **The webhook verify is a PLAIN secret-suffixed SHA-256 — NOT HMAC.**
   `hash('sha256', field-concatenation . secure_key)` compared with `hash_equals`. Reaching for
   `hash_hmac` (the reflex from Tap/Paymob/PayTabs) rejects every real webhook (§7).

The frozen `GatewayDriver` contract, `RedirectAction`, `ActionType`, `NormalizedEvent`,
`PaymentStateMachine`, and the `WebhookController` ingress are all **byte-identical**; **zero new
Composer dependencies** (the driver rides `Concerns\SendsHttpRequests`, no SDK). A non-Fawry
install never loads a line of Fawry.

## 1. Capability table (the honest `supports()`)

| Capability | Value | What Fawry does |
|---|---|---|
| `HostedCheckout` | ✅ | ONE `createCheckoutSession()` branched by method (§4): `PayAtFawry` / `MWALLET` → the pending-reference outcome (`processing`, `referenceNumber` in raw, NO redirect); `CARD` → a signed **`RedirectPost`** to the hosted page |
| `Authorize` | ✅ **card, token-first** | a card charge + `authCaptureModePayment: true` — a Fawry `card_token` via `->withGatewayOptions()` → synchronous `RequiresCapture`; no token → the hosted `RedirectPost` |
| `Capture` / `PartialCapture` | ✅ | `POST /api/payment/capture` (partial via `captureAmount`), then a REQUIRED `Status V2` follow-up for the CUMULATIVE captured total |
| `Void` | ✅ **routed** | a pre-retrieve routes: an **unpaid** order (`NEW`/`PENDING`) → `POST /api/orders/cancel-unpaid-order` (kills the cash reference); a **card hold** → `POST /api/payment/cancel` |
| `Refund` / `PartialRefund` | ✅ | `POST /Fawry/payments/refund`, keyed by the Fawry `referenceNumber` (resolved via retrieve); full + partial |
| `ThreeDSecure` | ✅ | real card 3DS folded into the hosted page / enrolled token charges (redirect-only) |
| `Webhooks` | ✅ | Notification V2 — **plain secret-suffixed SHA-256** `messageSignature` (a BODY field) |
| `SupportsReturnConfirmation` | ✅ | the browser return → read `merchantRefNumber` → **retrieve-confirm** via Status V2 (the redirect signature layout is unpublished) |
| `CreateIntent` | ❌ | no PaymentIntent / client-secret model |
| `ManageCustomers` / `OffSession` / `SetupIntent` | ❌ | profile-scoped saved cards only, CVV-required token charges, no MIT — not Stripe-vault-shaped |
| `NativeIdempotency` | ❌ | `merchantRefNum` is a unique-order NATURAL KEY (a duplicate ERRORS, not replay) — the package ledger is the guarantee |

Every ❌ fails loud: the disclaimed primitive throws `UnsupportedCapability`, and `ConfigValidator`
boot-rejects a flow that requires one (e.g. `payment_intent` / `save_card` wired to `fawry`).

> **Open Decision 2 (the auth-hold caveat).** Fawry's `orderStatus` enum has **no `AUTHORIZED`
> case**, so how the async channels report an *uncaptured* card hold is undocumented. The
> synchronous token-authorize path is correctness-independent (the driver KNOWS it sent
> `authCaptureModePayment: true` → `RequiresCapture`); if a sandbox test shows a hold is
> indistinguishable from a sale on the webhook, ship with `Authorize`/`Capture`/`Void` disclaimed
> (a one-line `supports()` flip). Verify in your sandbox before going live.

## 2. Configuration

```bash
php artisan payments:install --gateway=fawry          # writes the FAWRY_* env keys + setup notes
php artisan payments:install --gateway=fawry --stubs  # + publishes the opt-in return stub
```

```php
// config/payments.php — uncomment the shipped gateways.fawry block:
'fawry' => [
    'driver' => \Gulf\Payments\Gateways\Fawry\FawryGateway::class,
    'merchant_code' => env('FAWRY_MERCHANT_CODE'),
    'secure_key' => env('FAWRY_SECURE_KEY'),        // the merchant secure hash key — signs EVERYTHING
    // STAGING by default (money-safe): production requires the explicit prod host
    // (https://www.atfawry.com — confirm against your onboarding pack).
    'base_url' => env('FAWRY_BASE_URL', 'https://atfawry.fawrystaging.com'),
    'currencies' => ['EGP'],                        // Fawry is Egypt-domestic
    'timeout' => env('FAWRY_TIMEOUT', 30),
    'defaults' => [
        'payment_method' => 'PayAtFawry',           // PayAtFawry | CARD | MWALLET | VALU
        'customer_mobile' => env('FAWRY_DEFAULT_CUSTOMER_MOBILE'), // 01xxxxxxxxx — Fawry SMSes the reference
        'customer_email' => env('FAWRY_DEFAULT_CUSTOMER_EMAIL'),
        'customer_name' => 'Customer',
        'language' => 'en-gb',                      // en-gb | ar-eg
        'description' => 'Order payment',
        'payment_expiry_hours' => null,             // null => Fawry account default (reference TTL)
        'checkout_init_path' => '/fawrypay-api/api/payments/init', // hosted CARD page entry (verify in sandbox)
        'order_webhook_url' => null,                // null => url({webhooks.prefix}/fawry)
    ],
],
```

**THE SIGNATURE IS THE AUTH** — there is **no bearer token / auth header**. The two credentials
(from your Fawry onboarding pack) are `merchant_code` (the account id, sent in the clear in every
body; also spelled `merchantAccount` on the cancel-unpaid endpoint) and `secure_key` (the "merchant
secure hash key" — server-side only, **suffixed** into every request and webhook signature). An
empty `secure_key` fails every primitive and the webhook **closed**.

### Staging vs production (a money-safe default)

Fawry's production host is only cross-checked (the portal says "use the production endpoint"
without printing it), so the shipped default is the **staging** host and going live **requires** an
explicit `FAWRY_BASE_URL`:

| Environment | Host |
|---|---|
| Staging (default) | `https://atfawry.fawrystaging.com` |
| Production | `https://www.atfawry.com` (confirm against your onboarding pack — **Open Decision 4**) |

Staging credentials only work on the staging host. **EGP only** — `gateways.fawry.currencies` is
config DATA enforced as a fast-fail before any build.

## 3. Webhook + return registration

- **Notification V2** (server-to-server, AUTHORITATIVE) → register `POST {webhooks.prefix}/fawry`
  (e.g. `payments/webhook/fawry`) in the Fawry dashboard, or rely on the per-order
  `orderWebHookUrl` the driver sends. Verified with the **same `secure_key`** via plain SHA-256.
- **Browser return** (the hosted CARD page) → enable `config('payments.webhooks.return_url_enabled')`
  so `GET {prefix}/fawry/return` registers, and publish the opt-in stub (`--stubs`). The redirect's
  own `signature` layout is unpublished, so `parseReturn()` reads `merchantRefNumber` and
  **retrieve-confirms** via Status V2 — the return collapses onto the webhook's dedupe slot.

## 4. The PayAtFawry pending model (the headline)

A `PayAtFawry` (or `MWALLET`) checkout makes a server-to-server charge and returns **no redirect**.
The row sits at `processing` and the customer pays cash against the `referenceNumber`:

```php
$pending = Payments::flow('pay_link_fawry')->charge(Money::of('250.00', 'EGP'))->execute();

if ($pending->status() === PaymentStatus::Processing && $pending->redirectUrl() === null) {
    $ref    = $pending->result()->raw->get('referenceNumber');  // show THIS to the customer
    $expiry = $pending->result()->raw->get('paymentExpiry');    // ms epoch, when Fawry set one
}
```

**Why the multi-day `processing` dwell is safe:**

- `ExpireHeldPayments` never touches it — that sweep filters `Authorized`/`RequiresCapture` only.
- `ReconcilePendingPayments` **helps** it: `processing` is in the stuck-poll list, so the sweep
  polls `retrieve()` (Status V2) and applies Fawry's *own* authoritative status. While Fawry still
  says `NEW`/`PENDING` the mapper returns `Processing` → a same-state no-op → the row stays pending.
  The sweep only closes it when **Fawry** reports `EXPIRED` / `CANCELED` / `FAILED` — or repairs a
  missed `PAID`. **Schedule `ReconcilePendingPayments`** for this driver.

```
PAY-AT-FAWRY (cash) FLOW                                              row status
  createCheckoutSession() ─POST /payments/charge──▶ referenceNumber   created → processing
     … customer walks to an outlet, possibly DAYS later …             processing (jobs-safe)
     webhook PAID          ─advance()──▶                              succeeded
     webhook/reconcile EXPIRED ─▶                                     expired
     Payments::void()      ─cancel-unpaid-order──▶                    canceled
     Payments::refund()    ─POST /payments/refund──▶                  refunded / partially_refunded

CARD HOSTED FLOW
  createCheckoutSession('CARD') ─signed RedirectPost──▶ hosted page   created
     return / webhook PAID ─▶                                         succeeded

AUTHORIZE FLOW (card, token-first)
  authorize() token ─charge + authCaptureModePayment──▶              requires_capture (sync)
     Payments::capture($ref[, $amount]) ─CAPTURE + Status V2──▶      full → succeeded; partial → requires_capture
     Payments::void($ref)  ─payment/cancel──▶                        canceled
```

## 5. The reference model — single-axis `merchantRefNum`

Fawry's operation families key off **different** axes (Status V2 / capture / void-hold use *your*
`merchantRefNum`; refund / cancel-unpaid use the *Fawry* `referenceNumber`), but only one can be the
ledger key and only one round-trips through every channel:

- **`gatewayReference = merchantRefNum = $ctx->idempotencyKey`, end to end.** The charge echoes it,
  the Notification V2 carries it (signature-covered), the browser return carries it, and Status V2 —
  `retrieve()`, the reconcile sweep's only input — is keyed by it. The row is **never re-keyed**, so
  `alternateReferences = []` on every event and the shared ingress stays byte-identical.
- The Fawry `referenceNumber` rides in `raw` and is **resolved on demand** via `retrieve()` before
  the two Fawry-keyed endpoints (`refund()` and the unpaid-order `void()`). Zero migration.

## 6. The CARD page is a form-POST — `payments::post-redirect`

The `CARD` branch returns a signed field set the browser must **HTTP-POST** to
`{base}{checkout_init_path}`, not a GET URL:

```php
$pending = Payments::flow('pay_link_fawry')
    ->charge(Money::of('250.00', 'EGP'))->paymentMethod('CARD')->execute();
$action = $pending->action();

return $action?->type === \Gulf\Payments\Enums\ActionType::RedirectPost
    ? view('payments::post-redirect', ['action' => $action])   // Fawry CARD — auto-submitting form POST
    : redirect()->away($pending->redirectUrl());
```

`chargeItems` is JSON-encoded in `action->parameters` for the hidden-input form; the structured
payload (with `chargeItems` as an array) rides in `$pending->result()->raw` for a storefront that
must invoke Fawry's `fawrypay.js` plugin instead. The `checkout_init_path` default
(`/fawrypay-api/api/payments/init`) is cross-checked from FawryPay's SDK repos, not the official
portal — **Open Decision 1**: verify it in your sandbox (the driver-signed payload is identical
either way).

## 7. The signature (the make-or-break) — PLAIN SHA-256, **NOT HMAC**

Fawry concatenates bare field **values** in each endpoint's exact order (no separators, no labels)
and **suffixes** the `secure_key`, then `hash('sha256', …)` hex — it does **not** key an HMAC:

```
hash('sha256', implode('', $orderedValues) . $secure_key)     ← CORRECT
hash_hmac('sha256', $preimageSansSecret, $secure_key)         ← WRONG (a different digest, rejects everything)
```

### The Notification V2 verify (`messageSignature` — a BODY field)

```
fawryRefNumber . merchantRefNumber . paymentAmount(2dp) . orderAmount(2dp)
  . orderStatus . paymentMethod . paymentRefrenceNumber . secure_key
→ hash('sha256', …) → hash_equals(calc, messageSignature)
```

**The three traps** (each rejects every real webhook if wrong): (1) plain SHA, not HMAC; (2) both
amounts formatted `"10.00"` from the posted values *inside* the hash — a naive `(string)` cast of
the JSON number breaks it; (3) `paymentRefrenceNumber` is **empty** on the order-creation
notification — the segment is kept as `''` (never dropped-with-a-placeholder).

**Worked example (test-locked):** `fawryRefNumber 963455678`, `merchantRefNumber 9990d0642040`,
`paymentAmount 20 → "20.00"`, `orderAmount 20 → "20.00"`, `orderStatus PAID`, `paymentMethod
PayAtFawry`, `paymentRefrenceNumber ''`, `secure_key testsecret` → pre-image
`9634556789990d064204020.0020.00PAIDPayAtFawry` + `testsecret` →
`98fc7b38b7fea41bdea39da31020af8b85880f8645c7fd2702bfa2c47c8b9da4`. The `hash_hmac` twin
(`86ae34c1…`) is provably different — a negative test pins it.

### The per-endpoint request signatures (the signature is the auth)

| Endpoint | Field | Ordered segments (then `. secure_key`) |
|---|---|---|
| Charge (refno / wallet) | `signature` | `merchantCode, merchantRefNum, customerProfileId('' if none), paymentMethod, amount(2dp)` |
| Refund | `signature` | `merchantCode, referenceNumber(FAWRY), refundAmount(2dp), reason('' if none)` |
| Charge (card TOKEN) | `signature` | `merchantCode, merchantRefNum, customerProfileId(''), paymentMethod, amount(2dp), cardToken, cvv, returnUrl` |
| Hosted checkout | `signature` | `merchantCode, merchantRefNum, customerProfileId(''), returnUrl, [items SORTED by itemId: itemId, quantity, price(2dp)]…` |
| Capture | `requestSignature` | `merchantRefNum, captureAmount(2dp if partial, ELSE '' — kept empty), merchantCode` |
| Void card hold | `requestSignature` | `merchantRefNum, merchantCode` |
| Status V2 | `signature` | `merchantCode, merchantRefNumber` — NO amount (the shortest) |
| Cancel unpaid order | `signature` | `orderRefNo(FAWRY), merchantAccount(=merchantCode), lang` |

Signatures are computed **after** the Tier-3 `gatewayOptions` merge so the digest covers the final
sent body. `reason` on a refund is **inside the hash** — the driver sends and hashes the identical
string (`''` when null), never a default sentence that silently changes the digest.

## 8. Amounts, idempotency, zero-code

### Amounts — MAJOR-unit 2dp EGP strings

Outbound amounts are `toMajorUnits($money)` → `"250.00"` — never piaster integers, never floats.
The **same** 2dp string feeds the body AND the signature (one formatter, `FawrySignature::amount2dp`)
— killing the classic mismatch bug. `amount2dp(2000)` is `"2000.00"`, never `"20.00"` (it is a
decimal formatter, not a minor-unit converter).

### Idempotency — the package ledger ONLY

`merchant_reference ← $ctx->idempotencyKey`. Fawry rejects a reused `merchantRefNum` as a duplicate
(an error, not a replay), so the package's DB-unique `idempotency_key` remains the sole guarantee.
`capture` / `void` / `refund` carry no caller key (frozen signatures) and Fawry offers no derived
key surface — the ledger + Fawry's order-state preconditions (`9954`, already-voided, `9935`) are
the guarantee.

### The zero-code claim (Tier 1 / 2 / 3)

- **Tier 1 — synthesized**: `customerName` (← `customer.name` ?? default ?? `'Customer'`),
  `customerEmail`, `customerMobile`, `customerProfileId` (← `customer.reference` when numeric-safe),
  a single `chargeItems` line item, `description`, `language`, `returnUrl`, `orderWebHookUrl`,
  `paymentExpiry`.
- **Tier 2 — the one-time `fawry.defaults` block**: `payment_method`, `customer_mobile`,
  `customer_email`, `customer_name`, `language`, `description`, `payment_expiry_hours`,
  `checkout_init_path`, `order_webhook_url` — set once.
- **Tier 3 — per-charge `->withGatewayOptions([...])`**: `chargeItems`, `customer*`, `description`,
  `language`, `paymentExpiry`, `saveCardInfo`, `card_token`/`cvv` (the authorize input),
  `selectedShippingAddress` ARE overridable; `merchantCode`, `merchantRefNum`, `amount`,
  `currencyCode`, `returnUrl`, `orderWebHookUrl`, and every `signature`/`requestSignature` are
  **re-asserted after the merge** and never overridable.

Real itemized `chargeItems` and real customer data via Tier 3 are recommended for receipts, and
`customer_mobile` matters operationally — **Fawry SMSes the reference to the customer**.

## 9. The capture-cumulative / refund-increment asymmetry

- `capture()` returns the **CUMULATIVE** captured total (from the REQUIRED `Status V2` follow-up),
  because `PaymentTransitioner::applyLedger` **overlays** `amount_captured` (SETs, never
  accumulates). Full capture → `Succeeded`; a remainder → `RequiresCapture`. (Whether Fawry permits
  multiple partial captures on one hold is **Open Decision 8**; the single-capture case is solid
  regardless.)
- `refund()` returns the **INCREMENT** of that call — `PaymentManager::refund` accumulates itself
  and re-derives `Refunded` vs `PartiallyRefunded` from the ledger. A `$amount` of `null` uses the
  retrieve's `orderAmount`; a full-refund-after-a-partial may exceed the remainder and surface
  Fawry's `9935` (`refund_exceeds_paid`) — pass an explicit remainder amount in that edge.

A `REFUNDED` / `PARTIAL_REFUNDED` **webhook** is status-confirm only (`amountRefunded = null`) so a
per-event figure never regresses the cumulative on the 2nd+ partial (the Tap-F1 posture). A refund
issued from the Fawry **dashboard** flips status but cannot self-report its amount into the ledger;
the per-event figures stay observable in `raw`.

## 10. Error mapping (`FawryErrorMapper`) + the 200-body trap

Fawry reports failures BOTH as HTTP errors AND as `statusCode != 200` **inside a 200 body**, so
every primitive routes non-200 `statusCode` bodies through the mapper too:

| Fawry code | → Exception |
|---|---|
| `9901` invalid merchant code | `GatewayConfigurationException` |
| `9946` invalid signature | `GatewayConfigurationException` — pins the FIELD ORDER + the 2dp formatting traps (§7) |
| `9938` order not found | `GatewayConfigurationException` (bad reference) / `unconfirmable_return` on the return channel |
| `9935` refund exceeds paid | `PaymentDeclinedException` (`refund_exceeds_paid`) |
| `9954` order not yet paid | `PaymentDeclinedException` (`refund_precondition`) |
| card/auth decline (`failureErrorCode`) | `PaymentDeclinedException` with the native code preserved |
| transport / 5xx / 429 | `GatewayUnavailableException` (retryable, via `SendsHttpRequests`) |

## 11. Status mapping

| Fawry `orderStatus` | Webhook channel | Retrieve / reconcile channel |
|---|---|---|
| `NEW` / `PENDING` | **null** — 200-ignore | `Processing` (keeps the pending row alive) |
| `PAID` | `Succeeded` (+ `amountCaptured = orderAmount`) | `Succeeded` |
| `EXPIRED` | `Expired` | `Expired` |
| `CANCELED` | `Canceled` | `Canceled` |
| `FAILED` | `Failed` | `Failed` |
| `REFUNDED` | `Refunded` (`amountRefunded = null`) | `Refunded` (`amountRefunded = null`) |
| `PARTIAL_REFUNDED` | `PartiallyRefunded` (`amountRefunded = null`) | `PartiallyRefunded` |
| anything else | `UnmappedGatewayStatus` (loud — never guessed) | same |

Comparison is case-insensitive; `NEW`/`PENDING` is intercepted on the webhook path only (the
retrieve channel maps it to `Processing` so the reconcile cycle stays alive).

## 12. Testing

`FawrySignatureTest` locks the worked example, the hash_hmac negative assertion, the 2dp trap, the
empty-`paymentRefrenceNumber` segment, and each per-endpoint field order. `FawryWebhookParserTest`
proves the fail-closed-first verify, the NEW/PENDING 200-ignore, `PAID → amountCaptured =
orderAmount` (not paymentAmount), `REFUNDED/PARTIAL_REFUNDED → amountRefunded === null` + the
discriminator, the single-axis `alternateReferences === []`, and the cross-channel eventId collapse.
`FawryDriverFlowTest` drives the full lifecycle end to end through the real facade →
`WebhookController` plumbing (the pending PayAtFawry flow → PAID webhook → Succeeded, the CARD
`RedirectPost`, authorize→capture, the routed void's BOTH branches, the refund resolve+increment,
and the return collapse). `FawryDriverConformanceTest` runs the shared `DriverConformanceTest` kit.
All network-free (`Http::fake()`), no live Fawry.
