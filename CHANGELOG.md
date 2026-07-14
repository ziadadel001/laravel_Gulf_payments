# Changelog

All notable changes to `gulf/payments` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.11.3] — 2026-07-14

**Hardening pass — eight audit findings, each with a regression test.** No new gateway, no contract
change, no new dependency; the frozen `GatewayDriver` contract and the webhook ingress stay
byte-identical. A focused multi-auditor sweep (six parallel readers, adversarial cross-verification)
surfaced eight defects/gaps ranging from a money-safety hazard to DX papercuts; all eight are fixed
and locked. Full suite **2062 passed / 53 skipped / 0 failed**, PHPStan L8 clean, Pint clean.

### Fixed — money safety

- **Deterministic idempotency key on a scheduled balance settlement.** `PaymentManager::settleBalance()`
  minted a fresh random idempotency key each attempt, so a settlement whose response was LOST in
  transit (transient network failure) would be re-charged under a NEW key on the next scheduler tick
  — a duplicate off-session charge. The key is now derived: `balance:<uuid>:a<failed-child-count>`.
  The failed-child count only advances on a genuine gateway DECLINE (never on a transient no-response),
  so a lost-response retry reuses the SAME key (the gateway dedupes it) while a real decline correctly
  rotates to a fresh attempt. Mirrors the existing `chargeSubscription()` derivation. Two tests lock
  both halves (reuse-on-transient, rotate-on-decline).

- **Tap refund-webhook corroboration.** A `charge.refunded` webhook naming a `re_…` refund now
  GETs `/v2/refunds/{id}` and asserts the authoritative `charge_id` matches the delivered charge
  before the ledger is touched — a forged/retargeted refund event is rejected
  (`refund_charge_mismatch` / `refund_corroboration_failed`), and a `GatewayUnavailableException`
  propagates so the sweep retries rather than silently accepting. Mirrors
  `PaymobGateway::corroborateChildParent`. Four tests.

### Fixed — correctness

- **`disputed → partially_refunded` is now a permitted transition.** The state machine allowed a
  full refund of a disputed payment but not a PARTIAL one, so a partial refund issued while a dispute
  was open was stranded (the transitioner rejected the authoritative gateway event). Widened the
  `disputed` ALLOWED row to include `partially_refunded`. (The audit's first-pass fix proposed
  rejecting the event; adversarial verification corrected it to widening the table so a real refund
  is never dropped.) Test added.

- **Reconcile no longer reports a same-state poll as a "repair".** `ReconcilePendingPayments` counted
  every applied poll toward `payments.reconcile.repaired` and fired `ReconcileRepaired`, even when the
  gateway reported the SAME status the row already held (a genuinely still-pending intent) — inflating
  the repair metric. The repaired counter + event are now gated on an actual status CHANGE. Crucially,
  the same-state event is still APPLIED so the lifecycle event re-emits — the load-bearing backstop a
  `SupportsOrderAuthorization` reactor (Tamara / PayPal) relies on to re-fire the authorise/capture
  for a stuck approved row. Test asserts: no false repair, but the reactor re-trigger is preserved.

- **Tap refund dedupe keyed on the refund id.** Two DISTINCT same-amount partial refunds shared one
  synthetic `eventId` (`refunded:<minor>`), so the second was dropped as a duplicate. The discriminator
  now uses the `re_…` refund id (amount fallback only when absent). Test added.

### Fixed — DX / robustness

- **The published Stripe webhook controller stub no longer references a nonexistent method.**
  `StripeWebhookController.php.stub` called `Payments::handleWebhook()` (no such facade method); it now
  delegates to the package's `WebhookController` (`return $webhooks($request, 'stripe')`), the same
  ingress the auto-registered route uses. Test asserts the stub is valid PHP, carries no `handleWebhook`,
  and delegates.

- **Every opt-in installer now tells the operator to ACTIVATE the gateway.** Each gateway ships its
  `config('payments.gateways.<key>')` block COMMENTED and will not resolve until it is uncommented and
  a flow points at it — but the install output never said so, and four config comments (paymob,
  myfatoorah, tabby, tamara) falsely claimed the installer did the activation. Each opt-in installer
  now surfaces an `ACTIVATE THIS GATEWAY: uncomment …` note as its FIRST post-install note, and the
  four misleading comments are corrected. Nine tests (one per opt-in gateway).

- **Paymob legacy-token refresh under a mid-inquiry 401.** Regression coverage locks that the child
  cross-check recovers a 401 on `/api/acceptance/transactions/*` by force-refreshing the legacy token
  and retrying the inquiry with the fresh Bearer (rather than aborting the corroboration). Test added.

## [2.11.2] — 2026-07-13

### Fixed — the `payments:install --stubs` route fragments (ship-broken out of the box)

Every published route stub began with `use Illuminate\Support\Facades\Route;` (and a controller
import). The installer APPENDS each fragment verbatim to the app's `routes/web.php` — which already
imports `Route` — so the moment the routes loaded, PHP fataled with **"Cannot use
Illuminate\Support\Facades\Route ... because the name is already in use"** (and the `use` statements
landed mid-file after existing routes). Publishing any gateway's `--stubs` broke the app until the
duplicate import was removed by hand.

All 11 route stubs (the 8 gateway return routes + the Stripe webhook/checkout fragments) are now
**self-contained**: no top-level `use` imports — the `Route` facade and the published controller are
referenced by fully-qualified name inline, so the fragment is valid appended anywhere. A new
regression test (`RouteStubsAppendableTest`) locks the invariant: it asserts no route stub carries a
top-level `use`, and it `php -l`-lints each stub appended to a `Route`-importing `routes/web.php`
(the exact scenario that was failing) — proven to fail on the pre-fix stubs.

## [2.11.1] — 2026-07-13

**Laravel 13 support.** Widened the framework constraint to
`illuminate/support` / `illuminate/contracts` `^11.0 || ^12.0 || ^13.0` so the package installs
alongside `laravel/framework ^13.0` (previously it capped at `^12.0` and Composer refused to
resolve in a Laravel 13 app). No code changes — the full test suite (2018 passed / 53 skipped / 0
failed) was verified green against `laravel/framework v13.19.0` (Testbench 11, Pest 4) as well as
Laravel 11/12; the frozen `GatewayDriver` contract and every gateway behave identically. The
static-analysis / dev matrix continues to target Laravel 11–12.

## [2.11.0] — 2026-07-13

**PayPal — the package's TENTH and FINAL gateway** (global — Orders v2 hosted approve-redirect).
Both the `hosted_checkout` AND `authorize_capture` flows light up **config-only**. It is the
package's FIRST truly global driver, its FIRST OAuth Bearer credential, and its FIRST asymmetric
(RSA/certificate) webhook verify. The frozen `GatewayDriver` contract, `RedirectAction`,
`ActionType`, `NormalizedEvent`, `PaymentStateMachine`, `PaymentTransitioner`, and the
`WebhookController` ingress are all **byte-identical**; **zero new Composer dependencies** (the
driver rides `Concerns\SendsHttpRequests` + `ext-openssl` + core `crc32()`, no SDK). A non-PayPal
install never loads a line of PayPal.

### Changed — the ONE shared-code change (pre-pinned)

- **The merchant-authorise reactor registration MOVED to the core provider.**
  `Event::listen(PaymentProcessing::class, AuthorizeApprovedOrder::class)` relocated from
  `TamaraServiceProvider::boot()` into `PaymentsServiceProvider::boot()` — the one-time move the
  ratified Tamara design mandated verbatim for the SECOND `SupportsOrderAuthorization` adopter
  (PayPal). `TamaraServiceProvider` no longer has a `boot()`. Behaviorally **INERT** for every
  gateway without `auto_authorise` (the listener's dispatch-time `shouldQueue()` gate is a cheap
  config read that returns false — zero container resolution, zero queue pushes). ONE
  `Event::listen`, ever; the listener class itself is UNTOUCHED. (Done before this build.)

### Added — the PayPal driver (`src/Gateways/PayPal/`)

- **`PayPalGateway`** (`extends AbstractGateway implements SupportsReturnConfirmation,
  SupportsOrderAuthorization`) — hosted approve-redirect on Orders v2: `createCheckoutSession`
  (`intent: CAPTURE`) / `authorize` (`intent: AUTHORIZE`) → the `approve` link redirect;
  `authorizeOrder()` = the intent-branched post-approval merchant COMMAND fired by the queued
  reactor (a PURE outbound capture/authorize, **no ledger write** — the webhook is the sole
  applier); `capture` (intent-branched, partial via the authorization, a REQUIRED follow-up GET for
  the CUMULATIVE); `void` (uncaptured holds; a CAPTURE-intent order → a distinct non-retryable
  decline); `refund` (resolves the capture id; returns the INCREMENT); `retrieve`; and the
  retrieve-confirmed `parseReturn` (the return is UNSIGNED — the server-side order GET IS the
  integrity check; `PayerID` is never trusted). Single-axis order-id ledger (`alternateReferences =
  []`); major-unit decimal-string amounts (HUF/TWD excluded by default — the zero-decimal trap
  fails LOUD, never silently rounds). `sendAuthed()` attaches the OAuth Bearer and retries ONCE on
  a 401.
- **`PayPalTokenProvider`** (foundation, shipped v2.11.0) — the package's FIRST OAuth Bearer
  credential, mirroring `PaymobAuthTokenProvider`: an app-cache-stored token under a credential-and-
  host-scoped key with a DYNAMIC TTL = `max(60, expires_in − 300)`, and `forget()` eviction.
- **`PayPalWebhookVerifier`** (foundation) — the FIRST asymmetric verify: offline CRC32 +
  `SHA256withRSA` against the **host-pinned** (`*.paypal.com`, the SSRF gate) per-URL-cached cert is
  PRIMARY, with the authenticated `POST /v1/notifications/verify-webhook-signature` as the automatic
  FALLBACK. Fails CLOSED on an empty `webhook_id` / header-less delivery / non-`SUCCESS`; a
  transport/5xx propagates as `GatewayUnavailableException` (never fail-open).
- **`PayPalWebhookParser`** — the single normalize owner (`fromOrder`) over a RETRIEVED order, plus
  `resolveOrderId` (webhook = signal, order = truth). `amountCaptured` = the cumulative captured
  total; `amountRefunded` = the cumulative refunded total when `refunds[]` is exposed, else **null**
  (the Tap-F1 overlay-safe posture). Fixed-sentinel eventId so the return and the webhook collapse
  onto ONE dedupe slot. `NativeEventDedup` disclaimed (the return has no event id).
- **`PayPalStatusMapper`** (foundation) — the COMPOSITE `fromOrder` mapper (intent + order status +
  nested captures/authorizations/refunds); `CreateIntent` disclaimed; loud `UnmappedGatewayStatus`.
- **`PayPalErrorMapper`** (foundation) — `{name, details[].issue, debug_id}` → the package exception
  hierarchy, with the PayPal `debug_id` threaded into every context.
- **`PayPalServiceProvider`** — standalone, config-gated (registered only when `gateways.paypal`
  is present); binds the token provider + verifier off the app cache; **EMPTY `boot()`** (the
  reactor lives in the core provider).
- **`PayPalInstaller`** + `stubs/paypal/{PayPalReturnController,routes-paypal-return}.php.stub` —
  `payments:install --gateway=paypal` writes the four `PAYPAL_*` env keys and prints the OAuth /
  webhook-subscription-id / queue-worker / reconcile / sandbox-vs-live / currency / return-route
  setup notes; the opt-in `--stubs` publishes the return-forwarding controller + route.

### Wiring

- `config/payments.php`: a commented `gateways.paypal` block (client_id/secret/webhook_id, sandbox-
  default base_url, the currency allow-list, `auto_authorise` default TRUE, `defaults`).
- `PaymentsServiceProvider`: the tenth config-gated provider guard + the unconditional
  `PayPalInstaller` registration.

## [2.10.0] — 2026-07-13

**Fawry / FawryPay — the package's NINTH gateway** (Egypt — hosted card page + mobile wallets + the
reference-code `PayAtFawry` cash-at-outlet model). Both the `hosted_checkout` AND `authorize_capture`
flows light up **config-only**. The frozen `GatewayDriver` contract, `RedirectAction`, `ActionType`,
`NormalizedEvent`, `PaymentStateMachine`, `PaymentTransitioner`, and the `WebhookController` ingress
are all **byte-identical**; **zero new Composer dependencies** (the driver rides
`Concerns\SendsHttpRequests`, no SDK). A non-Fawry install never loads a line of Fawry.

### Added — the Fawry driver (`src/Gateways/Fawry/`)

