# Gulf PSP fit matrix — Tap / PayTabs / Moyasar (design doc — no code)

Locks in that the FROZEN `GatewayDriver` contract needs **no new primitive**
for the three flagship regional Gulf PSPs (WAVE4_BRIEF.md item C). This is a
design doc only; a real driver implementation is a separate, post-Wave-4
decision (per FABLE_ROADMAP.md's sequencing note). All three share the same
shape closely enough to cover in one matrix — differences are called out
inline.

## Shape

Tap (KNET/mada/cards, Kuwait/GCC), PayTabs (mada/cards, Saudi/GCC) and Moyasar
(mada/STC Pay/cards, Saudi) are all **hosted-page-first** PSPs: the app
creates a "charge"/"invoice" server-side, redirects the customer to a
gateway-hosted payment page (this is the important structural fact — there is
no client-side SDK confirm step analogous to Stripe's `client_secret`), the
customer completes payment there, and the gateway redirects the browser back
to a configured `return`/`callback` URL with the charge id (and, for some, a
signed hash) in the query string. A server-to-server webhook (Tap: "Post
URL"; PayTabs: "callback"; Moyasar: "webhook") typically also fires, but the
browser return is the primary, payer-present confirmation path.

## `supports(Capability)` — the honest table

| `Capability` | Tap / PayTabs / Moyasar | Primitive | Notes |
|---|---|---|---|
| `CreateIntent` | ❌ | — | These PSPs have no non-hosted "confirm inline" mode in the common case — everything routes through a hosted page. An honest driver **disclaims** this (`supports() === false`); `AbstractGateway`'s default then throws `UnsupportedCapability` if a flow ever calls it, exactly the contract's intended behaviour. |
| `HostedCheckout` | ✅ | `createCheckoutSession()` → the PSP's "create charge"/"create invoice" call, returning its hosted-page URL as `RedirectAction::$url` (`ActionType::Redirect`) | The **only** initiation primitive these drivers implement. This is why `Flows\HostedCheckoutFlow` (already shipped) is the entire integration story for this PSP family — `requiredCapabilities() = [Capability::HostedCheckout]` and nothing else needs to resolve. |
| `Authorize` | ⚠️ PSP-dependent | Tap/PayTabs: some card processors support a manual-capture hold; Moyasar: capture-on-charge only (no hold) | Implement only if the specific PSP's docs confirm a hold primitive; otherwise honestly disclaim it — a `book_pay_later`-style flow simply is not offered through this driver. |
| `Capture` | ⚠️ PSP-dependent | Mirrors `Authorize` — only meaningful where a hold exists | Same honesty rule: disclaim if there is no server-side capture-after-authorize call. |
| `Void` | ⚠️ PSP-dependent | Mirrors `Authorize`/`Capture` | Same rule. |
| `Refund` / `PartialRefund` | ✅ | `refund()` → each PSP's refund-by-charge-id endpoint | All three support full and partial refunds by charge/transaction id. |
| `ThreeDSecure` | ✅ (implicit) | N/A — folded into the hosted page itself | The hosted page already performs 3DS/OTP; there is no separate client-side step, so `RedirectAction::$type` is always `ActionType::Redirect`, never `ClientConfirm`. |
| `OffSession` | ❌ (typically) | — | None of the three has a first-class saved-card off-session charge in the common integration; disclaim unless a specific PSP's tokenization product is confirmed. |
| `NativeIdempotency` | ⚠️ PSP-dependent | An `X-Idempotency-Key`-style header if the PSP documents one; otherwise the manager's own DB-unique `idempotency_key` column is still the source of truth regardless | Forward via `Concerns\ForwardsIdempotency` when present; if absent, this is simply `false` — the package's dedupe guarantee does not depend on it. |
| `Webhooks` | ✅ | `parseWebhook()` | All three send an async POST callback; useful as a secondary confirmation channel even though the return is primary. |
| `NativeEventDedup` | ❌ | — | None of the three reliably guarantees a globally-unique, stable event id across BOTH the return and the webhook for the same logical transition. Disclaim this and synthesize a deterministic id via `Support\EventDedup::key(gateway, reference, status, occurredAt)` instead (see below) — this is precisely the "hashed dedupe" the roadmap calls for. |

## Return ingress is the primary path, not a fallback

A driver for this family implements
`Contracts\SupportsReturnConfirmation::parseReturn(array $query, array
$headers): ?NormalizedEvent` (Wave 4, Opus's return-URL ingress item). The
route is `GET {prefix}/{gateway}/return` (e.g.
`GET payments/webhook/tap/return`), loaded only when
`config('payments.webhooks.return_url_enabled')` is `true`, and reuses the
exact §5.4 pipeline `WebhookController::return()` shares with the webhook
action: verify → `findByReference` → `claimDedupeSlot` (insert-or-ignore
first) → `resolveFlowFor` + `advance` → `applyEventResult`. A gateway whose
driver does not implement the interface 404s on this route, so enabling it
for one PSP does not affect any other configured gateway.

The charge/invoice id `createCheckoutSession()` stored on the ledger row IS
the same id the return's query string carries — this is the exact reference
round-trip the driver-conformance kit's CRITICAL assertion
(`test_reference_round_trip_is_matchable_by_parse_webhook`, and its return-URL
analogue) exists to enforce, per WAVE3_AUDIT.txt follow-up #1: a row keyed on
one reference at creation but resolved to a different (or no) reference on
confirmation becomes permanently unreachable despite money having moved.

## Verification note — MD5/HMAC, not RSA/certificate

Unlike PayPal (`docs/gateways/paypal.md`), this PSP family typically signs
both the return query string and the webhook payload with a **shared-secret
hash**, not an asymmetric signature:

- **Tap**: HMAC-SHA256 over the callback body using the secret key, or (for
  older integrations) an `hmac` query parameter to verify.
- **PayTabs**: an `signature` field that is an HMAC-SHA256 of the response
  payload using the PayTabs server key.
- **Moyasar**: a `secret_token` configured on the webhook endpoint, compared
  directly (bearer-token style) rather than a computed hash, though card-level
  callbacks may also carry an MD5-style checksum depending on the integration
  version.

In every case the verification is a **local recomputation** (HMAC/MD5 over
the known fields using a shared secret) rather than a network call or a
certificate check. A `parseReturn()`/`parseWebhook()` implementation:

1. Recomputes the expected hash/signature from the raw query/body + the
   configured secret.
2. Compares it to the value the PSP sent using a constant-time comparison
   (`hash_equals()`), never `===`.
3. On mismatch, throws `Gulf\Payments\Exceptions\WebhookSignatureException`
   — the SAME exception every other gateway throws for a bad signature,
   which the existing ingress boundary turns into `400` without any new
   ingress code. On success, it still does not necessarily trust the query
   string blindly for money-moving fields (amount/currency) — cross-check
   those against the ledger row's own recorded amount before advancing, the
   same discipline `StripeWebhookParser` applies by normalizing to the row's
   own reference rather than trusting arbitrary event fields.

## Dedupe: hashed key, not a native event id

Because `NativeEventDedup` is honestly `false` for this family,
`Support\EventDedup::key('tap', $reference, $status->value, $occurredAt)`
(sha256 of the tuple, per its documented contract) becomes the
`NormalizedEvent::$eventId` for both the return and the webhook. Since both
channels resolve to the SAME `$reference` and (once the flow settles) the SAME
`$status`/`$occurredAt`, they hash to the SAME key — so whichever confirmation
arrives first claims the dedupe slot and the second is a clean `200`-duplicate,
exactly like the PayPal case, without requiring the PSP to supply a native id
at all.
