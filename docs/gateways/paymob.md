# Paymob (Egypt / MENA) — integration guide

Paymob is `gulf/payments`' **second real gateway** (v2.2.0) — the proof the
config-driven, gateway-agnostic architecture generalizes beyond Stripe. It is a
**smallest-viable-first driver**: a solid hosted-checkout + refund/void/capture +
return-ingress driver built against Paymob's **Unified Intention API v1**, not the
legacy 3-step Accept API. It is additive and **zero-new-dependency** — it rides the
shared `Concerns\SendsHttpRequests` HTTP seam, so nothing is dragged into `vendor/`
and the Stripe path stays byte-identical.

Everything Paymob does **not** do is disclaimed **loudly** (`supports()` honesty + a
boot-time `ConfigValidator` failure), never silently on a customer charge.

---

## 1. Capability table (the honest `supports()`)

| Capability | Paymob | Notes |
| --- | --- | --- |
| `HostedCheckout` | ✅ | The whole initiation story: `createCheckoutSession` → `POST /v1/intention/` → a self-built Unified Checkout redirect. |
| `Capture` / `PartialCapture` | ✅ / ✅ | `POST /api/acceptance/capture` by transaction id; only meaningful against an Auth/Cap (`is_auth`) transaction. |
| `Void` | ✅ | `POST /api/acceptance/void_refund/void`; same-day / pre-settlement (a Paymob business rule surfaced by the error mapper). |
| `Refund` / `PartialRefund` | ✅ / ✅ | `POST /api/acceptance/void_refund/refund`; full + partial + multiple sequential partials. |
| `ThreeDSecure` | ✅ | Folded into the hosted page (3DS / OTP / wallet approval all happen there). The action is always a `Redirect`, never a client-confirm. |
| `Webhooks` | ✅ | The Transaction Processed callback is the **authoritative** channel, plus the browser-return ingress. |
| `CreateIntent` | ❌ | Paymob's "intention" is not a client-confirm intent (the `client_secret` only builds the hosted URL). Mapping it to the redirect would be a second name for the same primitive. |
| `Authorize` | ❌ | Auth/Cap mode is a **dashboard-configured Integration-ID property**, not an API flag. The auth entry path that DOES exist is documented below (a card Integration ID configured as Auth/Cap lands `RequiresCapture`, then `capture()`/`void()` are reachable). |
| `OffSession` / `SetupIntent` / `ManageCustomers` | ❌ | Saved-card / card-token flows use a separate Card-Token HMAC scheme — deferred wholesale. |
| `RefundManagement` / `CancelRefund` | ❌ | The frozen `refund()` primitive is the surface (RefundManager degrades to it); a Paymob refund has no cancel API. |
| `NativeIdempotency` / `NativeEventDedup` | ❌ | No idempotency-key mechanism exists; dedupe rides `special_reference` (create) + the synthesized `EventDedup` key (callbacks). |
| Connect / `DirectCharge` / `DestinationCharge` / `Transfers` / `Payouts` | ❌ | No Connect analogue in scope. |

A flow whose `requiredCapabilities()` include a disclaimed capability (e.g.
`pay_now`/`payment_intent` → `CreateIntent`, `book_pay_later`/`authorize_capture` →
`Authorize`) **fails at `ConfigValidator` boot**, not on the first charge.

---

## 2. Configuration

The installer writes the env keys and prints the setup notes:

```bash
php artisan payments:install --gateway=paymob
```

Then **uncomment** the shipped `gateways.paymob` block in `config/payments.php` and
fill your `.env`:

```php
'paymob' => [
    'driver' => \Gulf\Payments\Gateways\Paymob\PaymobGateway::class,
    'secret_key' => env('PAYMOB_SECRET_KEY'),   // sk_test_/sk_live_ — intention + refund/void/capture
    'public_key' => env('PAYMOB_PUBLIC_KEY'),   // pk_ — checkout URL only
    'api_key' => env('PAYMOB_API_KEY'),         // LEGACY — retrieve()/reconcile only; optional
    'hmac_secret' => env('PAYMOB_HMAC_SECRET'), // Dashboard → Developers → Webhooks
    'base_url' => env('PAYMOB_BASE_URL', 'https://accept.paymob.com'),
    'integration_ids' => [
        'card' => env('PAYMOB_INTEGRATION_CARD'),     // int; the default payment_methods entry
        'wallet' => env('PAYMOB_INTEGRATION_WALLET'), // optional; appended when set
    ],
    'timeout' => env('PAYMOB_TIMEOUT', 30),
],
```

