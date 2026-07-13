# PayPal (global — Orders v2 hosted approve-redirect)

PayPal is the package's **tenth and final** shipped gateway (v2.11.0) — the first truly
**global** driver, and the first whose webhook verification is **asymmetric** (RSA/certificate,
not HMAC) and whose credential is a **short-lived OAuth Bearer token** (not a static key). It is a
hosted-approval-redirect PSP on **Orders v2**: create an order → redirect to the `approve` link →
the buyer approves → the **merchant** captures (or authorizes) server-side.

Like every regional driver it is **additive and zero-new-dependency** — the OAuth mint, the
business calls, and the RSA webhook verify ride the shared HTTP seam + `ext-openssl` (guaranteed
by the Laravel host) + core `crc32()`; there is **no PayPal SDK**. The frozen `GatewayDriver`
contract, `RedirectAction`, `ActionType`, `NormalizedEvent`, `PaymentStateMachine`,
`PaymentTransitioner`, and the `WebhookController` ingress are all **byte-identical**. A non-PayPal
install never loads a line of PayPal.

```bash
php artisan payments:install --gateway=paypal   # writes the PAYPAL_* env keys + setup notes
```

```php
// config/payments.php — uncomment the shipped gateways.paypal block, then:
'flows' => [
    'pay_link_paypal' => ['gateway' => 'paypal', 'strategy' => 'hosted_checkout', 'params' => ['mode' => 'payment']],
    'pay_auth_paypal' => ['gateway' => 'paypal', 'strategy' => 'authorize_capture', 'params' => ['capture' => 'manual']],
],
```

```php
$pending = Payments::flow('pay_link_paypal')->charge(Money::of('100.00', 'USD'))->returnUrl($url)->execute();

// Redirect the buyer to the PayPal approval page:
return redirect()->away($pending->redirectUrl());   // the `approve` HATEOAS link
```

After approval, an **approved PayPal order is never captured by PayPal on its own** — the package
reacts to the order-approved confirmation and captures (or authorizes, per the order intent) from
a **queued reactor**, so a **queue worker is required**.

---

## Three tightenings vs. the pre-ship blueprint

The original design doc marked a few things optimistically; the ratified design tightened them:

1. **`CreateIntent` is DISCLAIMED ❌** (was ✅). PayPal has no `client_secret`/PaymentIntent
   inline-confirm, and the Orders-create call the blueprint mapped `CreateIntent` onto is
   byte-identical to `createCheckoutSession` — a duplicate primitive, not a distinct one.
   `supports(CreateIntent) === false`; `createIntent()` throws `UnsupportedCapability`;
   ConfigValidator boot-rejects a `pay_now`/`payment_intent` flow wired to paypal.
2. **The asymmetric verify seam was under-weighted.** Both verify paths can leave the process (the
   postback always; the cert fetch on a cold cache). Resolved: offline self-verify is PRIMARY with
   the postback as an automatic FALLBACK, sanctioned at the pre-transaction ingress seam by the
   shipped Tamara outbound-read precedent.
3. **`NativeEventDedup` is DISCLAIMED ❌** (was ✅). The browser return carries only the ORDER id
   (constant across every transition), so using it as an eventId would collapse distinct
   transitions into one slot. Both channels synthesize the fixed-sentinel eventId off the SAME
   retrieved order; the native `WH-…` id rides in `raw` (observability only).

---

## `supports(Capability)` — the honest table

| `Capability` | PayPal | Primitive / why |
|---|---|---|
| `HostedCheckout` | ✅ | `createCheckoutSession()` → `POST /v2/checkout/orders` `intent: CAPTURE` → the `approve` link → `RedirectAction(url, 'GET', Redirect)`. |
| `Authorize` | ✅ | `authorize()` → the same create with `intent: AUTHORIZE`; the 29-day hold is created post-approval by the reactor. |
| `Capture` / `PartialCapture` | ✅ | `capture(orderRef, ?amount)` — intent-branched: CAPTURE-intent → `…/orders/{id}/capture` (FULL only); AUTHORIZE-intent → `…/payments/authorizations/{auth}/capture` (partial native on this path). A REQUIRED follow-up order-GET returns the CUMULATIVE captured total. |
| `Void` | ✅ | `void(orderRef)` → `…/payments/authorizations/{auth}/void`; uncaptured holds only. A CAPTURE-intent order (nothing held) → a distinct non-retryable decline (reverse a captured payment via `refund()`). |
| `Refund` / `PartialRefund` | ✅ | `refund(orderRef, ?amount, ?reason)` → `…/payments/captures/{cap}/refund`; empty body = full, `amount` = partial. Returns the INCREMENT. |
| `ThreeDSecure` | ✅ | SCA/3DS is folded into PayPal's own hosted approval — redirect-only, no client-confirm primitive. |
| `NativeIdempotency` | ✅ | the **`PayPal-Request-Id`** HTTP header (stored 6h → 72h; a replay returns 200 vs 201). |
| `Webhooks` | ✅ | the asymmetric verify — offline CRC32 + `SHA256withRSA` primary, `verify-webhook-signature` fallback. |
| `SupportsReturnConfirmation` (side-interface) | ✅ | `?token={order id}` → mandatory server-side `GET /v2/checkout/orders/{token}` (the return is UNSIGNED — the retrieve IS the integrity check). `PayerID` is never trusted. |
| `SupportsOrderAuthorization` (side-interface) | ✅ | `authorizeOrder(orderId)` = the intent-branched post-approval merchant step — a PURE outbound command, **no ledger write** (the interface contract). |
| **`CreateIntent`** | ❌ | no `client_secret`/inline-confirm; Orders-create ≡ `createCheckoutSession`. |
| **`OffSession`** | ❌ | PayPal Vault (`vault_id`) is a separate surface, deferred. |
| `ManageCustomers` / `SetupIntent` / **`NativeEventDedup`** | ❌ | no Stripe-vault customer CRUD; the return has no event id → both channels synthesize the dedupe key. |

