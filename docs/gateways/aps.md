# Amazon Payment Services (APS / ex-PayFort) — integration guide

APS is the package's **eighth** real gateway (v2.9.0) and its **first form-POST-redirect PSP**
(cards / mada / MEEZA / Apple Pay / KNET / NAPS / Benefit / STC Pay; Egypt / UAE / KSA / Jordan /
GCC). You integrate it with **config + facade calls only** — zero application code, the same
"any flow, any option" contract as every other driver.

Two things make APS unlike the seven prior gateways, and neither needs a core change:

1. **Initiation makes NO API call.** `createCheckoutSession()` / `authorize()` locally build a
   **signed hidden-field set** the customer's browser must **HTTP-POST** to APS's
   `…/FortAPI/paymentPage`. The next-action is a `RedirectAction{method:'POST', parameters, type:
   RedirectPost}` — render it with the shipped **`payments::post-redirect`** view.
   `$pending->redirectUrl()` alone is **NOT enough** (§6).
2. **The two-phrase signature.** ONE algorithm, TWO secrets: the **SHA REQUEST phrase** signs
   everything the driver SENDS; the **SHA RESPONSE phrase** verifies everything APS sends BACK.
   Crossing them is the classic APS bug (§7).

The frozen `GatewayDriver` contract, `RedirectAction`, `ActionType`, `NormalizedEvent`,
`PaymentStateMachine`, and the `WebhookController` ingress are all **byte-identical**; **zero new
Composer dependencies** (the driver rides `Concerns\SendsHttpRequests`, no SDK). A non-APS install
never loads a line of APS.

## 1. Capability table (the honest `supports()`)

| Capability | Value | What APS does |
|---|---|---|
| `HostedCheckout` | ✅ | the Redirection form-POST (`command: PURCHASE`) → a `RedirectPost` action |
| `Authorize` | ✅ | the same form-POST with `command: AUTHORIZATION` (a hold; 7-day capture window) |
| `Capture` / `PartialCapture` | ✅ | `command: CAPTURE` + amount ≤ authorized, then a REQUIRED `CHECK_STATUS` follow-up |
| `Void` | ✅ **full-only** | `command: VOID_AUTHORIZATION` — no amount param (pre-capture, 7-day window) |
| `Refund` / `PartialRefund` | ✅ | `command: REFUND` (full + partial) |
| `ThreeDSecure` | ✅ | real card 3DS folded into the APS page (redirect-only) |
| `Webhooks` | ✅ | the signed server notification — Response-phrase SHA over the posted fields |
| `SupportsReturnConfirmation` | ✅ | the signed Direct Transaction Feedback form-POST → the return stub → `parseReturn` |
| `CreateIntent` | ❌ | no PaymentIntent / client-secret model |
| `ManageCustomers` / `OffSession` / `SetupIntent` | ❌ | tokenization exists but is not Stripe-vault-shaped |
| `NativeIdempotency` | ❌ | `merchant_reference` uniqueness ERRORS a duplicate (not replay) — the package ledger is the guarantee |

Every ❌ fails loud: the disclaimed primitive throws `UnsupportedCapability`, and `ConfigValidator`
boot-rejects a flow that requires one (e.g. `payment_intent`/`save_card` wired to `aps`).

## 2. Configuration

```bash
php artisan payments:install --gateway=aps          # writes the APS_* env keys + setup notes
php artisan payments:install --gateway=aps --stubs  # + publishes the opt-in return stub
```

```php
// config/payments.php — uncomment the shipped gateways.aps block:
'aps' => [
    'driver' => \Gulf\Payments\Gateways\Aps\ApsGateway::class,
    'access_code' => env('APS_ACCESS_CODE'),                 // a body field (never a header)
    'merchant_identifier' => env('APS_MERCHANT_IDENTIFIER'),
    'sha_request_phrase' => env('APS_SHA_REQUEST_PHRASE'),   // signs OUTBOUND
    'sha_response_phrase' => env('APS_SHA_RESPONSE_PHRASE'), // verifies INBOUND
    'sha_type' => env('APS_SHA_TYPE', 'sha256'),             // sha256 | sha512 — MUST match Security Settings
    'test_mode' => env('APS_TEST_MODE', true),               // sb… vs prod host pair
    'checkout_base_url' => null,                             // optional override; else derived from test_mode
    'api_base_url' => null,                                  // optional override; else derived from test_mode
    'language' => 'en',                                      // en | ar — part of the signed set
    'currencies' => ['AED', 'SAR', 'EGP', 'USD'],           // allow-list — config DATA, not code
    'timeout' => env('APS_TIMEOUT', 30),
    'defaults' => [
        'customer_email' => env('APS_DEFAULT_CUSTOMER_EMAIL'), // REQUIRED fallback (APS requires customer_email)
        'order_description' => 'Order payment',
        'return_url' => null,     // null => webhook-only; else your POST-capable return endpoint (the stub)
        'payment_option' => null, // e.g. 'MADA' to lock the scheme; null lets APS offer all
    ],
],
```