| Credential | Format | Used for |
| --- | --- | --- |
| `PAYMOB_SECRET_KEY` | `sk_test_` / `sk_live_` | The workhorse — intention + refund/void/capture (`Authorization: Token {secret}`). |
| `PAYMOB_PUBLIC_KEY` | `pk_` | ONLY interpolated into the Unified Checkout redirect URL. |
| `PAYMOB_API_KEY` | legacy | ONLY mints the short-lived Bearer auth-token that powers `retrieve()` / reconcile. **Optional** — omit it and the rest of the driver still works (a clear config error is thrown only if reconcile actually runs). |
| `PAYMOB_HMAC_SECRET` | dashboard secret | Local HMAC-SHA512 recompute of callbacks. Never transmitted. Without it callbacks are **unverifiable** (`payments:doctor` warns). |
| `PAYMOB_INTEGRATION_CARD` / `_WALLET` | numeric | The Integration IDs seeded into the intention's `payment_methods`. |

**Region IS the base URL** (each region is a wholly separate merchant account).
Test vs live is the **keys**, not the URL — there is deliberately no `test_mode` flag.

| Region | `PAYMOB_BASE_URL` |
| --- | --- |
| Egypt (default) | `https://accept.paymob.com` |
| Saudi Arabia | `https://ksa.paymob.com` |
| UAE | `https://uae.paymob.com` |
| Oman | `https://oman.paymob.com` |

---

## 3. Dashboard callback / redirection setup

Paymob delivers two callbacks (`Dashboard → Developers → Webhooks` and per-Integration-ID):

- **Transaction Processed callback** (POST, JSON, HMAC-signed) — **authoritative**.
  Point it at `POST {prefix}/paymob`, e.g. `POST /payments/webhook/paymob`.
- **Transaction Response callback** (browser GET redirect) — **UX only**. Point the
  "Redirection URL" at your return handler (see §6).

> The per-request `notification_url` / `redirection_url` this driver sends only take
> effect for **card** (and, for redirection, **wallet**) Integration IDs. Every other
> method (BNPL, Apple Pay, kiosk) uses the callback URLs configured **once on the
> Integration ID** in the Paymob dashboard — a merchant-setup requirement the package
> cannot set remotely.

---

## 4. Supported flows

### `hosted_checkout` (the whole initiation story)

```php
// config/payments.php
'flows' => [
    'pay_link_paymob' => [
        'gateway' => 'paymob',
        'strategy' => 'hosted_checkout',
        'params' => ['success_url' => '/pay/success', 'cancel_url' => '/pay/cancel'],
    ],
],
```

```php
$pending = Payments::flow('pay_link_paymob')
    ->charge(Money::of('40.00', 'EGP'))
    ->execute();

return redirect($pending->redirectUrl());   // → https://accept.paymob.com/unifiedcheckout/?publicKey=…&clientSecret=…
```

The row stays `Created` while the redirect is pending, keyed on the Paymob **order
id**. The authoritative webhook (and/or the return) advances it to `Succeeded`.

Per-call `payment_methods` override (documented-unportable escape hatch):

```php
Payments::flow('pay_link_paymob')
    ->charge(Money::of('40.00', 'EGP'))
    ->withGatewayOptions(['payment_methods' => [4345907, 4345908]]) // integration ids or "card"/"apple_pay"
    ->execute();
```

### Refunds (full + partial)

The frozen `refund()` primitive via `Payments::refund()` (no `SupportsRefundManagement`
— RefundManager degrades to the primitive). Full, partial, and multiple sequential
partials are supported; `$reason` is recorded in the package ledger only (Paymob has
no reason field).

```php
Payments::refund($payment->uuid);                          // full
Payments::refund($payment->uuid, Money::of('10.00', 'EGP')); // partial
```

### Capture / Void (Auth/Cap follow-ups)

Configure a card Integration ID as **Auth/Cap** in the Paymob dashboard; the hosted
flow then lands the row on `RequiresCapture`, from which:

```php
Payments::capture($payment->uuid);                          // full remaining
Payments::capture($payment->uuid, Money::of('25.00', 'EGP')); // partial
Payments::void($payment->uuid);                             // release the hold
```

Uncaptured Auth/Cap amounts auto-void after 14 days (Paymob-side).

---

## 5. The reference round-trip (order id → transaction id)

At initiation Paymob has **no transaction id** — only the order id
(`intention_order_id`), so the ledger row is keyed on it (the only correlation key
present + HMAC-covered in **both** callback channels). The callback's canonical
reference is the **transaction id** (`obj.id`).