Every ❌ fails loud (`UnsupportedCapability`), and ConfigValidator boot-rejects a flow requiring a
disclaimed capability.

---

## Auth — the OAuth token provider (the package's FIRST Bearer credential)

PayPal authenticates with an OAuth2 `client_credentials` pair (**Client ID + Secret**) exchanged
for a short-lived **Bearer access token** — the id/secret NEVER travel on a business call.
`PayPalTokenProvider` mirrors `PaymobAuthTokenProvider`: an app-cache-stored token under a
credential-and-host-scoped key, a **dynamic TTL** = `max(60, expires_in − 300)` (PayPal reports
`expires_in`, so the margin is exact), and `forget()` eviction. Every business call — and the
webhook-verify fallback — rides `PayPalGateway::sendAuthed()`, which attaches the Bearer and
**retries ONCE on a 401** with a force-refreshed token; a second 401 is a credential config error.

**Environment IS the host** (no `test_mode` flag): sandbox `api-m.sandbox.paypal.com` (the
money-safe DEFAULT) vs production `api-m.paypal.com` — going live requires an explicit
`PAYPAL_BASE_URL` with LIVE-app credentials.

---

## The asymmetric webhook verify (`PayPalWebhookVerifier`)

PayPal has **no shared secret** — a driver that reaches for `hash_hmac` never validates a single
real PayPal webhook. Two documented paths, ordered:

- **PRIMARY — offline self-verify**: CRC32 of the raw body → the message
  `transmissionId|transmissionTime|webhookId|crc32` → `openssl_verify` of the base64
  `PAYPAL-TRANSMISSION-SIG` with `SHA256withRSA` against the cert fetched from `PAYPAL-CERT-URL`.
  The cert URL is **host-pinned before any fetch** (https + an exact `*.paypal.com` suffix match —
  the SSRF gate) and **cached per-URL** (24h; PayPal versions each cert under its own URL, so
  rotation is safe by construction). Once the cert cache warms, the hot path is LOCAL.
- **FALLBACK — the authenticated postback**: `POST /v1/notifications/verify-webhook-signature`
  (Bearer via the token provider) → `verification_status === 'SUCCESS'`. Triggered ONLY when the
  offline path cannot produce a confident verdict; PayPal itself adjudicates, so a fallback can
  only correctly ACCEPT a genuine webhook the local recipe wrongly rejected — a forged delivery
  fails BOTH paths. Every fallback logs a warning (a persistent stream = a recipe bug or attack).

The verify **fails CLOSED**: an empty `webhook_id` (the anti-replay anchor of both paths), a
header-less delivery, or a `verification_status` other than `SUCCESS` → `WebhookSignatureException`
→ ingress `400`. A transport/5xx of the cert fetch or postback → `GatewayUnavailableException` →
ingress `500` → PayPal redelivers (never fail-open). Zero new Composer dependencies (`ext-openssl`
+ core `crc32()`).

The verify runs **PRE-transaction** — `WebhookController` calls `parseWebhook()` before the ingest
`DB::transaction` opens — so the cert fetch, the fallback call, and the §4.2 truth-GET hold no lock
and no dedupe slot (exactly the shipped Tamara outbound-read placement).

---

## The reference model — single-axis order id

`gatewayReference` is the **order id** end to end: the create call returns it, it is the `token` on
the browser return, and every webhook resolves to it. `capture()`/`void()`/`refund()` take the
order id and resolve the nested authorization/capture id from a `GET /v2/checkout/orders/{id}` at
call time (PayPal maintains the up-pointers in
`purchase_units[].payments.captures[]/authorizations[]`). `alternateReferences` is **always `[]`**
→ the ingress alternate-reference loop stays dormant and the shared ingress is byte-identical. The
capture/refund ids ride in `raw`, never the ledger key.

**`parseWebhook`** is verify → resolve order id → truth-GET → normalize: the truth object is always
the ORDER (`status`, `intent`, nested captures/authorizations/refunds), and one normalize owner
(`PayPalWebhookParser::fromOrder`) serves the webhook channel, the return channel, and the
`retrieve()` projection — so the cross-channel dedupe collapse holds by construction. Event-id
resolution: `CHECKOUT.ORDER.*` → `resource.id`; `PAYMENT.CAPTURE.*`/`PAYMENT.AUTHORIZATION.*` →
`resource.supplementary_data.related_ids.order_id` (fallback: the `links[rel=up]` chain); anything
else → `null` (200-ignore).