- **`FawryGateway`** (`extends AbstractGateway implements SupportsReturnConfirmation`) — the defining
  trait: a **`PayAtFawry` checkout returns NO redirect** — the row sits at the existing `processing`
  status (for DAYS, legitimately) with the cash `referenceNumber` in `raw`, resolved by the
  Notification V2 webhook (a state DURATION, not a new operation — **no new `PaymentStatus` case**).
  The `CARD` branch returns a signed `RedirectPost` (reusing the `payments::post-redirect` view);
  `MWALLET` mirrors the pending posture. Real dedicated ops: `authorize` (card, token-first,
  `authCaptureModePayment`), `capture` (partial via `captureAmount` + a REQUIRED `Status V2` follow-up
  for the CUMULATIVE), a **routed** `void` (unpaid reference → `cancel-unpaid-order`; card hold →
  `payment/cancel`), `refund` (resolves the Fawry `referenceNumber` first; returns the INCREMENT),
  and `retrieve` via `Status V2`. **THE SIGNATURE IS THE AUTH** — no bearer token; amounts are
  MAJOR-unit 2dp EGP strings.
- **`FawrySignature`** (foundation, shipped v2.10.0) — the make-or-break: a **plain secret-suffixed
  SHA-256, NOT HMAC** (`hash('sha256', implode('', $values) . $secure_key)`) over each endpoint's
  exact field order; one 2dp amount formatter feeds both the body and the digest. The worked-example
  digest (`98fc7b38…`) and the `hash_hmac`-would-be-wrong negative are test-locked.
- **`FawryWebhookParser`** — fail-closed on an empty secret FIRST (the `messageSignature` is a BODY
  field, not a header); a `NEW`/`PENDING` order-creation notification → **200-ignore** (null); `PAID`
  → `amountCaptured = orderAmount` (the fee-EXCLUSIVE figure, NOT `paymentAmount`); `REFUNDED`/
  `PARTIAL_REFUNDED` → `amountRefunded = null` (the Tap F1 overlay-safe posture) with the
  `paymentRefrenceNumber` dedupe discriminator; single-axis `gatewayReference = merchantRefNumber`
  (`alternateReferences = []`); fixed-sentinel eventId so the retrieve-confirmed return and the
  webhook collapse onto ONE dedupe slot.
- **`FawryConfig`** (foundation; staging-default base URL, EGP allow-list), **`FawryStatusMapper`**
  (the 7-status table, channel-aware `NEW`/`PENDING`, loud on unknown), **`FawryErrorMapper`** (the
  200-with-error-body router + the 9946/9935/9954 mappings) — all shipped in the foundation —
  plus **`FawryServiceProvider`** (config-gated, auto-registered) and **`FawryInstaller`** + the
  opt-in return stub.

### Wiring (additive only)

- `config/payments.php` — a commented `gateways.fawry` block; `PaymentsServiceProvider` — the ninth
  config-gated provider guard + the unconditional `FawryInstaller` registration;
  `docs/gateways/fawry.md`; README gateway-matrix + install-table + per-gateway section.

## [2.9.0] — 2026-07-13

**Amazon Payment Services (APS / ex-PayFort) — the package's EIGHTH gateway and its FIRST
form-POST-redirect PSP** (cards / mada / MEEZA / Apple Pay / KNET / NAPS / Benefit / STC Pay;
Egypt / UAE / KSA / Jordan / GCC). Both the `hosted_checkout` AND `authorize_capture` flows light up
**config-only**. The frozen `GatewayDriver` contract, `RedirectAction`, `ActionType`,
`NormalizedEvent`, `PaymentStateMachine`, `PaymentTransitioner`, and the `WebhookController` ingress
are all **byte-identical**; **zero new Composer dependencies** (the driver rides
`Concerns\SendsHttpRequests`, no SDK). A non-APS install never loads a line of APS.

### Added — the APS driver (`src/Gateways/Aps/`)

- **`ApsGateway`** (`extends AbstractGateway implements SupportsReturnConfirmation`) — the crux:
  `createCheckoutSession()` / `authorize()` make **NO API call**; they locally build a signed
  hidden-field set and return a `RedirectAction{method:'POST', parameters, type: RedirectPost}` the
  browser form-POSTs to `…/FortAPI/paymentPage`. Maintenance ops are JSON POSTs to a different host:
  `CAPTURE` (partial, + a REQUIRED `CHECK_STATUS` follow-up for the CUMULATIVE captured total),
  `VOID_AUTHORIZATION` (full-only), `REFUND` (INCREMENT), and `retrieve()` via `CHECK_STATUS`
  (`query_command`, not `command`). There is **NO auth header** — APS authenticates per-message; the
  amount is a MINOR-UNIT integer.
- **`ApsSignature`** — the make-or-break: ONE plain-SHA algorithm (sort → `k=v` no-separator → wrap
  the phrase at BOTH ends → `hash(sha_type, …)`, NOT HMAC) keyed by TWO secrets — the SHA REQUEST
  phrase signs OUTBOUND, the SHA RESPONSE phrase verifies INBOUND. The phrase is baked into the
  method name so a cross-phrase call cannot be expressed; a crossed config surfaces as message code
  008. The docs' worked-example digest is test-locked.
- **`ApsWebhookParser`** — fail-closed on an empty Response phrase FIRST on BOTH channels; a
  content-sniff decode (JSON and form-urlencoded verify identically); a `04` capture confirmation →
  **200-ignore** (the premature-Succeeded hazard); a `06` refund → `amountRefunded = null` (the Tap
  F1 posture — the ABSOLUTE-overlay regression averted); `gatewayReference = fort_id` +
  `alternateReferences = [merchant_reference]` (the Paymob re-key mechanism); fixed-sentinel eventId
  so the return and its notification twin collapse onto ONE dedupe slot.
- **`ApsConfig`** (sandbox/prod host pair derived from `test_mode`; validated `sha_type`; currency
  allow-list), **`ApsStatusMapper`** (the 2-digit table, loud on unknown), **`ApsErrorMapper`** (the
  200-body failure router + the crossed-phrase 008 diagnosis), **`ApsServiceProvider`** (config-gated,
  auto-registered), and **`ApsInstaller`** + the opt-in POST-forwarding return stub.

### Added — a shared additive asset

- **`resources/views/post-redirect.blade.php`** (`payments::post-redirect`) — a gateway-agnostic
  renderer for ANY `RedirectPost` next-action (an auto-submitting hidden-input form). APS is the
  first producer of the long-existing `ActionType::RedirectPost`; the next form-POST PSP reuses it.
  Inert unless an app explicitly renders it.

### Wiring (additive only)

- `config/payments.php` — a commented `gateways.aps` block; `PaymentsServiceProvider` — the eighth
  config-gated provider guard + the unconditional `ApsInstaller` registration; `docs/gateways/aps.md`.

## [2.8.0] — 2026-07-12

**PayTabs — the package's SEVENTH gateway (mada / cards / KNET / GCC + MENA — KSA / UAE /
Egypt / Oman / Jordan / Global).** The RICHEST regional PSP so far: real hosted checkout AND a
real dedicated auth → capture (partial) → void → refund family, all on ONE endpoint
(`POST {region}/payment/request`) with a switching `tran_type` — so BOTH the `hosted_checkout`
flow AND the `authorize_capture` flow light up **config-only**. The frozen `GatewayDriver`
contract, `NormalizedEvent`, `PaymentStateMachine`, `PaymentTransitioner`, and the
`WebhookController` ingress are all **byte-identical**; **zero new Composer dependencies** (the
driver rides `Concerns\SendsHttpRequests`, no SDK). Every existing gateway behaves identically —
a non-PayTabs install never loads a line of PayTabs.

### Added — the PayTabs driver (`src/Gateways/PayTabs/`)

- **`PayTabsGateway`** (`extends AbstractGateway implements SupportsReturnConfirmation`) —
  hosted checkout (`POST /payment/request` `tran_type:'sale'` → `redirect_url`), real authorize
  (`tran_type:'auth'`), a dedicated Direct **capture** (`tran_type:'capture'` + a REQUIRED
  follow-up `POST /payment/query` for the CUMULATIVE captured total), void (`tran_type:'void'`),
  refund (`tran_type:'refund'`, INCREMENT), retrieve (`POST /payment/query`), and a
  **signed + retrieve-confirmed** browser return (the gateway-side `tranRef` on the query —
  **no `PaymentRepository` coupling**). Auth is the **RAW Server Key** in the `authorization`
  header (NOT Bearer — `withHeaders`, never `withToken`) + `profile_id` in every body; the
  region **base_url is REQUIRED with no default** (fail-fast pre-HTTP listing the region hosts).