Credentials live in the APS dashboard under **Merchant Management → Security Settings**. There is
**NO auth header** — APS authenticates per-message: the `access_code` + `merchant_identifier` ride
in every body and the `signature` proves possession of the phrase.

### The two hosts (a safe default, unlike PayTabs' region hosts)

Test-vs-live is the **host pair**, derived from `test_mode` (plus your test-account credentials):

| Surface | Sandbox | Production |
|---|---|---|
| Checkout page (the form-POST target) | `sbcheckout.payfort.com/FortAPI/paymentPage` | `checkout.payfort.com/FortAPI/paymentPage` |
| API (maintenance + CHECK_STATUS) | `sbpaymentservices.payfort.com/FortAPI/paymentApi` | `paymentservices.payfort.com/FortAPI/paymentApi` |

`sha_type` must match the dashboard **Security Settings** selection — a mismatch rejects every
message. This is **plain SHA, not HMAC**; an unknown `sha_type` fails loud at config resolve time.

### Sandbox / test cards

Visa `4005550000000001`, 3DS Visa `4557012345678902`, declined `4916783391760242`, mada
`5297410000000002` (+ KNET / NAPS / Benefit / STC sets). The whole package test suite is
`Http::fake()`-driven — there is no live APS anywhere.

## 3. Webhook + return registration (the dashboard Feedback URLs)

Configure both under the dashboard's **Technical Settings**:

- **Notification** (server-to-server) → `POST {webhooks.prefix}/aps` (e.g. `payments/webhook/aps`).
- **Direct Transaction Feedback** (browser) → your **return stub** URL (POST). Enable
  `config('payments.webhooks.return_url_enabled')` so the package's `GET {prefix}/aps/return`
  registers, and publish the opt-in stub (`--stubs`) — APS form-POSTs the feedback and the stub
  302-forwards every field verbatim to that GET route.

Both channels are verified with the **SHA RESPONSE phrase** and collapse onto ONE dedupe slot.

## 4. Supported flows + the lifecycle

Both flows light up **config-only**:

```php
'flows' => [
    'pay_link_aps' => ['gateway' => 'aps', 'strategy' => 'hosted_checkout', 'params' => ['mode' => 'payment']],
    'pay_auth_aps' => ['gateway' => 'aps', 'strategy' => 'authorize_capture', 'params' => ['capture' => 'manual']],
],
```

```
HOSTED CHECKOUT (command=PURCHASE)
  createCheckoutSession() ─(local build)──▶ RedirectPost action   row = Created (key: merchant_reference)
     return / notification (status 14) ──▶                        row = Succeeded (re-keyed → fort_id)
     Payments::refund() ─REFUND──▶                                row = Refunded / PartiallyRefunded

AUTHORIZE / CAPTURE (command=AUTHORIZATION)
  authorize() ─(local build)──▶ RedirectPost action              row = Created
     return / notification (status 02) ──▶                        row = RequiresCapture (re-keyed → fort_id)
     Payments::capture($ref[, $amount]) ─CAPTURE + CHECK_STATUS──▶ cumulative == authorized → Succeeded; else RequiresCapture
     Payments::void($ref) ─VOID_AUTHORIZATION──▶                  row = Canceled  (full-only)
```

### ⚠ Capture = a JSON `CAPTURE` + a REQUIRED `CHECK_STATUS` follow-up