---

## The approve → capture seam — the SHIPPED reactor, reused

After the buyer approves, PayPal moves NO money until the merchant calls capture/authorize. PayPal
implements the shipped `SupportsOrderAuthorization` side-interface, so the generic reactor
`Listeners\AuthorizeApprovedOrder` (built for reuse in v2.5.0 for Tamara) drives it unchanged:

```
order_approved → fromOrder → Processing
  → afterCommit → PaymentProcessing → AuthorizeApprovedOrder (queued)
    → authorizeOrder(orderId): GET order → branch on ITS OWN intent
      → CAPTURE → POST /orders/{id}/capture     [PURE outbound; NO ledger write]
      → AUTHORIZE → POST /orders/{id}/authorize
PAYMENT.CAPTURE.COMPLETED (or reconcile) → Succeeded   (the webhook is the SOLE ledger applier)
```

`authorizeOrder()` is a **pure outbound command — it writes nothing to the local ledger**; the
later webhook (or a reconcile `retrieve()`) is the sole applier, so `PaymentCaptured` /
`PaymentAuthorized` fires exactly once. It attaches a DERIVED `PayPal-Request-Id` so repeated
reactor invocations collapse inside PayPal's native idempotency window, and it is idempotent-
tolerant: an `ORDER_ALREADY_CAPTURED` / `ORDER_NOT_APPROVED` / already-authorized 4xx → a
non-retryable `PaymentDeclinedException` the reactor catches benignly; a transport/5xx → a
retryable `GatewayUnavailableException` the queue retries. `auto_authorise` defaults **TRUE** (a
default-false would wedge every zero-code hosted payment at APPROVED).

**The one shared-code change** the whole build required is the pre-pinned, one-time listener-
registration move: `Event::listen(PaymentProcessing → AuthorizeApprovedOrder)` moved from
`TamaraServiceProvider::boot()` into `PaymentsServiceProvider::boot()` (mandated verbatim by the
ratified Tamara design for the SECOND `SupportsOrderAuthorization` adopter). It is behaviorally
inert for every gateway without `auto_authorise` (a dispatch-time config read that returns false —
zero container resolution, zero queue pushes). ONE `Event::listen`, ever.

---

## Money — major-unit decimal strings, and the HUF/TWD trap

The PayPal amount object is `{"currency_code":"USD","value":"100.00"}` — a decimal STRING at the
currency's precision (`"500"` for zero-decimal JPY), never a float, never minor ints. brick's
ISO-4217 exponents cover almost everything, BUT PayPal treats **HUF and TWD as zero-decimal while
ISO-4217 says 2dp** — so they are **excluded from the default currency allow-list**
(`['USD','EUR','GBP','CAD','AUD','JPY']`, config DATA, fast-failed before any HTTP). If you enable
one, the driver requires a whole-unit amount and **fails LOUD** on sub-unit precision — the package
never silently rounds a customer's money.

## Capture-cumulative vs refund-increment asymmetry

`capture()` returns the **CUMULATIVE** captured total (from the REQUIRED follow-up GET) because
`PaymentTransitioner::applyLedger` OVERLAYS `amountCaptured` (SETs, never accumulates). `refund()`
returns the **INCREMENT** of THIS call because `PaymentManager::refund` accumulates and re-derives
Refunded-vs-PartiallyRefunded from the ledger. On the webhook channel, `amountRefunded` is the
cumulative refunded total **when the order GET exposes `refunds[]`**, else **`null`**
(status-confirm only — the Tap-F1 overlay-safe posture; never a per-refund figure).

## Setup checklist

1. Set `PAYPAL_CLIENT_ID` + `PAYPAL_CLIENT_SECRET` (Developer Dashboard → your app → API
   credentials; sandbox and live are distinct apps).
2. **Create the webhook subscription** and copy its **Webhook ID** into `PAYPAL_WEBHOOK_ID` — the
   anti-replay anchor of both verify paths; ingress fails CLOSED without it. Subscribe
   `CHECKOUT.ORDER.APPROVED`, `CHECKOUT.ORDER.COMPLETED`, `PAYMENT.CAPTURE.*`,
   `PAYMENT.AUTHORIZATION.*`.
3. Run a **queue worker** (`php artisan queue:work`) and schedule `ReconcilePendingPayments`
   (≤ every 10 minutes) — the approve→capture reactor is queued, and a CREATED order lives only
   ~3h before approval expires.
4. For the browser return: enable `payments.webhooks.return_url_enabled` and publish the opt-in
   return stub (`payments:install --gateway=paypal --stubs`).
5. Set `PAYPAL_BASE_URL=https://api-m.paypal.com` (with live credentials) to go live.

The full end-to-end proof is `tests/Feature/PayPalDriverFlowTest.php`; the conformance run is
`tests/Feature/Conformance/PayPalDriverConformanceTest.php`.