```
createCheckoutSession ──► row.gateway_reference = order id (265715202)
        │
        ▼  first Transaction Processed webhook (obj.id = 192036465, obj.order.id = 265715202)
   canonical ref = txn id 192036465  (MISSES the primary lookup)
   alternateReferences = [order id 265715202, merchant_order_id]
        │  WebhookController matches via the order-id ALTERNATE, then
        ▼  applyEventResult re-keys the row order-id → txn-id
   row.gateway_reference = txn id 192036465
        │
        ▼  refund()/void()/capture()/retrieve() now receive the txn id straight off the row
```

This rides the one sanctioned core evolution: `NormalizedEvent` grew a trailing,
default-`[]` `$alternateReferences`, and `WebhookController::ingest()` a guarded
fallback loop — the **same** mechanism that upgrades a Stripe `cs_` checkout row to
its `pi_`. Every existing driver emits `[]`, so the branch never runs and ingress is
byte-identical.

---

## 6. Browser return (`SupportsReturnConfirmation`)

Paymob's webhook is authoritative; the browser redirect is UX. The return and its
later webhook for the same transaction **collapse onto one dedupe slot** (identical
synthesized `eventId`), so a payment is never applied twice.

Enable the package return route:

```php
// config/payments.php
'webhooks' => ['return_url_enabled' => env('PAYMENTS_RETURN_URL', true)],
```

This lights up `GET {prefix}/paymob/return` (a bare 200 — the right target for a
**headless** app). For a web app, publish the opt-in return-forwarding controller:

```bash
php artisan payments:install --gateway=paymob --stubs
```

It verifies the return query HMAC and forwards to your own success / pending page.
Point the Paymob dashboard "Redirection URL" at it.

---

## 7. HMAC verification (the highest-risk area)

HMAC-**SHA512** keyed with your dashboard HMAC secret, compared with `hash_equals()`.
The ordered value list is **hardcoded, never re-sorted at runtime** (re-deriving the
sort is the #1 failure mode). Two key maps, one algorithm:

```
amount_cents, created_at, currency, error_occured, has_parent_transaction,
<txn id>, integration_id, is_3d_secure, is_auth, is_capture, is_refunded,
is_standalone_payment, is_voided, <order id>, owner, pending,
source_data.pan, source_data.sub_type, source_data.type, success
```

- **Webhook (POST, nested JSON):** txn id at `obj.id`, order id at `obj.order.id`,
  booleans as real JSON booleans, numbers unquoted.
- **Return (GET, flat query):** txn id at `id`, order id at `order_id` (with an
  `order` fallback), values as the literal query strings. The return path tolerates
  PHP's dot→underscore query-param mangling, reading each `source_data.*` field
  dotted-or-underscore (e.g. `source_data.pan` or `source_data_pan`) so a real
  Paymob return still verifies.

Concatenate the values in this order with **no separators** (booleans as
`true`/`false`, null as empty), HMAC-SHA512, hex digest. A mismatch or absent `hmac`
throws `WebhookSignatureException` (→ 400).

> **Money-field discipline:** amounts are populated EXCLUSIVELY from the HMAC-covered
> `amount_cents` / `currency`. Uncovered advisory fields (`refunded_amount_cents`,
> `captured_amount`) are bounds-checked against the covered amount and never gate a
> status transition on their own — reconcile supplies the truth via `retrieve()`.

### Security residuals (HMAC-uncovered fields)

The HMAC covers the ordered list above and nothing else. In particular Paymob does
**NOT** sign `parent_transaction`, `refunded_amount_cents`, `captured_amount`, or
`merchant_order_id` — note that the transaction `order.id` **IS** signed (it is the
`<order id>` slot), so the two must not be conflated. Because the HMAC secret is the
merchant's own, this is not a general external-attacker surface: a valid signature can
only be produced (or replayed) by a party already holding a **genuinely
merchant-signed** callback — an insider, or someone sitting on the webhook stream. For
that threat model, the uncovered fields leave three bounded residuals:

1. **Surfaced-amount understatement/overstatement.** On a replay, the reported partial
   refund/capture amount (`refunded_amount_cents` / `captured_amount`) can be varied
   within `[0, amount_cents]` — bounded by the SIGNED `amount_cents`. This is
   non-transition-gating and ledger-visible; reconcile corrects it while the payment is
   non-terminal.
2. **Dedup-key variation.** Mutating those same unsigned amounts varies the
   `EventDedup` key, permitting a bounded replay along the reported-amount axis. It does
   not move money or change the transition type.
3. **Cross-row transition steering (most serious).** Mutating the unsigned
   `parent_transaction` can steer a refund/void/capture transition onto a **different
   ledger row**. This is a state-integrity issue only — Paymob itself moved no money;
   the effect is a mis-attributed child event on the merchant's own ledger.

**Mitigations in place.** The transition *type* derives EXCLUSIVELY from the
HMAC-signed booleans (`is_refunded` / `is_voided` / `is_capture` / `success`), never
from an unsigned field; `retrieve()` / reconcile is the authoritative source of record
and repairs surfaced amounts and attribution; and `payments:doctor` surfaces drift.

**Hardening #3 — now live (v2.3.0).** Residual #3 (cross-row transition steering via the
unsigned `parent_transaction`) is closed by a two-layer corroboration confined to the
Paymob driver — zero shared-ingress/schema touch:

- **Layer 1 — `PaymobWebhookParser` (pure, always on).** When the SIGNED
  `has_parent_transaction` is true, an empty/absent `parent_transaction` →
  `WebhookSignatureException('child_missing_parent')` and an empty/absent SIGNED
  `order_id` → `WebhookSignatureException('child_missing_order')` (both → ingress 400,
  state untouched). A missing pointer can no longer silently fall back to the child's own
  id and mis-key the row, and the signed corroboration anchor is now mandatory on every
  child event.
- **Layer 2 — `PaymobGateway::parseWebhook()` AND `parseReturn()` (child events only).**
  The corroboration runs on **both** ingress channels — the server-to-server webhook and
  the browser return — so a signed child callback replayed as a return cannot bypass it.
  The UNSIGNED `parent_transaction` is corroborated against Paymob's **own authoritative
  transaction record**, fetched by the SIGNED child txn id (`id`): both the authoritative
  `parent_transaction` AND the authoritative `order.id` must match the callback's
  (`order.id` cross-checked against the SIGNED `order_id`). A mismatch is a rejection
  (`WebhookSignatureException` → 400, logged `payments.webhook.paymob_child_parent_mismatch`);
  a transport/5xx failure propagates as `GatewayUnavailableException` (Paymob redelivers).

**Residual trust when `PAYMOB_API_KEY` is unset.** Layer 2 needs the legacy inquiry
credential. Per the ratified *api-key-optional* contract, when `PAYMOB_API_KEY` is
unconfigured the cross-check is **SKIPPED** with a loud
`payments.webhook.paymob_child_parent_unverified` warning (rejecting would break refund
webhooks for every merchant honoring that contract) — Layer 1 still applies. So Paymob
refund/void/capture webhooks are **fully corroborated only when `PAYMOB_API_KEY` is set**;
without it the child-event parent pointer rests on Layer 1 + reconcile, and
`payments:doctor` surfaces the residual. Child events are rare, so the one extra inquiry
per child callback is not a hot-path cost.

---

## 8. Status mapping

Paymob has no status STRING on a callback — status is a boolean tuple, mapped
deterministically (loud `UnmappedGatewayStatus` on an impossible tuple):

| Callback tuple | `PaymentStatus` |
| --- | --- |
| `pending` | `Processing` |
| `success && is_voided` | `Canceled` |
| `success && is_refunded` | `Refunded` (the ledger decides `PartiallyRefunded`) |
| `success && is_auth && !is_capture` | `RequiresCapture` (the auth-hold landing) |
| `success` | `Succeeded` |
| `!success && !pending` | `Failed` |
| intention `status: "intended"` | `Created` |

`Expired` is reached only via `retrieve()` / reconcile — Paymob fires callbacks only
on success/decline, so an abandoned intention never calls back.

---

## 9. Deferred / disclaimed (loud, not silent)

- `book_pay_later` (`authorize_capture`) — needs `Authorize` (dashboard-configured, not
  API-requestable). Capture/void ship as follow-up ops instead.
- `pay_now` (`payment_intent`) — needs `CreateIntent` (Paymob has no client-confirm intent).
- `save_card` / `subscription` / off-session — the Card-Token HMAC scheme is a separate follow-up.
- customers, connect, transfers, payouts — no analogue in scope.

Each fails at deploy time via the `ConfigValidator`-vs-`supports()` check.

---

## 10. Testing

No separate sandbox base URL — mode is the **keys** you use. Paymob test cards:

| Card | Number | Exp | CVV |
| --- | --- | --- | --- |
| Mastercard | `5123456789012346` | 01/39 | 123 |
| Mastercard | `5123450000000008` | 01/39 | 123 |
| Visa | `4111111111111111` | 01/39 | 123 |

Mobile wallet test number `01010101010`, MPIN `123456`, OTP `123456`.

`payments:doctor` warns when a paymob gateway has an empty `hmac_secret` (callbacks
unverifiable) or empty `api_key` (retrieve/reconcile degraded). At runtime, an empty
`hmac_secret` is **fail-closed**: both `parseWebhook()` and `parseReturn()` reject every
delivery with `missing_hmac_secret` → 400 (an empty HMAC key is forgeable by anyone),
matching the Stripe/MyFatoorah precedent.