APS's `CAPTURE` response alone cannot say whether the hold is now fully or partially captured, and
`PaymentTransitioner::applyLedger` **OVERLAYS** `amount_captured` (SETs, never accumulates). So
`capture()` does a **required** `CHECK_STATUS` follow-up and returns the **CUMULATIVE** captured
total. Contrast `refund()`, which returns the **INCREMENT** of that call (`PaymentManager::refund`
accumulates). Do not confuse the two.

## 5. The reference model — `fort_id` canonical, `merchant_reference` the creation key

Initiation makes no API call, so no `fort_id` exists yet — the only creation-time handle is our own
`merchant_reference` (= the ledger idempotency key). Every confirmation carries **both**: the parser
emits `gatewayReference = fort_id` and `alternateReferences = [merchant_reference]`, so the FIRST
confirmation matches the `merchant_reference`-keyed row and the ingress **re-keys** it to `fort_id`
(the shipped Paymob order-id → txn-id mechanism). Every later event's primary lookup hits `fort_id`
directly. `capture` / `void` / `refund` key by `fort_id`; `retrieve` sniffs which axis it was handed
(`ctype_digit` → `fort_id`, else `merchant_reference`).

## 6. The form-POST redirect (the crux) — `payments::post-redirect`

APS initiation returns a signed field set, **not a GET URL**. Render the shipped view:

```php
$pending = Payments::flow('pay_link_aps')->charge(Money::of('200.00', 'SAR'))->for($order)->execute();
$action  = $pending->action();

return $action?->type === \Gulf\Payments\Enums\ActionType::RedirectPost
    ? view('payments::post-redirect', ['action' => $action])   // APS — auto-submitting form POST
    : redirect()->away($pending->redirectUrl());                // every GET-redirect gateway
```

**LOUD:** `redirectUrl()` alone is INSUFFICIENT for APS — it returns the `…/paymentPage` URL, and a
bare GET there renders an APS error, not a payment page. For an SPA, return
`{redirect_url: $action->url, redirect_method: $action->method, redirect_params: $action->parameters}`
and POST it client-side.

## 7. The two-phrase signature (the make-or-break)

ONE algorithm — sort params ascending by name → join `name=value` with **no separator** → **wrap
the phrase at BOTH ends** → plain `hash(sha_type, …)` hex (NOT HMAC) — over all **non-empty** params
minus `signature`. TWO secrets route it:

| Direction | Messages | Phrase |
|---|---|---|
| OUTBOUND | the redirect field set + every maintenance body | **SHA REQUEST phrase** |
| INBOUND | the browser return + the server notification | **SHA RESPONSE phrase** |

The driver never expresses a cross-phrase call (the phrase is baked into the method name). A crossed
**config** surfaces as APS message code **008** ("Signature mismatch"), which `ApsErrorMapper` maps
to a `GatewayConfigurationException` naming the request-vs-response pairing. Both inbound channels
**fail closed** on an empty Response phrase (`missing_webhook_secret`) before touching the body.

The worked example (locked in the test suite): fields
`access_code=SILgpo7pWbmzuURp2qri, amount=1000, command=PURCHASE, currency=USD,
customer_email=test@gmail.com, language=en, merchant_identifier=MxvOupuG, merchant_reference=Test010`
with Request phrase `PASS` → `hash('sha256', 'PASS' . <sorted k=v> . 'PASS')` =
`94c38afc7bdae0114fc8c740edf12416f22998241ce4b4ea70d5521233a2c882`.

Pinned quirks: the digest is emitted lowercase and compared case-insensitively; the empty-filter is
**strict null/`''`** (the string `'0'` is KEPT); non-scalar values never enter the pre-image; the
signature is computed **LAST** over the final field set.

## 8. Amounts + idempotency + zero-code

### Amounts — MINOR-UNIT integers (the OPPOSITE of Tap/PayTabs)

Outbound amounts are `(string) toMinorUnits($money)` — USD 10.00 → `"1000"`, SAR 25.00 → `"2500"`,
KWD 1.500 → `"1500"` (3-decimal), JPY 500 → `"500"`. Because the amount is an integer string, there
is no per-currency decimal-formatting hazard inside the signature.

### Currency allow-list (a config axis)

`gateways.aps.currencies` (default `AED/SAR/EGP/USD`) is enforced as a fast-fail
`GatewayConfigurationException` before any build — it must match your APS account's enabled set
(mada↔SAR etc. are acquirer-enforced and belong in config, never in driver logic).

### Idempotency — the package ledger ONLY