- **`PayTabsSignature`** — the make-or-break: ONE HMAC-SHA256 (hex, `hash_equals`) with **TWO
  channel-routed pre-images** (the Paymob analogue) — the callback/IPN hashes the **entire raw
  body** vs the `Signature` header (never a decode/re-encode round-trip); the return hashes a
  **rebuilt, sorted query string** vs the `signature` field (drop `signature` → `array_filter`
  the empties incl. the string `'0'` → `ksort` → `http_build_query`, quirks reproduced verbatim
  from PayTabs' own PHP). Signed with the SAME Server Key that authenticates — no separate
  webhook secret.
- **`PayTabsWebhookParser`** — fail-closed on an empty server key FIRST on BOTH channels; a
  capture-child IPN → **200-ignore** (the premature-Succeeded hazard); a refund-child normalizes
  to its parent `tran_ref` with `amountRefunded = null` (the Tap F1 posture — the ABSOLUTE
  overlay would regress the cumulative); a void-child → Canceled; a fixed-sentinel `EventDedup`
  key (status + cumulative-amount / child-`tran_ref` component) so the webhook + retrieve-confirmed
  return collapse onto ONE dedupe slot; `alternateReferences` always `[]`.
- **`PayTabsConfig` / `PayTabsStatusMapper` / `PayTabsErrorMapper`** — the immutable config VO
  (region-scoped `profile_id`/`server_key`, the no-default `base_url`, the currency allow-list,
  zero-code `defaults`; NO `webhookSecret` — both schemes sign with the Server Key), the LOUD
  `(response_status × tran_type)` table (`UnmappedGatewayStatus` on the unknown; `A` is
  polysemous), and the 4xx → package-exception split PLUS the **200-body `E`/`D` Direct-op decline
  trap** (`declineFromResult`).
- **`PayTabsServiceProvider`** (config-gated, standalone) + **`PayTabsInstaller`**
  (`payments:install --gateway=paytabs`, zero composer requires, the `PAYTABS_*` env keys, the
  opt-in **POST-forwarding** `stubs/paytabs/PayTabsReturnController.php.stub` + route) +
  **`docs/gateways/paytabs.md`**.

### Capabilities (honest `supports()`)

- **Supported ✅:** `HostedCheckout`, `Authorize`, `Capture`/`PartialCapture`, `Void`,
  `Refund`/`PartialRefund`, `ThreeDSecure` (real card 3DS folded into the hosted page),
  `Webhooks`, and the `SupportsReturnConfirmation` side-interface.
- **Disclaimed ❌ (LOUD — `supports()` + `AbstractGateway`'s gate + a boot-time
  `ConfigValidator` failure):** `CreateIntent` (no PaymentIntent/`client_secret`);
  `ManageCustomers` / `OffSession` / `SetupIntent` (a bare card-token model, not a
  Stripe-vault-shaped customer vault; MIT is profile-gated); `NativeIdempotency` (no documented
  key — the package ledger is the sole guarantee). `pay_now`/`payment_intent` and
  `save_card`/`subscription`/`deposit_balance` wired to `paytabs` fail at boot.

### Changed — the sanctioned additive wiring (no semantic core change)

- `config/payments.php` gains a shipped-COMMENTED `gateways.paytabs` block (the tabby/tamara/tap
  pattern).
- `PaymentsServiceProvider` gains the SEVENTH config-gated `registerGatewayProviders()` guard
  (mirroring the six existing guards exactly — a non-PayTabs install is byte-identical) and the
  UNCONDITIONAL `PayTabsInstaller` registration.
- `README.md` (gateway matrix + a PayTabs section; gateway count → seven).

## [2.7.1] — 2026-07-12

### Changed — package metadata (no code change)

- **Expanded `keywords`** to cover all six gateways (`paymob`, `myfatoorah`, `tabby`,
  `tamara`, `tap`) + regional terms (`bnpl`, `knet`, `mada`, `gcc`), not just Stripe — for
  Packagist discoverability.
- **Removed the `stripe/stripe-php` `suggest` entry.** `payments:install --gateway=stripe`
  offers to run `composer require stripe/stripe-php` for you (v2.5.1), and a missing SDK
  fails loud at runtime (`GatewaySdkMissing`), so the suggestion was redundant. It remains
  in `require-dev` for the package's own test suite.

## [2.7.0] — 2026-07-12

**Tap Payments — the package's SIXTH gateway (KNET / mada / GCC cards / Benefit / Apple Pay).**
A hosted-page-first **card** PSP with **real auth-then-capture**, genuine card **3-D Secure**,
a native **24h idempotency** window, and both webhook + browser-return confirmation. The
cleanest additive driver so far: **zero shared-code changes**. The frozen `GatewayDriver`
contract, `NormalizedEvent`, `PaymentStateMachine`, `PaymentTransitioner`, and the
`WebhookController` ingress are all **byte-identical**; **zero new Composer dependencies**
(the driver rides `Concerns\SendsHttpRequests`, no SDK). Every existing gateway behaves
identically — a non-Tap install never loads a line of Tap.

### Added — the Tap driver (`src/Gateways/Tap/`)

- **`TapGateway`** (`extends AbstractGateway implements SupportsReturnConfirmation`) — hosted
  checkout (`POST /v2/charges`, `source.id: src_all` → `transaction.url` redirect), real
  authorize (`POST /v2/authorize` → `auth_…`), **capture-on-authorize** (there is NO
  `/capture` route — `POST /v2/charges` with `source.id = auth_…` THEN a required
  `GET /v2/authorize/{id}` for the CUMULATIVE captured total), void
  (`POST /v2/authorize/{id}/void`), refund (`POST /v2/refunds`, INCREMENT), retrieve
  (prefix-branch `chg_`/`auth_`), and a retrieve-based browser return (the gateway-side
  `tap_id` on the query — **no `PaymentRepository` coupling**).
- **`TapHashstring`** — the make-or-break webhook verify: **HMAC-SHA256 (hex)** over an
  ordered `x_<name>`-labelled field concatenation with a **per-currency decimal-formatted
  amount** (the trap: `x_amount3.000` KWD vs `x_amount2.00` SAR, float-free via brick; the
  empty `x_gateway_reference` label is retained), `hash_equals` — signed with the SAME
  `sk_…` key that authenticates (no separate webhook secret).
- **`TapWebhookParser`** — fail-closed on an empty secret FIRST, then case-insensitive
  `hashstring` header verify, then normalize; a refund object normalizes to its parent
  `charge_id` (Paymob-style); `INITIATED` → 200-ignore; a fixed-sentinel `EventDedup` key
  (status + cumulative-amount component) so the webhook + retrieve-based return collapse
  onto ONE dedupe slot; `alternateReferences` always `[]`.
- **`TapConfig` / `TapStatusMapper` / `TapErrorMapper`** — the immutable config VO (single
  host, key-prefix environment, currency allow-list, zero-code `defaults`), the LOUD
  UPPERCASE status table (`UnmappedGatewayStatus` on the unknown; `UNKNOWN`/`INITIATED`
  never guessed), and the 4xx → package-exception split (`void_authorize_not_found` /
  `refund_precondition` / config-vs-decline).
- **`TapServiceProvider`** (config-gated, standalone) + **`TapInstaller`** (`payments:install
  --gateway=tap`, zero composer requires, the `TAP_*` env keys, the opt-in
  `stubs/tap/TapReturnController.php.stub` + route) + **`docs/gateways/tap.md`**.

### Capabilities (honest `supports()`)

- **True:** `HostedCheckout`, `Authorize`, `Capture`, `PartialCapture`, `Void`, `Refund`,
  `PartialRefund`, `ThreeDSecure` (real card 3DS), `NativeIdempotency` (real 24h
  `reference.idempotent` window), `Webhooks`.
- **False (loud):** `CreateIntent` (no PaymentIntent model — boot-rejects `pay_now`), and
  `ManageCustomers` / `OffSession` / `SetupIntent` — **DEFERRED**: Tap genuinely has a vault
  (`cus_`/`tok_`/`card_`/`save_card`/`payment_agreement`), but it does not fit the
  Stripe-vault-shaped `ManagesCustomers` interface, so it is deferred to a Tap-native wave
  rather than forced into dishonest throws (boot-rejects `save_card`).

### Changed — the sanctioned additive wiring (mirrors the v2.2–v2.5 per-gateway pattern)

- `config/payments.php` — a shipped-COMMENTED `gateways.tap` block.
- `src/PaymentsServiceProvider.php` — the sixth config-gated provider guard + the
  unconditional `TapInstaller` registration.
- `README.md` — the gateway-matrix row + a Tap section; the gateway count bumped to SIX.

## [2.6.0] — 2026-07-12

**Completeness pass — docs, catalog, and hygiene.** A whole-package audit for any remaining
bugs / missing logic / missing tables / zero-code gaps. Outcome: the package was already
functionally complete (five gateways each individually judge-QA-certified during the build,
1243 passing tests, Larastan L8, Pint), so this release adds the **missing documentation** and
polish rather than behaviour changes. No frozen-contract change; every existing gateway behaves
identically.

### Added — documentation (the missing surface)

- **`docs/gateways/stripe.md`** — the flagship gateway guide was missing (a `paypal.md` blueprint
  existed but no Stripe page). Written at the rigor of the other gateway docs, code-grounded:
  the honest capability table, which flows light up config-only, the config/env block, SDK
  webhook verification (main vs `/connect` streams), the `pi_`/`seti_`/`cs_→pi_` reference model,
  the full Connect surface, and the zero-code "any flow, any option" story (with honest limits).
- **`docs/README.md`** — a docs **catalog / index**: an overview + a grouped, linked table of
  contents of every doc (Getting started, Gateways, Flows, Connect, Recipes, Reference). The
  top-level `README.md` now links it.
- **Seven reference docs** that previously lived only in the README: `docs/flows/hosted-checkout.md`,
  `docs/flows/recurring.md`, `docs/commands.md` (all artisan commands + the v2.5.1 SDK-install
  offer), `docs/scheduling.md` (the five safety-net jobs + deadlines), `docs/schema-modules.md`
  (the 12 opt-in modules), `docs/events.md`, and `docs/model-traits.md`.

### Changed

- **Package author** corrected to **Ziad Adel** `<ziadadel00120@gmail.com>` in `composer.json`.
- **Removed the `.github/workflows/` CI files** from the package.
- **Corrected a stale comment** in `StripeGateway` (the Wave-5 payout section header wrongly said
  payouts carry "no idempotency key" — `createPayout`/`refundApplicationFee` DO send a
  deterministic key; only the read ops don't). No behaviour change; the code was already correct.

### Verified (completeness audit — no defects found)

- **No missing tables** — all 12 opt-in schema modules (customers, vault, refunds, disputes,
  line_items, ledger, audit, payouts, fees, subscriptions, connected_accounts, transfers) have
  their migrations; the two core tables are present.
- **No incomplete logic** — no stray TODO/FIXME in shipped code (only the `make:gateway` scaffold
  template, by design); disclaimed primitives fail loud, never silently.
- **Zero-code "any flow, any option" for Stripe** — all six flow strategies + every capability
  (Connect direct/destination/separate, customers/vault, refunds, payouts/transfers, setup
  intents, off-session) are reachable with config + facade + `payments:install` only, documented
  in `stripe.md`; the sole app-side steps are the developer's own checkout call and the opt-in
  stubs.

## [2.5.1] — 2026-07-12

### Changed — installer DX: `payments:install` offers to install a gateway SDK for you

- **`payments:install --gateway=stripe`** now, in an **interactive** run, detects that
  `stripe/stripe-php` is missing and — behind a **confirm** — runs
  `composer require stripe/stripe-php:^16.0` for you (streaming composer's output), instead
  of only printing the line. CI / `--no-interaction` / `--dry-run` keep the safe
  instruct-only path (they never shell out), and declining the prompt still surfaces the
  exact command to run yourself. The SDK stays **out** of the package's own `require`, so the
  four HTTP-only gateways (Paymob / MyFatoorah / Tabby / Tamara) remain zero-dependency.
- New `AbstractGatewayInstaller::missingComposerPackages()` (the declared-but-absent SDKs);
  the command runs the composer invocation as an argv array (so a `^`-prefixed version
  constraint is never shell-interpreted, incl. on Windows) via a project-local `composer.phar`
  or `composer` on PATH. `install()` itself still never shells out.

## [2.5.0] — 2026-07-12

**Tamara (BNPL — KSA / UAE / Bahrain / Kuwait / Oman) — the package's FIFTH and FINAL real
gateway**, and the ONLY one that required an additive shared-code change: the
**webhook-driven merchant-authorise seam**. The customer finishes Tamara's hosted BNPL page
(`approved`); then the *merchant* must fire an outbound `POST /orders/{order_id}/authorise`
in reaction to the `order_approved` WEBHOOK (not the browser return), within 72h, or the
order wedges at `approved` and expires, uncapturable. The package delivers that as a
**post-commit, config-gated, QUEUED reactor**. The frozen `GatewayDriver` contract stays
**byte-identical**, `NormalizedEvent` grows nothing, and `WebhookController` /
`PaymentTransitioner` / `ReconcilePendingPayments` are **untouched**; the ONE shared edit is a
single additive state-machine edge. Every existing driver (Stripe, Paymob, MyFatoorah, Tabby,
Fake) behaves identically, and no composer package is added (the driver rides
`Concerns\SendsHttpRequests`; the HS256 JWT verify is hand-rolled). Every disclaim is loud
(`supports()` honesty + a boot-time `ConfigValidator` failure), never silent.

### Added — the webhook-driven-authorise seam (generic, reusable)

- **`Contracts\SupportsOrderAuthorization`** — an OPTIONAL side-interface
  (`authorizeOrder(string): GatewayResponse`) for a gateway whose lifecycle contains a
  post-approval merchant-authorisation step that must fire as an OUTBOUND COMMAND in reaction
  to a webhook. It is `instanceof`-gated exactly like `SupportsReturnConfirmation` /
  `SupportsConnectedAccountScoping` and gets **NO `Capability` case** (appending one would force
  `StripeGateway`'s blanket-true `supports()` to silently claim a capability it does not
  implement — the exact dishonesty the package forbids). The primitive is contractually a PURE
  outbound command: it writes NOTHING to the local ledger; state progression arrives solely via
  the gateway's own later webhook / `retrieve()`.
- **`Listeners\AuthorizeApprovedOrder`** — the package's FIRST self-listener: a generic,
  post-commit, config-gated **QUEUED** reactor on the EXISTING `PaymentProcessing` event (no new
  status, no new event). `shouldQueue()` reads the per-gateway `auto_authorise` flag at
  dispatch time (so Stripe/Paymob/MyFatoorah/Tabby `Processing` events enqueue NOTHING);
  `handle()` re-reads the FRESH row (skips unless still `Processing`), gates on
  `instanceof SupportsOrderAuthorization`, and fires the pure `authorizeOrder()` — a
  `PaymentDeclinedException` (already-authorised) is caught benignly, a
  `GatewayUnavailableException` (transport/5xx) propagates for queue retry (`tries=3`,
  `backoff=[60,600,3600]`). It writes NOTHING, so the `order_authorised` webhook is the SOLE
  applier and `PaymentAuthorized` fires exactly once (deterministically — a reactor write would
  double-emit nondeterministically against `emitFor()`'s missing `from===to` guard). Registered
  ONLY by the config-gated `TamaraServiceProvider::boot()`, so a non-Tamara install registers
  nothing and stays byte-identical.
- **The ONE constitution edit** — `'expired'` appended to `PaymentStateMachine`'s
  `ALLOWED['processing']` (+ the verbatim `StateMachineTest` mirror). It carries the 72h
  `approved → expired` path (`Processing == Tamara 'approved'`); widening-only and provably inert
  for the other four gateways (any reachable `Processing → Expired` they produce is currently a
  silently-DROPPED wedge — the edit is a latent-gap FIX, the Wave-1 refund-reversal-edges
  precedent). A comment-only amendment in `HostedCheckoutFlow` retires the now-false
  "state machine forbids Processing → Expired" clause; behavior unchanged.

### Added — Tamara driver

- **`TamaraGateway`** (`extends AbstractGateway implements SupportsReturnConfirmation,
  SupportsOrderAuthorization`) built against Tamara's REST API (single Bearer `api_token`;
  environment IS the host — sandbox `api-sandbox.tamara.co` (the default) vs production
  `api.tamara.co`, no `test_mode` flag). `createCheckoutSession` → `POST /checkout` → a hosted
  BNPL redirect (`ActionType::Redirect` to `checkout_url`); `authorizeOrder` →
  `POST /orders/{id}/authorise` (the seam command); `capture` → `POST /payments/capture` **then a
  required `GET /orders/{id}`** returning the **cumulative** `captured_amount` (full →
  `Succeeded`, partial stays `RequiresCapture`); `void` → `POST /orders/{id}/cancel` + retrieve
  (full cancel → `Canceled`); `refund` → `POST /payments/simplified-refund/{id}` returning the
  **increment** (the manager accumulates); `retrieve` → `GET /orders/{id}`.
- **Hand-rolled HS256 JWT webhook verification** (`TamaraJwtVerifier`) — Tamara signs every
  webhook with a `tamaraToken` JWT (HS256, key = the Notification Token). The verify is
  header-only (`Authorization: Bearer` — the query copy never reaches the parser), fails
  **closed** on an empty secret (`missing_webhook_secret`), and closes the three hand-rolled-JWT
  footguns: `alg:none` and RS256→HS256 key-confusion are rejected via a strict `alg === 'HS256'`
  check BEFORE any HMAC work, and the signature compare is always `hash_equals`. **No
  `firebase/php-jwt` — zero new Composer dependencies.**
- **Webhook-as-signal → retrieve → normalize** — the webhook body's `data[]` amounts are
  documented-untrustworthy, so `parseWebhook()` verifies the `tamaraToken`, resolves `order_id`,
  and does an outbound `GET /orders/{id}` (safe: it runs BEFORE the ingest transaction, holding no
  lock — exactly why a parser READ is fine while the authorise WRITE needs the reactor). One
  `fromOrder()` normalize owner serves the webhook AND the retrieve-confirmed browser return, so
  the return **collapses onto the webhook's dedupe slot** (a fixed `EventDedup` sentinel replaces
  the timestamp axis Tamara does not share, plus a cumulative capture/refund/cancel discriminator).
- **RETRIEVE-based browser return (no repository coupling)** — unlike Tabby, Tamara has a
  first-class by-reference GET, so `parseReturn()` recovers the order gateway-side (`?order_id`,
  or the baked `?tamara_ref` → `GET /merchants/orders/reference-id/{ref}`) — no
  `PaymentRepository` constructor dependency.
- **Single-axis reference model** — the ledger row is keyed on the Tamara `order_id` (returned
  synchronously by `POST /checkout`) and NEVER re-keyed; `alternateReferences` is always `[]`, so
  the shared ingress alternate-reference loop never runs (byte-identical).
- **`TamaraStatusMapper`** — ONE case-folded table (Tamara spells multi-word statuses
  inconsistently) that fails LOUD (`UnmappedGatewayStatus`) on the unknown. `approved → Processing`
  (NOT a success state — funds are not held, the merchant `authorise` is pending, which is exactly
  what the seam reacts to); `authorised`/`partially_captured`/`updated → RequiresCapture`;
  `fully_captured → Succeeded`; `expired → Expired` (reachable from `new` AND from `approved` via
  the new edge). No new `PaymentStatus` case.
- **`TamaraErrorMapper`** — status-code-first with an `operation` hint: `409` on cancel →
  `cancel_not_authorised` (MUST-NOT-retry — "authorise first"); 4xx on authorise →
  `order_not_authorisable` (the reactor treats this decline-class as benign-final); capture/refund
  precondition conflicts → `capture_not_authorised` / `refund_not_captured`; 401/403 → config error
  with a token/host-pairing hint. Customer eligibility decline is NEVER routed here (it is an async
  `declined` order status).
- **`TamaraConfig`** — `api_token` (Bearer) + `notification_token` (the HS256 secret) + `base_url`
  (sandbox default, `rtrim`) + a **currency allow-list** (`SAR/AED/BHD/KWD/OMR` default, enforced
  as a fast-fail `GatewayConfigurationException` before any HTTP) + **`auto_authorise` (default
  TRUE** — a default-false driver would wedge every payment at `approved`; safe in both Tamara
  modes) + the one-time `tamara.defaults` zero-code block.
- **The 3-tier zero-code strategy** — synthesized defaults (Tier 1) + the one-time
  `tamara.defaults` block (Tier 2, incl. the Tamara-REQUIRED `phone_number` the FlowContext does
  not carry) + per-charge `->withGatewayOptions([...])` (Tier 3), with the **protected driver-owned
  keys** (`total_amount`, `shipping_amount`, `tax_amount`, `order_reference_id`, `merchant_url`)
  re-asserted AFTER the merge. Honestly framed as the slightly-weaker "zero per-charge code + a
  one-time block" claim; a currency→country fallback map (`SAR→SA …`) fills `country_code`.
- **Reconcile safety net — ZERO job changes (emergent)** — a stuck `Processing` row re-emits
  `PaymentProcessing` (the authorise re-trigger surface); a 72h `approved → expired` is detected via
  the new edge; a stuck `Created` checkout picks up `declined → Failed` / `expired → Expired` (the
  PRIMARY decline/expire mechanism, since `order_declined`/`order_expired` webhooks are unconfirmed).
- **`TamaraServiceProvider`** — config-gated auto-registration (registered by
  `PaymentsServiceProvider` ONLY when the `gateways.tamara` block is present, mirroring the four
  existing guards), whose `boot()` is the sole sanctioned registration of the seam reactor listener.
- **`TamaraInstaller`** (`payments:install --gateway=tamara`) — zero composer requires, the four
  `TAMARA_*` env keys, an opt-in `TamaraReturnController` return stub (`--stubs`), and setup notes
  covering the webhook registration (`order_approved` MANDATORY), the **required queue worker**, the
  **`Authorization`-header preservation** deployment caveat (Apache `CGIPassAuth On`), the
  ≤10-minute reconcile cadence, the per-region base URL + sandbox default, and the `auto_authorise`
  choice.
- **Config + docs** — a shipped-commented `gateways.tamara` block in `config/payments.php`
  (incl. `auto_authorise` default true), a README gateway-matrix row + Tamara section, and
  [`docs/gateways/tamara.md`](docs/gateways/tamara.md) (capability/disclaim table, the authorise
  seam + sequence, the one state-machine edge, the JWT verify + operational requirements, the
  capture-cumulative/refund-increment asymmetry, the 3-tier zero-code claim, the reconcile safety
  net, and Open Decisions 1–8 with loud sandbox-verify notes).

### Tests

- `tests/Feature/Conformance/TamaraDriverConformanceTest.php` — the inherited conformance kit: the
  disclaim half (CreateIntent/Authorize throw), status-mapping totality, the single-axis reference
  round-trip, and the retrieve-based return+webhook eventId **collapse** (Assertion 5b).
- `tests/Feature/TamaraDriverFlowTest.php` — end-to-end through the real plumbing: initiate → row
  keyed on `order_id` → `order_approved` webhook → `Processing` → the reactor fires
  `authorizeOrder()` → `order_authorised` → `RequiresCapture` (**exactly ONE** `PaymentAuthorized`)
  → full/partial capture → void (+ the 409-in-approved `cancel_not_authorised` branch) → partial+full
  refund → the retrieve-confirmed return collapse → bad-JWT 400 → the hostile-`gatewayOptions` guard
  → disclaimed flow fails at boot.
- `tests/Feature/TamaraReconcileTest.php` — the emergent safety net: stuck-Processing → approved
  re-emit / authorised → RequiresCapture / expired → Expired (the new edge); stuck-Created →
  declined/expired.
- `tests/Unit/AuthorizeApprovedOrderTest.php` — the seam reactor: `shouldQueue` gating (false for
  the other four gateways, true for tamara+auto_authorise), the fresh-status/instanceof skips, the
  no-ledger-write property, decline-benign vs transport-rethrow.
- `tests/Unit/Tamara{Config,StatusMapper,JwtVerifier,ErrorMapper,WebhookParser,Installer}Test.php`.

## [2.4.0] — 2026-07-12

**Tabby (BNPL — KSA / UAE / Kuwait) — the package's FOURTH real gateway**, and the
first honest **manual-capture BNPL** driver. Additive and **zero-new-dependency**: the
frozen `GatewayDriver` contract stays **byte-identical**, the §5.4 shared webhook
ingress (`WebhookController`) and `NormalizedEvent` are **untouched**, every existing
driver (Stripe, Paymob, MyFatoorah, Fake) behaves identically, and no composer package
is added (the driver rides `Concerns\SendsHttpRequests`). Posture: `hosted_checkout` →
webhook-landed `RequiresCapture` → explicit `Payments::capture()` on fulfillment →
close-as-void → refund-post-close → a retrieve-confirmed browser return. Every disclaim
is loud (`supports()` honesty + a boot-time `ConfigValidator` failure), never silent.

### Added — Tabby driver

- **`TabbyGateway`** (`extends AbstractGateway implements SupportsReturnConfirmation`)
  built against Tabby's **v2 Checkout API** (single Bearer token; environment is the
  `sk_test_`/`sk_live_` KEY PREFIX, not a flag; region IS the base URL — `api.tabby.ai`
  UAE/KWT vs `api.tabby.sa` KSA). `createCheckoutSession` → `POST /api/v2/checkout` →
  a hosted pay-in-4 redirect (`ActionType::Redirect` to the installments `web_url`);
  `capture` → `POST /captures` **then a required `GET /payments/{id}`** returning the
  **cumulative** captured total (full auto-closes → `Succeeded`; partial stays
  `AUTHORIZED` → `RequiresCapture` same-state); `void` → `POST /close` + retrieve
  (`Canceled` on zero captures, `Succeeded` on partial-then-close); `refund` →
  `POST /refunds` returning the **increment** (the manager accumulates); `retrieve` →
  `GET /api/v2/payments/{id}`.
- **The 200 + `rejected` CLEAN decline** — an ineligible buyer is HTTP `200` with
  `status:"rejected"` (or `created` without `is_available`/`web_url`), NOT an error:
  `createCheckoutSession()` returns a `Failed` `GatewayResponse` (no exception), the row
  lands `Failed`, and the human-readable `rejection_reason` is readable off `raw()`.
- **Static shared-secret header verification** (`TabbyWebhookVerifier`) — Tabby does NOT
  sign webhooks; you choose the header NAME + a random VALUE at registration and Tabby
  echoes them verbatim, so verification is a **constant-time (`hash_equals`) flat
  compare, NOT an HMAC**. An empty configured secret fails **closed**
  (`missing_webhook_secret`, before reading the header bag) — the MyFatoorah/Paymob
  precedent adopted verbatim.
- **RETRIEVE-based browser return (Design A)** — Tabby gives no return-query contract
  and warns "never trust the redirect params," so the driver bakes
  `tabby_ref={reference_id}` onto `merchant_urls` and `parseReturn()` recovers
  `payment.id` from a read-only `PaymentRepository` ledger lookup, then confirms via a
  server-side `GET /payments/{id}`. The return and its webhook synthesize the
  **identical** `EventDedup` id (a fixed sentinel replaces the timestamp axis Tabby does
  not share, plus a cumulative capture/refund discriminator) → one dedupe slot, applied
  at most once. Degrades automatically to webhook-authoritative (Design B) when the ref
  is absent.
- **Single-axis reference model** — the ledger row is keyed on `payment.id` and NEVER
  re-keyed; `alternateReferences` is always `[]`, so the shared ingress
  alternate-reference loop never runs (byte-identical). The session id rides losslessly
  in `raw()`.
- **`TabbyStatusMapper`** — ONE case-folded table (webhook lowercase vs REST UPPERCASE),
  with the overloaded `CLOSED` disambiguated (Σrefunds>0 → `Refunded`, else Σcaptures>0
  → `Succeeded`, else → `Canceled`); the separate `fromCreateSession` eligibility axis;
  fails LOUD (`UnmappedGatewayStatus`) on the unknown. `AUTHORIZED` lands
  `RequiresCapture` (Paymob's precedent for the identical auth-hold condition).
- **`TabbyErrorMapper`** — `409` → `refund_disputed_conflict` (MUST-NOT-retry, status
  wins over any message); refund-before-close needles → `refund_not_closed`; 401/403 →
  config error with a region-pairing hint; other business needles →
  `business_rule_rejected`; the eligibility rejection is NEVER routed here (it is a
  200 body branch).
- **`TabbyConfig`** — the `secret_key`/`merchant_code`/`webhook_secret`(+header)/
  `base_url`/`timeout` credentials plus a **currency allow-list** (a genuinely new
  config axis: `AED/SAR/KWD` default, enforced as a fast-fail `GatewayConfigurationException`
  before any HTTP) and the one-time `tabby.defaults` zero-code block.
- **Derived `reference_id` idempotency** — the frozen `capture`/`refund` signatures carry
  no caller key, so the driver derives a deterministic `gp_{sha256}` per logical op
  (`'full'` amount component keeps a null-amount retry stable); the identical-amount
  partial-op collision is documented.
- **The 3-tier zero-code strategy** — synthesized defaults (Tier 1) + the one-time
  `tabby.defaults` config block (Tier 2, the honest core) + per-charge
  `->withGatewayOptions([...])` (Tier 3, with the documented merge-site ruling +
  protected driver-owned keys). Honestly framed as a slightly weaker "zero per-charge
  code + a one-time block" claim than Stripe/Paymob.
- **`TabbyServiceProvider`** — config-gated auto-registration (registered by
  `PaymentsServiceProvider` ONLY when the `gateways.tabby` block is present, mirroring
  the Stripe/Paymob/MyFatoorah guards exactly).
- **`TabbyInstaller`** (`payments:install --gateway=tabby`) — zero composer requires,
  the five `TABBY_*` env keys, an opt-in `TabbyReturnController` return stub (`--stubs`),
  and setup notes covering the API webhook registration (static header +
  `X-Merchant-Code`), the region base URLs, the test credentials, and the Open-Decision-1
  `merchant_urls` query-preservation sandbox-verify caveat.
- **Config + docs** — a shipped-commented `gateways.tabby` block in `config/payments.php`,
  a README gateway-matrix row + Tabby section, and
  [`docs/gateways/tabby.md`](docs/gateways/tabby.md) (capability/disclaim table, the
  manual-capture lifecycle, the decline path, static-header verify + fail-closed, the
  honest 3-tier zero-code claim, the currency allow-list, error mapping, and Open
  Decisions 1–6 with loud sandbox-verify notes).

### Tests

- `tests/Feature/Conformance/TabbyDriverConformanceTest.php` — the inherited conformance
  kit: the disclaim half (CreateIntent/Authorize throw), both status casings + the three
  CLOSED disambiguations, the single-axis reference round-trip, and the retrieve-based
  return+webhook eventId **collapse** (Assertion 5b, over a faked read-only repository).
- `tests/Feature/TabbyDriverFlowTest.php` — end-to-end through the real plumbing:
  initiate → row keyed on `payment.id` → 200+rejected clean decline → authorized webhook
  → `RequiresCapture` → full/partial capture → void → partial+full refund (+ the 409
  branch) → the retrieve-confirmed return collapse → bad-header 400 → disclaimed flow
  fails at boot.
- `tests/Unit/Tabby{Config,StatusMapper,WebhookVerifier,ErrorMapper,WebhookParser,Installer}Test.php`.

## [2.3.0] — 2026-07-12

**MyFatoorah (Kuwait / GCC / MENA aggregator) — the package's THIRD real gateway**, and
the first realization of the hosted-page-first PSP family. Additive and
**zero-new-dependency**: the frozen `GatewayDriver` contract stays **byte-identical**,
every existing driver (Stripe, Paymob, Fake) behaves identically, and no composer
package is added (the driver rides `Concerns\SendsHttpRequests`). Posture:
smallest-viable-solid driver — `hosted_checkout` + `refund` (full / partial / repeated
partial) + Webhook V2 + a retrieve-confirmed browser return. Every disclaim is loud
(`supports()` honesty + a boot-time `ConfigValidator` failure), never silent.

### Added — MyFatoorah driver

- **`MyFatoorahGateway`** (`extends AbstractGateway implements SupportsReturnConfirmation`)
  built against MyFatoorah's **v2 API** (single Bearer token, no token lifecycle).
  `createCheckoutSession` → `POST /v2/SendPayment` → a hosted-invoice redirect
  (`ActionType::Redirect` to `Data.InvoiceURL`); `refund` (full + partial + repeated
  partial) → `POST /v2/MakeRefund` by `InvoiceId`; `retrieve` → `POST /v2/GetPaymentStatus`.
  A 2xx envelope with `IsSuccess !== true` is routed through the error mapper exactly
  like a non-2xx (the v2 `{IsSuccess, Message, ValidationErrors, Data}` discipline).
- **Event-specific HMAC-SHA256 (base64) Webhook V2 verification** (`MyFatoorahHmac`) —
  each event type signs its OWN ordered `Key=Value,…` field list (`PAYMENT_FIELDS` /
  `REFUND_FIELDS`), `hash_equals` compared; a bad/absent `MyFatoorah-Signature` →
  `WebhookSignatureException` (→ 400). The two payment-event field lists the docs
  publish conflict (**Open Decision 1**): the field order is isolated to a single const,
  locked by a worked-example unit test, and carries a loud "verify against your sandbox
  before production" note in the parser + docs + installer.
- **RETRIEVE-based browser return** — the `CallBackUrl`/`ErrorUrl` redirect is UNSIGNED
  (`?paymentId` only), so `parseReturn()` confirms it with a server-side `GetPaymentStatus`
  (the `SupportsReturnConfirmation` contract's sanctioned "server-side retrieve" integrity
  signal). The return and the webhook for the same transition synthesize the **identical**
  `EventDedup` id (a fixed sentinel replaces the timestamp axis MyFatoorah does not share
  between the two channels) → one dedupe slot, applied at most once.
- **Single-axis reference model** — the ledger row is keyed on the `InvoiceId` and NEVER
  re-keyed (`alternateReferences` is always `[]`), so the ingress stays byte-identical.
- **Two status vocabularies** (`MyFatoorahStatusMapper`) — the webhook vocab
  (`PAID`/`PENDING`, `SUCCESS`/`FAILED`/`CANCELED`) and the REST inquiry vocab
  (`Paid`/`Pending`/`Expired`/`Canceled`, `Succss|Success`/`Failed`/`InProgress`) each
  get their own table; both fail LOUD (`UnmappedGatewayStatus`) on the unrecognized. A
  webhook `AUTHORIZE` throws (the driver disclaims holds).
- **Config, provider, installer, docs** — a shipped-commented `gateways.myfatoorah` block;
  `MyFatoorahConfig` (country-scoped token + per-country `base_url`, sandbox default);
  a config-gated `MyFatoorahServiceProvider` auto-registered by
  `PaymentsServiceProvider::registerGatewayProviders()`; `MyFatoorahInstaller`
  (`payments:install --gateway=myfatoorah`, zero composer requires, opt-in return-controller
  stub); and [`docs/gateways/myfatoorah.md`](docs/gateways/myfatoorah.md).

### Added — shared v2.3 pre-work (additive, reused by later major-unit gateways)

- **`Data\Money::amount()`** + **`Concerns\ConvertsMoney::toMajorUnits()` /
  `majorMoneyPayload()`** — the exact-scale decimal MAJOR-unit STRING (`"12.500"` KWD,
  `"100.00"` USD, `"500"` JPY) a major-unit aggregator wants on the wire. Never a PHP
  float (no binary-float money); brick/money stays the ISO-4217 precision source of truth.

### Changed

- **Paymob child-callback corroboration (hardening #3)** — a genuinely-signed
  refund/void/capture child callback carries an UNSIGNED `parent_transaction`; a tampered
  one could re-point the canonical reference at an unrelated payment row. Now
  `PaymobWebhookParser` hard-rejects a child event with an empty parent or empty signed
  `order_id` (Layer 1, always on), and `PaymobGateway` corroborates the pointer against
  Paymob's own authoritative transaction record fetched by the signed child id (Layer 2)
  on **both** the webhook (`parseWebhook()`) **and** the browser return (`parseReturn()`),
  so a signed child callback replayed as a return cannot bypass it (Layer 2 is skipped with
  a loud warning when `PAYMOB_API_KEY` is unset, per the api-key-optional contract).
  Confined to the Paymob driver — zero shared-ingress touch.
- **Provider docblock correction** — `StripeServiceProvider` / `PaymobServiceProvider`
  now state accurately that they are **auto-registered** by
  `PaymentsServiceProvider::registerGatewayProviders()` (config-gated), not manually wired.

### Fixed / Security (pre-tag certification hardening)

- **MyFatoorah refund-ledger corruption on repeated partials** — the `REFUND_STATUS_CHANGED`
  (Code 2) webhook carries a **per-refund** `Amount.ValueInBaseCurrency`, but the ledger slot
  is **absolute/cumulative** (built for Stripe's cumulative `charge.refunded`). A 2nd+ signed
  partial-refund webhook would therefore overwrite the accumulated `amount_refunded` with a
  single refund's value (e.g. `8.000` → `4.000` KWD) and demote `Refunded` → `PartiallyRefunded`.
  The parser now emits **no** `amountRefunded` on a refund event — it is a status confirmation
  only; the `MakeRefund` API path owns the authoritative cumulative and `retrieve()`/reconcile
  backstops portal-initiated refunds. Covered by a flow-level regression test.
- **Fail-closed on a missing webhook secret (MyFatoorah + Paymob)** — an empty
  `MYFATOORAH_WEBHOOK_SECRET` / Paymob `hmac_secret` makes HMAC forgeable by anyone
  (`hash_hmac` with an empty key needs no secret). `MyFatoorahWebhookParser::fromWebhook()`
  and `PaymobWebhookParser::fromWebhook()`/`fromReturn()` now reject every delivery with
  `missing_webhook_secret` / `missing_hmac_secret` → 400 before touching the body — matching
  the long-standing Stripe `no_webhook_secret_configured` precedent. (MyFatoorah's
  retrieve-based return needs no secret and is unaffected.)

## [2.2.0] — 2026-07-12

**Paymob (Egypt / MENA) — the package's SECOND real gateway.** The proof the
config-driven, gateway-agnostic architecture generalizes beyond Stripe. Additive and
**zero-new-dependency**: the frozen `GatewayDriver` contract is **byte-identical**,
every existing driver (Stripe, Fake) behaves identically, and no composer package is
added (the driver rides `Concerns\SendsHttpRequests`). Posture: smallest-viable-first
driver — solid `hosted_checkout` + `refund`/partial + `capture`/`void` + return
ingress. Every disclaim is loud (`supports()` honesty + a boot-time `ConfigValidator`
failure), never silent.

### Added — Paymob driver

- **`PaymobGateway`** (`extends AbstractGateway implements SupportsReturnConfirmation`)
  built against Paymob's **Unified Intention API v1** (single secret-key call, no
  token lifecycle). `createCheckoutSession` → `POST /v1/intention/` → a self-built
  Unified Checkout redirect (`ActionType::Redirect`); `capture` / `void` / `refund`
  (full + partial) by transaction id; `retrieve` via the legacy Bearer auth-token
  (by-txn-id → by-order-id 404 fallback, parent-transaction follow).
- **HMAC-SHA512 callback verification** (`PaymobHmac`) — the exact documented 20-value
  concatenation, two key maps (nested POST webhook / flat GET return), `hash_equals`
  comparison; a bad or absent `hmac` → `WebhookSignatureException` (→ 400).
- **The reference round-trip model** — the row is keyed on the Paymob **order id** at
  initiation; the callback's canonical reference is the **transaction id**. Confirmed
  via the one sanctioned core evolution: `NormalizedEvent` grew a trailing,
  default-`[]` `$alternateReferences`, and `WebhookController::ingest()` a guarded
  fallback loop that re-keys the row order-id → txn-id on first confirmation (the same
  mechanism that upgrades a Stripe `cs_` row to its `pi_`). Every existing driver emits
  `[]` → the branch never runs → **byte-identical ingress**.
- **Both confirmation channels collapse onto one dedupe slot** — the browser return
  (`parseReturn`) and the server webhook (`parseWebhook`) for the same transaction
  synthesize the identical `EventDedup` id, so the payment is applied at most once.
- **Config, installer, docs** — a shipped-commented `gateways.paymob` block;
  `PaymobInstaller` (registered in `payments:install`, `--gateway=paymob`, zero SDK,
  the six `PAYMOB_*` keys, an opt-in return-forwarding controller stub, dashboard
  setup notes incl. the four region base URLs); `docs/gateways/paymob.md`.
- **Honest capability table** — `HostedCheckout` / `Capture` / `PartialCapture` /
  `Void` / `Refund` / `PartialRefund` / `ThreeDSecure` / `Webhooks` are true;
  `CreateIntent`, `Authorize`, saved-card/off-session, `RefundManagement`, connect and
  money-movement are disclaimed (a flow requiring one fails at `ConfigValidator` boot).
- **Conformance + feature coverage** — `PaymobDriverConformanceTest` (the
  alternates-aware reference round-trip for BOTH channels + the return/webhook eventId
  collapse via `returnFixtures()` + the disclaim half of the capability-honesty check,
  a first) and an end-to-end flow test through the real facade → flow → controller.

### Changed — additive core seam (default-preserving)

- `Data\NormalizedEvent` — trailing `public array $alternateReferences = []` (the
  class's own sanctioned "append trailing default-valued parameter" evolution).
- `Webhooks\WebhookController::ingest()` — one guarded alternate-reference fallback
  loop after the primary/`sessionReference` miss, before the 202-no-consume gate; runs
  only when alternates are non-empty (Stripe path byte-identical).
- `Testing\DriverConformanceTest` — Assertion 5 is alternates-aware and a new optional
  `returnFixtures()` + return/webhook collapse assertion (defaults preserve every
  existing subclass).

## [2.1.0] — 2026-07-11

Completeness + **zero-code Stripe DX**. A Fable-led discovery → triage → build → judge-QA loop
closed two acceptance bars: **(1) 100% complete** — zero open correctness/money-safety defects,
complete opt-in schemas, docs match code; **(2) zero-code Stripe** — every flow and every option
reachable with only config + facade calls (no application code). All changes are additive /
opt-in; the frozen `GatewayDriver` contract and the Stripe primitives are **byte-identical** to
v2.0.0. Six adversarial integrator scenarios pass; the gate is **701 passed / 5 intentional skips
/ 0 failed**, Larastan L8 clean, Pint clean.

### Added — zero-code DX

- **`gateway_options` passthrough** — the long-tail Stripe escape hatch is now reachable without
  a custom flow strategy. Per-flow config `params.gateway_options` (array) **and**
  `PendingPaymentBuilder::withGatewayOptions([...])` (builder wins on conflict) merge into the
  PaymentIntent / Checkout payload. Base money fields (`amount`, `metadata`, …) are never
  overridable — a bounded escape hatch, not an option-by-option DSL. Whitelisted in
  `UnknownFlowParamKeysRule`.
- **Opt-in browser checkout kit** — `php artisan payments:install --gateway=stripe --stubs`
  publishes a checkout controller + route stub (**server-authoritative amount**; never an
  always-on charge route) plus a `stripe-confirm.js` 3DS adapter binding
  `confirmCardPayment` / `confirmCardSetup` to the confirm-kit events.
- **Installer surfaces `STRIPE_CONNECT_WEBHOOK_SECRET`** and the `/connect` endpoint when the
  `connected_accounts` module is installed.
- **`config('payments.disputes.evidence_reminder_hours')`** (default `24`) — the last hardcoded
  lifecycle window is now config-driven.
- **`hold_for` flow param is now live** — `book_pay_later` / the bookings preset derive
  `expires_at` from the configured `hold_for` interval, so **auto-void works config-only**
  (`->expiresIn()` still overrides).
- A canonical **"Zero-code Stripe in 5 minutes"** guide.

### Fixed — correctness & money-safety

- **Deterministic idempotency keys** on the four Connect money-movement primitives
  (`createTransfer` / `reverseTransfer` / `createPayout` / `refundApplicationFee`), mirroring the
  `cap:` / `void:` / `refund:` precedent — a transport-level retry no longer double-moves money.
- **Refund-cancel ledger race** — `RefundManager::cancel()` recomputes the reversal gate from the
  **fresh persisted refund status under a row lock**, so a cancel racing a
  `refund.updated(canceled)` webhook decrements `amount_refunded` exactly once (no corruption of
  an unrelated refund). Plus a forward-ledger replay guard keyed off the row-first
  `idempotency_key`.
- **`payment_disputes` gains `reason` + `raw`** (guarded additive migration) — the chargeback
  reason is now storable/recoverable, and the lossless-`raw` backstop is restored.
- **`transfers` module publish tag restored** — the `vendor:publish` loop is driven from
  `SchemaFeatures::MODULE_TABLES` (single source of truth), fixing the missing
  `payments-transfers-migrations` tag.
- **`sca` flow param wired** to `payment_method_options.card.request_three_d_secure` (was
  declared but inert).
- **Real `StripeWebhookParser` / `StripeStatusMapper` coverage** for `transfer.*` / `customer.*` /
  `payment_method.*` events + a money-movement conformance hook — a parser regression can no
  longer silently `200`-ignore those webhooks against a green suite.

### Docs

- README truth pass: the "Deferred" roadmap no longer lists shipped vault/marketplace features;
  the events reference lists every shipped v2 event; the module count is corrected to **12**;
  stale preset comments removed.

## [2.0.0] — 2026-07-11

v2.0.0 completes the Stripe surface in additive waves on the frozen v1 core.
**Wave 1 — Refunds complete. Wave 2 — Customers + vault writeback + `save_card` complete.
Wave 3 — Connect accounts + ingress complete. Wave 4 — Connect charge models complete.
Wave 5 — Money movement (transfers / payouts / application-fee refunds) + the
refund-on-connect matrix complete.**

### Added — Wave 5 (Money movement + refund-on-connect)

- **`Payments::connect()` money-movement ops** (each returns a final `Data` DTO /
  `Collection`; writes route through a **sole-writer** service so the API path and the
  `/connect` webhook path converge on identical rows + after-commit events):
  - **Transfers** — `->transfer(TransferRequest)` / `->reverseTransfer($tr, ?Money)` /
    `->retrieveTransfer($tr)` / `->listTransfers(TransferQuery)` (local-first). Sole
    writer `Services\TransferSync` (`payment_transfers`); `TransferCreated` on insert,
    **`TransferReversed` carrying the per-transition DELTA** on each genuine reversal
    increase.
  - **Connected payouts** — `->createPayout($acct, Money)` / `->listPayouts($acct, …)` /
    `->retrievePayout($acct, $po)`. Sole writer `Services\PayoutSync` (`payment_payouts`),
    stamping `connected_account_id`; `PayoutReceived` on insert.
  - **Application-fee refunds** — `->refundApplicationFee($feeRef, ?Money)`. Edge 2 is
    the **single owner** of `payment_fees.refunded_amount` + the `ApplicationFeeRefunded`
    event.
- **`Contracts\SupportsTransfers` + `Contracts\SupportsPayouts`** optional side-interfaces;
  **`Enums\Capability` appends `Transfers` + `Payouts`** (append-only). New DTOs
  `Data\{TransferRequest, Transfer, TransferQuery, Payout, PayoutQuery, ApplicationFeeQuery,
  ApplicationFeeRefund}`; events `TransferCreated` / `TransferReversed` /
  `ApplicationFeeRefunded`. New opt-in **`transfers`** module (`payment_transfers`) +
  guarded ALTERs `payment_fees.refunded_amount` and `payment_payouts.connected_account_id`.
- **The refund-on-connect matrix** (`RefundManager::resolveRefundOnConnect`, ONE
  AUTHORITY) — deterministically derives the ratified refund params from the charge model:
  - **Direct** (`connected_account_id` set / `->onConnectedAccount()`): `stripe_account`
    header + `refund_application_fee` (default `true`), no `reverse_transfer`.
  - **Destination** (`->reverseTransfer()`): `reverse_transfer=true` +
    `refund_application_fee` (default `true`) on the **platform**, **no** header.
  - **Separate / plain platform**: a plain refund (no header, no `reverse_transfer`,
    `refund_application_fee` default `false`); the separate transfer is clawed back with
    `Payments::connect()->reverseTransfer()`, **never** a refund param.
  `fr_` / `trr_` are stored as **1:1 attributes** on the `payment_refunds` row (not
  mirrored into fees/transfers — no double-bookkeeping).
- **`RefundBuilder::refundApplicationFee()` is TRI-STATE** (`?bool`): **unset** lets the
  matrix apply its default; an **explicit `false` is respected on every row** (keeping the
  platform fee on a customer-fault refund is a legitimate policy and Stripe's own default),
  so the matrix never silently overrides it. `refundApplicationFeeValue(): ?bool`.

### Fixed — Wave 5

- **Monotonic `amount_reversed` floor (R-REVERSE).** `TransferSync` now treats the stored
  `amount_reversed` as a **high-water mark**: an out-of-order `transfer.updated` (a stale
  redelivery carrying a lower total) can no longer regress the stored reversal total, flip a
  fully-`reversed` row back to `partially_reversed`, or fire a spurious `TransferReversed`.
  The persisted status and the reversal delta are both derived from the floored value. On a
  partial table lacking the `amount_reversed` column the reversal event is **skipped** rather
  than fired with a double-counting cumulative.
- **Empty-account money-safety guard (R-PAYOUT-GUARD).** `createPayout()` / `listPayouts()` /
  `retrievePayout()` reject an empty (or whitespace) account reference with
  `InvalidArgumentException` at the manager boundary — an empty ref would otherwise fall
  through the header emission and silently run on the **platform** balance (a wrong-bank-account
  payout). `transfer()` likewise rejects an empty `destinationAccount`.

### Docs — Wave 5

- **New** [`docs/connect/refunds-on-connect.md`](docs/connect/refunds-on-connect.md) — the
  single-authority refund matrix (merchant-of-record, where the `pi_` lives, exact params per
  model, the `fr_`/`trr_` 1:1 note, the `reverseTransfer()`-is-not-a-refund-param rule, the
  destination-refund `->reverseTransfer()` requirement, the tri-state default).
- **New** [`docs/connect/money-movement.md`](docs/connect/money-movement.md) — transfers /
  payouts / application-fee refunds, the empty-account guard, and the `createPayout` retry
  hazard (no idempotency key in v2.0.0; optional caller key in v2.1).
- Updated `docs/refunds.md` (live Connect verbs + tri-state),
  `docs/recipes/marketplace-destination-charges.md` (teach first-class
  `->directTo()`/`->onBehalfOf()`/`connect()->transfer()` instead of the `gatewayOptions`
  escape hatch), and `docs/known-limitations.md` (first-class marketplace / split payments
  **CLOSED** for Stripe).

### Known limitation — Wave 5 (accepted)

- **`createPayout()` sends no idempotency key in v2.0.0.** A client-side retry of an
  unobserved response can create a second payout; reconcile via `listPayouts()` /
  `retrievePayout()` before retrying. An optional caller-supplied key is planned for v2.1.

### Added — Wave 4 (Connect charge models)

- **Three charge-model builder verbs** on the fluent `PendingPaymentBuilder`, composing
  onto the existing flows (`pay_now` / `book_pay_later` / `pay_link`) with **no new flow
  classes** and **no new driver interface method**:
  - **`->directTo($acct, Money $fee)`** — a **direct** charge: the `PaymentIntent` is
    created **ON** the connected account (`application_fee_amount` + the `Stripe-Account`
    header; the seller is merchant-of-record).
  - **`->onBehalfOf($acct, Money $transferTo, ?Money $fee = null)`** — a **destination**
    charge: the `pi_` lives on the **platform** (`transfer_data[destination]` (+ optional
    `amount`) + `on_behalf_of` + `application_fee_amount`); **no header**.
  - **`->transferGroup($group)`** — tags a normal platform charge with a `transfer_group`
    for **separate charges + transfers** (the transfer op itself is Wave 5).
- **`Data\ConnectContext`** (final readonly) threaded via a **trailing-nullable
  `FlowContext.$connect`** into the **FROZEN** `createIntent()` / `authorize()` primitives:
  the connect params ride **only** inside the `$ctx->connect !== null` branch, so the
  **no-connect path is byte-identical** (params + idempotency key). **`Enums\ChargeModel`**
  `{Direct, Destination, SeparateTransfer}`.
- **`Enums\Capability` appends `DirectCharge` + `DestinationCharge`** (boot-time metadata
  gates; append-only).
- **`payments.connected_account_id` core column** — a `Schema::hasColumn`-**guarded**
  add-column migration **inside** the `connected_accounts` module (settle_attempts
  precedent; never touches the frozen base migration, inert until published). A **direct**
  charge persists the `acct_` it was created against so capture / void / refund / retrieve /
  reconcile replay the `Stripe-Account` header; **destination/separate** charges leave it
  `null` (the `pi_` is on the platform). `Contracts\PaymentRecord::connectedAccountId(): ?string`
  (hasColumn-guarded accessor).
- **`GatewayManager::effectiveIdempotencyKey` trailing-nullable `?string $connectedAccountId`**
  — a **length-prefixed** acct segment appended **after** the tenant segment
  (`…|a<len>:<acct>`) for **direct** charges, so two sellers' same-tenant, same-underlying-key
  charges never share a global `idempotency_key`. The no-connect call is byte-identical.
  The `Stripe-Account` header **always rides the platform API key** (a header, never a
  swapped secret).
- **Direct-charge refund on Connect** rides the enriched `Payments::refunds()` surface,
  which reads the persisted `connected_account_id` and sends the refund **with** the
  `Stripe-Account` header. The frozen `refund()` primitive's **no-connect path stays
  byte-identical**; on a direct-charge follow-up it now replays the header via the Wave-4.1
  one-shot scope (below).
- **Boot-time connect capability check** — `ConfigValidator` fails **on deploy** when a
  flow carries a `connect` block but the resolved driver disclaims the matching
  `Capability` (`DirectCharge` / `DestinationCharge`). Config carries no charge-model logic.
- **Direct-charge webhook scoping (§5.4 preserved).** A direct-charge `payment_intent.*` /
  `charge.*` event on the `/connect` route flows through the **unchanged**
  `findByReference(pi_)` pipeline (`pi_` is globally unique); the matched row's
  `connected_account_id` supplies the header for follow-ups. No transitioner change.
- **Wave-3 followups folded in:** `parseConnect()` now **200-ignores** noise `account.*`
  subtypes (only `account.updated` / `account.application.deauthorized` are normalized);
  `Contracts\SupportsConnectedAccounts::parseConnectWebhook` docblock corrected (verification
  failure **throws** `WebhookSignatureException`, null only for irrelevant events); docs note
  that `listAccounts()` includes deauthorized rows (use `->active()`) and that concurrent
  distinct deliveries serialize on the `lockForUpdate` before-snapshot.
- **Test kit:** `Testing\FakeGatewayDriver` honors `FlowContext.$connect` (records the
  threaded `ConnectContext` + echoes the connect params/header into `raw`).
- **Docs:** [`docs/connect/choosing-a-charge-model.md`](docs/connect/choosing-a-charge-model.md).

### Added — Wave 4.1 (Connect direct-charge follow-up header replay)

- **`Contracts\SupportsConnectedAccountScoping`** — a NEW OPTIONAL driver side-interface
  (`instanceof`-gated exactly like `SupportsRefundManagement` / `SupportsConnectedAccounts`;
  the **frozen `GatewayDriver` contract stays byte-identical**). Its single
  `forConnectedAccount(?string $connectedAccountId): void` arms a **ONE-SHOT, transient**
  connected-account scope the **next** `capture` / `void` / `refund` / `retrieve` **consumes
  then clears** — so a DIRECT-charge follow-up replays the `Stripe-Account` header (on the
  **platform** api key) to reach the `pi_` that lives ON the connected account. This makes the
  Wave-4 "capture / void / refund / retrieve / reconcile replay the header" claim **live** (a
  direct-charge `book_pay_later` HOLD is now capturable/voidable, a direct row reconciles, and
  SCA status polling resolves — none of which worked pre-4.1).
  - `StripeGateway` implements it: the acct rides as the header AND the deterministic
    `cap:` / `void:` / `refund:` idempotency keys gain an acct dimension **only when scoped**;
    the **no-connect keys stay byte-identical**. The scope resets in a `finally`, so an
    exception can never strand stale scope.
  - `PaymentManager::operateOn` (capture/void/refund) and the two `retrieve()` call sites —
    `Jobs\ReconcilePendingPayments` and `Http\Controllers\PaymentStatusController` — arm the
    scope **unconditionally (including `null`)** from the row's `connectedAccountId()` before
    the op, so a cached/singleton driver can never leak a prior charge's scope.
  - `Testing\FakeGatewayDriver` implements it (records the consumed scope); the published
    `Testing\DriverConformanceTest` gains a guarded **one-shot-semantics** assertion.
- **Runtime connect capability guard** — `PaymentManager` now also checks the matching
  `Capability` (`Direct → DirectCharge`, `Destination → DestinationCharge`) at **charge
  execution** (not just the boot-time `ConfigValidator`), closing the console/queue-boot and
  runtime-verb bypasses. `SeparateTransfer` needs no new capability in Wave 4 (tag-only).
- **NIT:** `transfer_group` is **no longer forwarded on a DIRECT charge** (the `pi_` is on the
  connected account; the platform never creates a transfer to group there) — it is kept only
  on the platform-side (`Destination` / `SeparateTransfer`) branches.

### Added — Wave 3 (Connect connected accounts + ingress)

- **`Payments::connect()` sub-manager** — a first-class Stripe Connect **account**
  surface: `createAccount`/`retrieveAccount`/`updateAccount`/`deleteAccount`/
  `rejectAccount`/`listAccounts`, `onboardingLink`/`loginLink` (single-use, short-lived,
  **never persisted**), and `syncAccount`. `listAccounts` is **local-first** (a
  `Collection`) when the module is on; account ops return `Data\ConnectedAccount`.
  `rejectAccount` **validates the reason at the manager layer** against
  `{fraud, terms_of_service, other}`. **Platform-key** in this wave (no `Stripe-Account`
  header — account CRUD is platform-scoped).
- **`Contracts\SupportsConnectedAccounts`** OPTIONAL driver side-interface
  (`instanceof`-gated like `SupportsRefundManagement` / `ManagesCustomers`;
  `Capability::ConnectedAccounts`). DTOs `Data\{ConnectAccountRequest,ConnectAccountUpdate,
  ConnectAccountQuery,AccountLinkRequest,AccountLink,ConnectedAccount}` and enums
  `Enums\{AccountType,AccountLinkType}`.
- **`Services\ConnectedAccountSync`** sole-writer of `payment_connected_accounts`
  (RefundSync atomic-upsert idiom), converging the API and webhook paths idempotently.
  After-commit events: `ConnectedAccountCreated/Updated/Restricted/Deauthorized` and
  **`ConnectedAccountReady` — fires EXACTLY ONCE** on the `charges_enabled && payouts_enabled`
  `false→true` flip (derived from a before/after compare inside the upsert; **no marker
  column**; redelivery-safe).
- **The `/connect` webhook ingress** — `POST {prefix}/{gateway}/connect`, verified against
  the **SEPARATE** `gateways.stripe.connect.webhook_secret` via
  `driver->parseConnectWebhook()`, then **reusing `ingest()` verbatim** (the full SPEC §5.4
  pipeline). `account.updated` / `account.application.deauthorized` are a claim-first
  **side branch** to `ConnectedAccountSync` (never `findByReference`, never the transitioner).
  The route registers **only when the connect secret is non-empty** (no dead route).
- **Acct-prefixed dedupe (ZERO core migration).** The stored `event_id` is composed as
  `"$acct:$evt"` for a connect-stream event and the raw `$evt` for platform events
  (byte-identical), so the same `evt_` id under two connected accounts never collides while
  the `(gateway, event_id)` unique still holds.
- **`Concerns\HasConnectedAccount`** owner trait (`asConnectedAccount` /
  `createConnectedAccount` / `connectedAccountReference`) — returns `null` when the module is off.
- **`Models\PaymentConnectedAccount`** (`connected_accounts` module; `payments:install
  --with=connected_accounts`). Per the Wave-2 R1 lesson: **no** `SoftDeletes` / global read
  scope — `deauthorized_at` is a plain nullable column read via per-query `hasColumn`-guarded
  accessors, so a partial table degrades rather than fatals.
- **`payments:backfill-connected-accounts`** (retro-upsert from retained `account.*` payloads;
  mirrors `payments:backfill-refunds`) and the **`connect_webhook_secret`** `payments:doctor`
  rule (warns when the module is on but the connect secret is empty).
- **`NormalizedEvent` trailing-nullable growth** — `?string $connectedAccountId = null`
  (a ratified frozen-signature ADDENDUM; every existing construction is behaviour-identical).
- **Test kit:** `Testing\FakeGatewayDriver` implements `SupportsConnectedAccounts` +
  `parseConnectWebhook`; `Testing\DriverConformanceTest` gains a `ConnectedAccounts`
  capability-honesty probe and a `parseConnectWebhook` round-trip assertion (`connectedAccountId`
  lifted from the top-level `account`).
- **Config (additive):** `gateways.stripe.connect.webhook_secret`
  (`STRIPE_CONNECT_WEBHOOK_SECRET`, default null) + `schema.connected_accounts`
  (`PAYMENTS_SCHEMA_CONNECTED_ACCOUNTS`, default false).
- **Not in this wave** (deferred): the `payments.connected_account_id` core column and
  charge-model routing (`->directTo()`/`->onBehalfOf()`/`->transferGroup()`) are Wave 4;
  transfers / payouts / application-fee refunds are Wave 5.

### Added — Wave 2 (Customers, vault writeback, `save_card`)

- **`Payments::customers()` sub-manager** — a first-class customer surface + a
  payment-method vault: `create`/`retrieve`/`update`/`delete`/`all`/`search`/
  `forOwner`/`createOrGet`/`attach`/`detach`/`paymentMethods`/`setDefault`/`saveCard`.
  Every list/search/methods op returns an `Illuminate\Support\Collection` (never the
  driver array shape). Opt-in via the `customers` / `vault` schema modules;
  **platform-only** in v2.0.0 (a connected-account context is rejected — deferred to v2.1).
- **`Contracts\ManagesCustomers` + `Contracts\SupportsSetupIntents`** optional driver
  side-interfaces (instanceof-gated like `SupportsRefundManagement`); DTOs
  `Data\{CustomerProfile,CustomerResult,PaymentMethodResult,Address,CustomerContext}`;
  `Capability::ManageCustomers` + `Capability::SetupIntent`.
- **`save_card` flow (`Flows\SaveCardFlow`)** — SetupIntent-based card tokenization
  with **zero money movement**: a `$0`, `flow='save_card'`, `seti_`-keyed row that
  traverses only pre-existing state-machine edges (NOT a MAJOR flag). Fires the
  distinct **`Events\CardSaved`** (not `PaymentSucceeded`) on success.
- **Vault card-detail writeback — closes the 1.0 `vault` caveat #2.** `Services\VaultSync`
  populates `brand`/`last4`/`exp_month`/`exp_year`/`fingerprint`/`type` from a
  `PaymentMethodResult` across the attach op, the `payment_method.*` webhook, and the
  enriched save path; `is_default` is one-per-customer (clear-others-then-set).
- **`Services\CustomerSync` / `Services\VaultSync`** sole-writers of `payment_customers`
  / `payment_methods` (RefundSync atomic-upsert idiom), converging the API and webhook
  paths idempotently. Events: `CustomerCreated/Updated/Deleted`,
  `PaymentMethodAttached/Detached/Updated`, `CardSaved` — all after-commit.
- **`Concerns\HasGatewayCustomer`** owner trait (`asGatewayCustomer` /
  `createOrGetGatewayCustomer` / `gatewayCustomerId`), race-safe via
  `createOrGet`'s gateway-segmented idempotency key + an owner-unique index.
- **`customer.*` / `payment_method.*` webhook side branch** (payout-class precedent):
  claim-first dedupe, routes to `CustomerSync`/`VaultSync`, never touches the
  transitioner. `setup_intent.*` is **mainline** (`findByReference(seti_)`).
- **`add_customer_management_columns` migration** — additive `name`, `phone`,
  `default_payment_method`, `softDeletes`, and a `unique(gateway, owner_type,
  owner_id, tenant_id)` createOrGet race guard; every read `Schema::hasColumn`-guarded.
  `payment_methods` ships **zero DDL** (columns already existed in v1).
- **`isPaid()` / `totalPaid()` exclude `flow='save_card'` rows** — a $0 save-card row
  never reads as paid (additive-safe; v1 installs have no such rows).
- **`confirm.js` `data-mode="setup"` branch** — confirms a `seti_` secret with
  `stripe.confirmCardSetup` (a distinct `payments:requires-setup` event), not
  `confirmCardPayment`.
- Docs: `docs/customers.md`, `docs/save-card.md`; known-limitations caveat #2 marked closed.
- **Opt-in `config('payments.customers.auto_resolve')`** (default `false`) — when on, a
  flow builder whose `->for($owner)` subject uses `Concerns\HasGatewayCustomer` and
  already has a gateway customer has that `cus_` threaded into the charge
  (`FlowContext->customer` + the ledger row's `customer_reference`) when no explicit
  `->customer()` was set. Default-false is byte-identical to before.

### Fixed — Wave 2 audit follow-ups

- **`PaymentCustomer` soft-delete no longer fatals an un-ALTERed table.** The read
  filter is now applied by a **column-guarded per-query scope** (`Support\ColumnGuardedSoftDeletingScope`)
  instead of the unconditional `SoftDeletingScope`, so a v1 `payment_customers` table
  without the Wave-2 `deleted_at` column **degrades** (unfiltered read) rather than
  fataling every read; a migrated table still hides trashed rows.
- **`setup_intent.created` is now ignored** (maps to `null` → 200-ignored, like
  `payment_intent.created`) so it can no longer bump a `save_card` row `Created →
  Processing` and strand a later `setup_intent.requires_action`.
- **`VaultSync::setDefault`** no longer clears `is_default` across unrelated
  customer-less (orphan) vault rows when the target row's `payment_customer_id` is null.
- **`isPaymentPending()`** now evaluates the latest **non-`save_card`** row (mirroring
  `isPaid()`), so a non-terminal $0 save-card row no longer reads as a pending payment.
- **`customers()->create($profile, $owner)`** pre-checks an existing owner mirror and
  throws `Exceptions\CustomerException` **before** the gateway call, so a duplicate
  create can no longer orphan a second `cus_`.
- **`Concerns\HasGatewayCustomer`** reads degrade to `null` when the customers module
  is off (no missing-table error).

### ⚠️ BREAKING

- **State-machine refund-reversal edges.** `PaymentStatus::Refunded` is no longer
  strictly terminal: three edges are added — `partially_refunded → succeeded`,
  `refunded → partially_refunded`, `refunded → succeeded`. They are traversed
  **only** by the refund reversal recompute (when a refund fails or is canceled
  and the `refunds` module is on), never by a driver-mapped status. Code that
  asserted `PaymentStatus::Refunded->isTerminal()` or relied on `refunded` having
  no outgoing transitions must update. All other v1 behavior is unchanged; installs
  that never fail/cancel a refund see no difference.

### Added — Wave 1 (Refunds)

- **`Payments::refunds()` sub-manager** — the complete refund lifecycle behind a
  fluent `RefundBuilder`: `of($uuid)->amount()/fullAmount()/reason()/byCharge()/
  refundApplicationFee()/reverseTransfer()/onConnectedAccount()/metadata()/
  idempotencyKey()/execute()`, plus `list($uuid)`, `retrieve($re)`, `cancel($re)`.
- **Row-first `uuid7` idempotency** — a `payment_refunds` row is persisted before
  the gateway call; a retry reuses the key, a second intended refund mints a new
  one. Closes the v1 same-amount-partial limitation for this surface (the legacy
  `Payments::refund()` primitive keeps its documented deterministic-key behavior).
- **`Contracts\SupportsRefundManagement`** optional side-interface
  (`createRefund`/`retrieveRefund`/`cancelRefund`/`listRefunds`), instanceof-gated
  like `SupportsReturnConfirmation`; DTOs `Data\{RefundRequest,RefundDetail,
  RefundQuery}`; enums `Enums\{RefundReason,RefundStatus}` (with
  `countsAgainstCharge()`); `Capability::RefundManagement` + `Capability::CancelRefund`.
- **`list()` always returns `Collection<Data\RefundDetail>`** — local-first from
  `payment_refunds` when the module is on (zero gateway calls), from the gateway's
  `listRefunds()` when off.
- **Tightened `cancel()`** — only a `requires_action` refund is cancelable; any
  other status raises `Exceptions\RefundException` rather than forwarding a call
  the gateway would reject.
- **`payment_refunds` additive migration** — nullable `idempotency_key` (unique),
  `charge_reference`, `failure_reason`, `canceled_at`, `application_fee_refund`
  (`fr_`), `transfer_reversal` (`trr_`), `connected_account_id` (dormant until the
  Connect edge); `gateway_reference` relaxed to nullable for the row-first pending
  row. Identity `(gateway, gateway_reference)` unchanged; every read
  `Schema::hasColumn`-guarded.
- **Refund-lifecycle webhooks** — `refund.created` / `refund.updated` /
  `refund.failed` **plus `charge.refund.updated`** consumed via a claimed-slot
  side branch to `Services\RefundSync::syncLifecycle` (never the transitioner;
  still HTTP 200). `charge.refund.updated` **moved off the main transitioner
  ledger path onto this side branch** this wave; `charge.refunded` remains the
  sole ledger-**up** authority.
- **Events** `RefundSucceeded`, `RefundFailed`, `RefundCanceled` (after-commit);
  `RefundCreated` unchanged; no generic `RefundUpdated`.
- **Docs** — `docs/refunds.md`, a rewritten README refunds section, and the
  known-limitations same-amount entry rescoped to the legacy primitive.

### Degrade path

- `Payments::refunds()->…->execute()` transparently falls back to the frozen
  `Payments::refund()` primitive when the driver lacks `SupportsRefundManagement`.
  `Data\RefundResult` and the legacy `refund()` / `StripeGateway::refund()` are
  byte-identical.

## [1.0.0] — Unreleased

The first stable release: a complete configuration-driven, multi-gateway
payment orchestration platform for Laravel, with Stripe as gateway #1 — the
fluent builder, five reference flows, an opt-in universal data model, business
presets, model traits, a frontend confirm kit, a full diagnostics/scaffolding
CLI, and a first-class testing fake, all backed by a comprehensive test suite.

### Added

#### Public API

- `Payments` facade (and singular `Payment` alias) as the entrypoint:
  `flow()`, `charge()`, `forSubject()`, `find()`, `gateway()`, `extend()`,
  `registerFlow()`, `fake()`.
- Fluent `PendingPaymentBuilder` (`charge` / `hold` / `deposit` / `balance`,
  `expiresIn`, `settleBalanceAfter`, `for`, `customer`, `paymentMethod`,
  `currency`, `idempotencyKey`, `metadata`, `returnUrl` / `cancelUrl`, `via`,
  `recurEvery`, `withLineItems`, the `on*` sugar, `execute`) returning a
  `PendingPayment` result object.
- Manager operations: `capture()`, `void()`, `refund()`, `settleBalance()`,
  `chargeSubscription()`.

#### Flows (Stripe)

- `pay_now` (`payment_intent`) — charge now; `automatic` vs `manual`/`webhook`/
  `poll` confirmation.
- `book_pay_later` (`authorize_capture`) — authorize a hold; capture via
  `Payments::capture()` or auto-void via `ExpireHeldPayments`.
- `deposit_balance` (`deposit_balance`) — charge a deposit and save the PM
  off-session; settle the balance via `Payments::settleBalance()` or
  `SettleDueBalances`, with a linked `Failed` child row on a hard decline and
  an opt-in settlement retry ceiling.
- `hosted_checkout` (`hosted_checkout`, shipped as the `pay_link` flow) —
  redirect to a gateway-hosted page (Stripe Checkout / pay-by-link);
  `checkout.session.completed` → `Processing`, `payment_intent.succeeded` →
  `Succeeded`, `checkout.session.expired` → `Expired`.
- `subscription` (`recurring`) — the first off-session-saving charge of a
  recurring subscription; renewals are a manager operation
  (`chargeSubscription()`), not a flow re-run.

#### Core engine

- `GatewayDriver` primitives contract (`createIntent`, `createCheckoutSession`,
  `authorize`, `capture`, `void`, `refund`, `retrieve`, `parseWebhook`,
  `supports`), plus `Gateways\AbstractGateway` — a base that throws
  `UnsupportedCapability` for any primitive a driver doesn't implement, mixing
  in HTTP/retry, money-conversion and idempotency-forwarding plumbing.
- `PaymentFlow` strategy contract (+ optional `DescribesParams` for
  introspectable param schemas, surfaced by `payments:flows`); flows compose
  primitives.
- One canonical `PaymentStatus` enum (`Succeeded` non-terminal) plus a
  `PaymentStateMachine` whose transition table covers every case, and a
  `PaymentTransitioner` that writes status + amount ledger and emits domain events
  after commit.
- `Money` value object wrapping `brick/money` (3-decimal KWD/BHD/OMR, zero-decimal
  JPY correctness; no hand-rolled exponent tables).
- Owned `payments` ledger (amount ledger + additive nullable flow columns +
  self-referencing `parent_id`) behind a swappable `PaymentRepository`, and a
  `payment_webhook_events` dedupe table (unique `(gateway, event_id)`).
- DB-unique idempotency (single-column unique on `idempotency_key`, tenant-
  namespaced by the manager) with per-attempt and deterministic
  (`sub:<uuid>:p<period>:r<retry>`) keys for off-session retries and renewals.
- `Models\Payment` query scopes: `nonTerminal`, `stuck`, `expiringSoon`,
  `dueForSettlement`, `forSubject`, `failedChildrenOf` — the same definitions
  `payments:doctor` and the scheduled jobs use internally.
- An opt-in settlement retry ceiling (`config('payments.settlement.*')`)
  bounding off-session retries for deposit balances and subscription dunning,
  firing `PaymentBalanceSettlementExhausted` on exhaustion.

#### Stripe driver

- `StripeGateway` implementing every primitive, with a pinned API version and an
  SDK-missing guard (`GatewaySdkMissing` carrying the exact composer line).
- Exhaustive `StripeStatusMapper` / `StripeErrorMapper` (unknown status →
  `UnmappedGatewayStatus`, never a silent default) and `StripeWebhookParser`
  (signature + tolerance verification, `pi_...` reference normalization).

#### Webhooks & return-URL ingress

- Single ingress route `POST /payments/webhook/{gateway}`, registered only when
  `webhooks.enabled`. Verify → dedupe → advance → commit → emit: `400` on bad
  signature, `202` (no dedupe consumption) on webhook-before-initiate, `200`
  duplicate, stale/out-of-order no-op, dedupe slot consumed only on an applied
  transition.
- Opt-in `GET {prefix}/{gateway}/return` (`webhooks.return_url_enabled`) for
  redirect-first gateways, running the same verify → dedupe → advance →
  commit → emit pipeline through `WebhookController::return()`. `404` for a
  driver not implementing `Contracts\SupportsReturnConfirmation`.

#### Scheduling

- `ExpireHeldPayments`, `SettleDueBalances`, `ReconcilePendingPayments` (the
  poll safety net that heals the `202` race and drives confirmation when
  webhooks are disabled), `SettleDueSubscriptions` (recurring renewals + the
  dunning ladder), and `RemindDisputeEvidence` (evidence-deadline reminders).
- Optional auto-registration via `config('payments.schedule.auto_register')` +
  `Support\ScheduleRegistrar`, with a shared queue/connection and per-job cron
  overrides; the subscription and dispute-reminder sweeps only auto-register
  when their respective schema module is enabled.

#### Events

- Lifecycle: `PaymentInitiated`, `PaymentRequiresAction`, `PaymentProcessing`,
  `PaymentAuthorized`, `PaymentCaptured`, `PaymentSucceeded`, `PaymentFailed`,
  `PaymentCanceled`, `PaymentExpired`, `PaymentRefunded`,
  `PaymentPartiallyRefunded`, `PaymentDisputed`, `PaymentBalanceCharged`,
  `PaymentBalanceSettlementExhausted`, `PaymentTransitionRejected` — all
  dispatched after commit.
- Ingress/audit-only: `WebhookReceived`, `WebhookUnmatched`.
- Opt-in-module: `DisputeOpened`, `DisputeClosed`, `DisputeEvidenceDue`,
  `RefundCreated`, `PayoutReceived`, `ReconcileRepaired`.

#### Installer

- `php artisan payments:install` — publishes core config + migrations
  (idempotent), a Laravel Prompts multiselect of registered gateways, with
  `--gateway=*`, `--all` and `--dry-run`. The SDK step **instructs** the exact
  composer line and never shells out (CI-safe).
- `--with=<module>` / `--full` publish the opt-in universal-schema module
  migrations (standalone from gateway selection); an interactive run also
  offers a module multiselect.
- `--preset=<key>` prints a business-preset's config fragment as guidance —
  never writes PHP.

#### Business presets

- `Contracts\ConfigPreset` + `Support\PresetRegistry`, with six built-in
  presets (`ecommerce`, `saas`, `bookings`, `donations`, `invoicing`, `gulf`)
  merged as a config **floor**: preset defaults apply, then the app's actual
  customizations always win. Selected via `config('payments.preset')` /
  `PAYMENTS_PRESET`.

#### The opt-in universal schema

- Ten dual-gated modules (`config('payments.schema.<module>')` flag **and**
  the table existing, via `Support\SchemaFeatures`): customers, vault,
  refunds, disputes, line_items, ledger (Tier-A transaction audit), audit
  (status-transition timeline), payouts, fees, subscriptions. With every flag
  at its default the package runs on 2 tables and zero extra queries.
- `PendingPaymentBuilder::withLineItems()` (opt-in `line_items` snapshot) and
  opportunistic customer/vault upserts alongside the existing saved-PM
  recording.

#### Model traits

- `Concerns\HasPayments` (read: `payments()`, `payment()`, `paymentStatus()`,
  `isPaid()`, `isPaymentPending()`, `totalPaid()`, `totalRefunded()`),
  `Concerns\Payable` (write sugar: `pay()`, `holdPayment()`,
  `depositPayment()`), `Concerns\HasPaymentMethods` (vault reads:
  `paymentCustomers()`, `paymentMethods()`, `defaultPaymentMethod()`), and
  `Concerns\HasPaymentsConnection` (routes an optional-module model onto the
  configured payments connection).

#### Frontend confirm kit & status endpoint

- `config('payments.http.status_endpoint')` — an opt-in, disabled-by-default
  `GET {prefix}/{uuid}` JSON endpoint that hard-refuses to register without an
  auth guard in its middleware (auth is not ownership — `payments:doctor`'s
  `status_endpoint_auth` rule warns on the bare `['web','auth']` default).
- A zero-dependency `resources/js/confirm.js` (`confirmPayment()`/`autoBind()`)
  and a `<x-payments::confirm>` Blade component, published under the
  `payments-frontend` tag.

#### Diagnostics & tooling CLI

- `payments:doctor` (`--prod`, `--json`, `--strict`) — a network-free health
  check composed of pluggable `DoctorRule`s.
- `payments:flows` (`--flow=`, `--json`) — read-only flow/param/schema
  introspection.
- `payments:status {uuid}` (`--json`) — a read-only record inspector (ledger,
  expiry/balance, saved PM, parent/child linkage).
- `payments:webhook:listen` (`--gateway=`, `--url=`) — prints Stripe
  CLI/replay guidance; never spawns a process.
- `payments:config:diff` (`--json`) — report-only diff of the package's
  reference config against the app's published file; never writes.
- `payments:backfill-refunds` (`--dry-run`) — best-effort backfill of
  `payment_refunds` from retained webhook payloads.
- `payments:make:listener`, `payments:make:gateway`, `payments:make:flow` —
  scaffolding generators that print (never write) the config/registration
  lines the integrator still adds by hand.

#### Testing

- `Payments::fake()` (`FakePaymentManager`) running the real builder + flows +
  state machine against a network-free `FakeGatewayDriver`, with
  `assertInitiated`, `assertCaptured`, `assertVoided`, `assertRefunded`,
  `assertBalanceSettled`, `assertSubscriptionCharged`, `assertNothingCharged`,
  `recordedInitiations()`, a programmable driver, and `travel()` to jump the
  frozen test clock past a hold/balance/subscription deadline.
- `Gulf\Payments\Testing\DriverConformanceTest` — an inherited CI checklist
  every gateway driver (built-in or third-party) can extend.

#### Configuration & tooling

- `config/payments.php`: default flow, `preset`, `money`, `idempotency`,
  `webhooks` (+ `return_url_enabled`), `persistence`, `tenancy`, `schema.*`
  (10 modules), `logging`, `metrics`, `schedule` (+ auto-register), `doctor`
  thresholds, `validation.strict_params`, `settlement` retry ceiling,
  `http.status_endpoint`, `gateways.stripe`, and five `flows` — with the
  webhook-or-not and idempotency-or-not toggles.
- `ConfigValidator` boot-time flow↔capability validation, PII/PAN `Redactor`
  for logged payloads, a channel-routed `PaymentsLogger`, and a
  `Contracts\Metrics` seam (no-op by default).

### Requirements

- PHP `^8.3`, Laravel `^11.0 || ^12.0`.
- `brick/money`; `stripe/stripe-php` `^16.0` only when the Stripe gateway is used.
