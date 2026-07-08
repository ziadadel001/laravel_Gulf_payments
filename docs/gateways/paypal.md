# PayPal fit matrix (design doc — no code)

Locks in that the FROZEN `GatewayDriver` contract needs **no new primitive**
for PayPal (WAVE4_BRIEF.md item C). This is a design doc only; a real
`PayPalGateway` implementation is a separate, post-Wave-4 decision (per
FABLE_ROADMAP.md's sequencing note).

## Shape

PayPal Orders v2 (`Orders API`) is the relevant surface: create an order
(`intent: CAPTURE` or `AUTHORIZE`), redirect the payer to PayPal's approval
page, the payer approves and PayPal redirects back to `return_url` with
`?token={order_id}&PayerID=...`, and the app then calls **capture** (or
**authorize**) on that order id server-side to actually move money. PayPal
also sends asynchronous webhooks for the same lifecycle, but the *canonical*
confirmation for a payer-present checkout is the browser return, followed by
the app-initiated capture call — not a webhook the app must wait on.

## `supports(Capability)` — the honest table

| `Capability` | PayPal | Primitive | Notes |
|---|---|---|---|
| `CreateIntent` | ✅ | `createIntent()` → `POST /v2/checkout/orders` with `intent: CAPTURE` | Maps cleanly; the "intent" *is* a PayPal Order. |
| `HostedCheckout` | ✅ | `createCheckoutSession()` → the same Orders create call, returning the `approve` HATEOAS link as `RedirectAction::$url` | PayPal has no separate "Checkout Session" object — an Order IS the hosted-page-first primitive, so this maps onto the same call as `CreateIntent` with `ActionType::Redirect`. |
| `Authorize` | ✅ | `authorize()` → Orders create with `intent: AUTHORIZE` | Manual-capture hold flow (`book_pay_later`) works unchanged. |
| `Capture` | ✅ | `capture()` → `POST /v2/checkout/orders/{id}/capture` (or `/payments/authorizations/{id}/capture` post-authorize) | **This is the load-bearing mapping**: PayPal's "capture on return" is *exactly* the existing frozen `capture(string $gatewayReference, ?Money $amount)` primitive — no new verb needed. The order id IS the `$gatewayReference` the ledger already keys on. |
| `PartialCapture` | ✅ | `capture()` with `amount` less than the authorized total | PayPal authorizations support partial capture natively. |
| `Void` | ✅ | `void()` → `POST /v2/payments/authorizations/{id}/void` | Releases an uncaptured authorization. |
| `Refund` / `PartialRefund` | ✅ | `refund()` → `POST /v2/payments/captures/{id}/refund` | `$amount === null` ⇒ full refund; partial otherwise. |
| `ThreeDSecure` | ✅ (via PayPal's own SCA — no `client_secret`) | N/A | PayPal's approval flow IS its own SCA-equivalent; the `RedirectAction::$type` is always `ActionType::Redirect`, never `ClientConfirm` — PayPal has no client-side-SDK-confirm step analogous to Stripe's `client_secret`. |
| `OffSession` | ✅ | `createIntent()` with a vaulted payment token (`vault_id`) | Requires the PayPal Vault API; out of scope for a first cut. |
| `NativeIdempotency` | ✅ | `PayPal-Request-Id` header | Forwarded via the same `Concerns\ForwardsIdempotency` trait `AbstractGateway` ships — attach only when the manager's idempotency key is non-empty. |
| `Webhooks` | ✅ | `parseWebhook()` | PayPal webhooks (`CHECKOUT.ORDER.APPROVED`, `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.REFUNDED`, `PAYMENT.CAPTURE.DENIED`, ...) map onto the existing `NormalizedEvent` vocabulary the same way Stripe's do. |
| `NativeEventDedup` | ✅ | PayPal's `id` field on both webhook events AND the return's `token`/order id | PayPal supplies stable ids on both channels — pass them through verbatim rather than synthesizing via `Support\EventDedup`. |

**Every case is `true`** — unlike a bare-bones hosted-page PSP, PayPal is a
full-featured driver much like Stripe, so it is a natural `AbstractGateway`
subclass with almost every primitive overridden (only `PartialCapture` /
`PartialRefund` piggyback on `Capture`/`Refund` taking a non-null `$amount`,
matching the existing `Capability` design where those two are documented
refinements rather than separate primitives).

## Two confirmation channels, one ingress pipeline each

1. **Browser return (primary, payer-present checkout).** PayPal redirects to
   `return_url?token={order_id}&PayerID={payer_id}`. A `PayPalGateway`
   implements `Contracts\SupportsReturnConfirmation::parseReturn(array $query,
   array $headers): ?NormalizedEvent` (Wave 4, Opus's return-URL ingress item):
   it reads `$query['token']` as the order id (the SAME reference
   `createCheckoutSession()`/`createIntent()` stored — the reference
   round-trip the conformance kit's CRITICAL assertion enforces), calls
   PayPal's `GET /v2/checkout/orders/{token}` server-side to *verify* the
   order is genuinely `APPROVED` (never trust query params alone — PayPal's
   return has no signature, so server-side verification via the API IS the
   integrity check, functionally replacing an HMAC), and returns a
   `NormalizedEvent` the ingress advances exactly like a webhook (§5.4's
   verify → claim-dedupe-slot → advance → applyEventResult, reused verbatim
   by `WebhookController::return()`). The flow then explicitly calls
   `capture()` on that same order id — the existing frozen primitive, not a
   new one.
2. **Webhook (secondary, confirms the same transition asynchronously).**
   `parseWebhook()` verifies PayPal's webhook signature (PayPal signs with an
   RSA/SHA256 scheme via the `PAYPAL-TRANSMISSION-SIG` header rather than
   Stripe's HMAC, verified against PayPal's certificate) and normalizes into
   the same `NormalizedEvent` shape. Because both channels resolve to the
   SAME order id reference and (per `NativeEventDedup`) the SAME PayPal event
   id, whichever arrives first claims the dedupe slot and the second is a
   clean `200`-duplicate — no double-capture risk even if the return and the
   webhook race.

## Verification note

PayPal does **not** use the MD5/HMAC-over-raw-query scheme Tap/PayTabs/Moyasar
use for their return (see `docs/gateways/gulf-psp.md`). Its two verification
mechanisms are: (a) for webhooks, `POST /v1/notifications/verify-webhook-signature`
or local certificate verification against `PAYPAL-TRANSMISSION-SIG`; (b) for
the browser return, there is no signature at all — verification is a
server-side `GET /v2/checkout/orders/{token}` call confirming the order's
actual status before ever calling `capture()`. Either verification failure (a
bad webhook signature, or an order that comes back `CREATED`/`VOIDED` instead
of `APPROVED`) throws `Gulf\Payments\Exceptions\WebhookSignatureException`,
which the existing ingress boundary turns into `400` — the same boundary every
other gateway already uses, so no ingress code changes for this case.