`merchant_reference ← $ctx->idempotencyKey` (a 36-char UUIDv7 — fits APS's ≤40, charset
`[A-Za-z0-9_.-]`). A caller-supplied key violating the constraint is a config error naming it
(**never truncated**). APS rejects a reused `merchant_reference` as a duplicate (an error, not a
replay), so the package's DB-unique `idempotency_key` remains the sole guarantee.

### The zero-code claim (Tier 1 / 2 / 3)

- **Tier 1 — synthesized**: `command` / `access_code` / `merchant_identifier` / `merchant_reference`
  / `amount` / `currency` / `language` / `customer_email` / `return_url`.
- **Tier 2 — the one-time `aps.defaults` block**: `customer_email`, `order_description`,
  `return_url`, `payment_option` — set once.
- **Tier 3 — per-charge `->withGatewayOptions([...])`**: `order_description`, `customer_name`,
  `phone_number`, `customer_ip`, `payment_option`, `eci`, `token_name`, `merchant_extra…` ARE
  overridable; `command`, `access_code`, `merchant_identifier`, `merchant_reference`, `amount`,
  `currency`, `return_url`, `signature` are **re-asserted after the merge** and never overridable.

"Zero-code" = zero per-charge gateway code + one Tier-2 email default + the one-line
`payments::post-redirect` render at the browser touchpoint.

## 9. Error mapping (`ApsErrorMapper`) + the 200-body reality

APS signals MOST maintenance failures **inside an HTTP 200** with a failure `response_code`, so each
op declares its single success 2-digit status and routes any other body to the mapper. Needles key
off the **structured** 5-digit `response_code` (status(2) + message(3)), never human strings:

| Input | → Exception |
|---|---|
| message code `008` (signature mismatch) | `GatewayConfigurationException` — the crossed-phrase diagnosis |
| message code `001` (missing parameter) | `GatewayConfigurationException` |
| status `05` / `09` / `07` / `03`,`15` (odd = failure) | `PaymentDeclinedException` (`capture_unavailable` / `void_unavailable` / `refund_exceeds_remaining`\|`refund_unavailable` / `declined`) |
| access / merchant credential rejection | `GatewayConfigurationException` (pins the credential + host pairing) |
| transport / 5xx / 429 | `GatewayUnavailableException` (retryable, via `SendsHttpRequests`) |

## 10. Status mapping

The 2-digit status (the first two chars of the 5-digit `response_code`, falling back to `status` —
**response_code prefix wins** on disagreement):

| 2-digit | PaymentStatus | Note |
|---|---|---|
| `14` | Succeeded | purchase success |
| `04` | Succeeded | capture success — but the FEEDBACK channel 200-ignores it (below) |
| `02` | RequiresCapture | authorization held |
| `20` | Processing | on hold / review |
| `06` | Refunded | refund success (parser sets `amountRefunded = null`) |
| `08` | Canceled | void success |
| `03`/`05`/`07`/`09`/`15` | Failed | the odd = failure APS pairs |
| anything else (incl. `12`) | `UnmappedGatewayStatus` (loud) | never guessed |

On the feedback channel the parser **200-ignores** a `04` capture confirmation (a capture feedback
carries this-capture's amount, not the cumulative — mapping it to Succeeded would prematurely close a
partially-captured hold); the synchronous `capture()` / `CHECK_STATUS` path owns capture truth. A
`06` refund is **status-confirm only** (`amountRefunded = null`) so a per-refund figure never regresses
the cumulative on the 2nd+ partial.

## 11. Testing

`ApsSignatureTest` locks the worked example and every quirk (both phrases, the crossed-phrase
misuse, the hex-case, the strict empty-filter). `ApsWebhookParserTest` proves the fail-closed verify,
the content-sniff (JSON and form-urlencoded verify identically), the 04-ignore, the 06-null-amount +
per-refund discriminator, the `[merchant_reference]` alternate, and the cross-channel eventId
collapse. `ApsDriverFlowTest` drives the full lifecycle end to end through the real facade →
WebhookController plumbing (the NO-HTTP form-POST initiation, the merchant_reference → fort_id re-key,
cumulative captures, increment refunds, the collapse, and the pre-build fast-fails).
`ApsDriverConformanceTest` runs the shared `DriverConformanceTest` kit. All network-free.
