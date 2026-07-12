<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Fawry;

use Gulf\Payments\Contracts\SupportsReturnConfirmation;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Enums\ActionType;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentException;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\AbstractGateway;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The Fawry / FawryPay (Egypt — hosted card page + mobile wallets + the reference-code
 * `PayAtFawry` cash-at-outlet model) driver — the package's NINTH real gateway (design §0).
 * It extends AbstractGateway (so every disclaimed primitive inherits the capability-gated
 * UnsupportedCapability throw) and implements SupportsReturnConfirmation (so the browser
 * return lights up the return-URL ingress). The frozen GatewayDriver contract, RedirectAction,
 * ActionType, NormalizedEvent, PaymentStateMachine, and the WebhookController ingress are all
 * BYTE-IDENTICAL.
 *
 * ── THE DEFINING TRAIT — the long-lived PayAtFawry pending-reference model (§0.1) ──
 * A PayAtFawry checkout returns NO redirect: the driver returns
 * GatewayResponse(status: Processing, action: null, raw: <ChargeResponse incl.
 * referenceNumber>). The row sits at the EXISTING `processing` status for DAYS — the customer
 * pays cash against `referenceNumber` at any Fawry outlet/ATM/app; only the Notification V2
 * webhook flips it to PAID. This is a state DURATION, not a new operation: no new PaymentStatus
 * case, no core change (§0.1 proves ExpireHeldPayments never touches it and
 * ReconcilePendingPayments only HELPS it).
 *
 * ── Auth (design §1) — THE SIGNATURE IS THE AUTH; there is NO bearer token ─────
 * Fawry has no OAuth, no API-key header. Every request carries a per-endpoint plain SHA-256
 * signature (NOT HMAC — the secret is SUFFIXED into the hashed string, §5) built by
 * FawrySignature over that endpoint's EXACT documented field order. http() therefore attaches
 * ONLY JSON/timeout plumbing (NEVER withToken()). Every call rides Concerns\SendsHttpRequests
 * (the retryable 5xx/429/transport → GatewayUnavailableException split). No SDK — zero new deps.
 *
 * ── Reference model (design §3.1) — single-axis merchantRefNum, no re-keying ──
 * The row is keyed on `merchantRefNum` (= the ledger idempotencyKey) end to end: the charge
 * echoes it, the Notification V2 carries it (signature-covered), the browser return carries it,
 * and Status V2 — retrieve() — is keyed by it. The Fawry `referenceNumber` (the cash reference)
 * is resolved ON DEMAND via retrieve() before the two Fawry-keyed endpoints (refund + the
 * unpaid-order void, §3.1). alternateReferences is ALWAYS [] → byte-identical ingress.
 *
 * ── Amounts are MAJOR-unit 2dp EGP strings (design §6) — the OPPOSITE of APS ──
 * Outbound amounts are toMajorUnits($money) ("250.00"), never piaster integers, never floats.
 * The SAME 2dp string feeds the body AND the signature (FawrySignature::amount2dp), killing
 * the classic mismatch bug.
 *
 * ── Capture-cumulative vs refund-increment ASYMMETRY (design §4.4/§4.5) ───────
 * capture() returns the CUMULATIVE captured total (from the REQUIRED follow-up Status V2)
 * because PaymentTransitioner::applyLedger OVERLAYS amountCaptured (SETs, never accumulates).
 * refund() returns the INCREMENT of THIS call because PaymentManager::refund accumulates.
 * Do NOT confuse the two.
 */
final class FawryGateway extends AbstractGateway implements SupportsReturnConfirmation
{
    /** The Fawry success status code inside a 200 body (design §3.7 — the 200-with-error trap). */
    private const BODY_SUCCESS = '200';

    /** The §1 path map — callers append these to the config base URL. */
    private const PATH_CHARGE = '/ECommerceWeb/Fawry/payments/charge';

    private const PATH_REFUND = '/ECommerceWeb/Fawry/payments/refund';

    private const PATH_STATUS = '/ECommerceWeb/Fawry/payments/status/v2';

    private const PATH_CAPTURE = '/ECommerceWeb/api/payment/capture';

    private const PATH_CANCEL_HOLD = '/ECommerceWeb/api/payment/cancel';

    private const PATH_CANCEL_UNPAID = '/ECommerceWeb/api/orders/cancel-unpaid-order';

    /** The default hosted CARD-page entry (Open Decision 1 — verify in sandbox). */
    private const DEFAULT_CHECKOUT_INIT_PATH = '/fawrypay-api/api/payments/init';

    private readonly FawrySignature $signature;

    public function __construct(
        private readonly FawryConfig $config,
        private readonly FawryStatusMapper $status,
        private readonly FawryErrorMapper $errors,
        private readonly FawryWebhookParser $parser,
    ) {
        // The signer — a plain secret-suffixed SHA-256 over each endpoint's field order (§5).
        $this->signature = new FawrySignature($config->secureKey);
    }

    public function name(): string
    {
        return 'fawry';
    }

    /**
     * The HONEST capability table (design §2). Everything not listed here is false —
     * AbstractGateway's gate then throws UnsupportedCapability for the disclaimed primitives
     * (CreateIntent, and the DISCLAIMED ManageCustomers/OffSession/SetupIntent/
     * NativeIdempotency), and ConfigValidator fails a flow at boot if it requires one Fawry
     * does not support. ThreeDSecure is a truthful declaration (real card 3DS folded into the
     * hosted page / enrolled token charges); it has no dedicated primitive to gate. Authorize
     * is CARD token-first (§0.3, Open Decision 2 — document the auth-hold caveat).
     */
    public function supports(Capability $capability): bool
    {
        return match ($capability) {
            Capability::HostedCheckout,
            Capability::Authorize,        // CARD only — token-first (§0.3)
            Capability::Capture,
            Capability::PartialCapture,   // real captureAmount on /api/payment/capture
            Capability::Void,             // ROUTED: unpaid reference + card hold (§4.3)
            Capability::Refund,
            Capability::PartialRefund,
            Capability::ThreeDSecure,     // real card 3DS folded into the hosted page / token charge
            Capability::Webhooks => true,
            default => false,
        };
    }

    /**
     * The hosted-checkout initiation (design §4.1) — ONE primitive, THREE branches on the
     * effective payment method (`ctx->paymentMethod ?? defaults.payment_method`, default
     * 'PayAtFawry'). The currency allow-list guard runs FIRST (a non-EGP currency is a
     * MISCONFIGURATION, not a decline). PayAtFawry / MWALLET → a server-to-server charge → the
     * §0.1 pending-reference outcome (Processing, NO redirect, referenceNumber in raw). CARD →
     * a signed RedirectPost to the hosted page (the row stays Created; the customer has not
     * reached the page yet).
     */
    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        $this->requireCapability(Capability::HostedCheckout);
        $this->assertCurrencyEnabled($ctx->amount->currency(), 'create_checkout_session');
        $this->assertConfigured('create_checkout_session');

        $method = $this->effectiveMethod($ctx);

        // CARD (hosted page) → the signed form-POST redirect (§0.2, §5.2-iv).
        if (strtoupper($method) === 'CARD') {
            return $this->cardHostedResponse($ctx, authCaptureMode: false);
        }

        // PayAtFawry / MWALLET / VALU → server charge → the §0.1 non-redirect Processing
        // outcome. The row sits at `processing`; referenceNumber is in raw for the customer.
        $response = $this->post(
            self::PATH_CHARGE,
            $this->chargeBody($ctx, $method),
            ['operation' => 'create_checkout_session', 'reference' => $ctx->idempotencyKey],
        );

        return new GatewayResponse(
            gatewayReference: $ctx->idempotencyKey,   // the single reference axis (§3.1)
            status: PaymentStatus::Processing,        // the long-lived pending state (§0.1)
            action: null,                             // NO redirect — there is no URL
            raw: $response,                           // the full ChargeResponse incl. referenceNumber
        );
    }

    /**
     * Authorize a hold (design §4.2) — CARD + authCaptureModePayment:true, TOKEN-first
     * (§0.3). A `gatewayOptions['card_token']` (+ optional cvv) drives a synchronous card
     * charge → RequiresCapture (the driver KNOWS it sent auth mode — no status ambiguity) or,
     * when the response carries a 3DS redirect, Created + a RedirectAction. Without a token →
     * the CARD hosted RedirectPost with authCaptureModePayment:true.
     */
    public function authorize(FlowContext $ctx): GatewayResponse
    {
        $this->requireCapability(Capability::Authorize);
        $this->assertCurrencyEnabled($ctx->amount->currency(), 'authorize');
        $this->assertConfigured('authorize');

        $cardToken = $this->gatewayOption($ctx, 'card_token');
        if ($cardToken !== '') {
            return $this->authorizeTokenResponse($ctx, $cardToken, $this->gatewayOption($ctx, 'cvv'));
        }

        // No token → the hosted CARD page (§0.2) with authCaptureModePayment:true.
        return $this->cardHostedResponse($ctx, authCaptureMode: true);
    }

    /**
     * Capture a held card authorization (design §4.4): POST /api/payment/capture (partial via
     * captureAmount; full omits it) THEN a REQUIRED follow-up Status V2 retrieve. The follow-up
     * is not optional: the capture response alone cannot say whether the hold is now fully or
     * partially captured, and applyLedger OVERLAYS amountCaptured (SETs), so the driver MUST
     * return the CUMULATIVE captured total, never the increment (contrast refund()). Full
     * capture → Succeeded; a remainder → RequiresCapture (same-state legal).
     *
     * @param  string  $gatewayReference  the merchantRefNum (UNCHANGED — never re-keys)
     */
    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        $this->requireCapability(Capability::Capture);
        $this->assertConfigured('capture');

        $partial = $amount !== null;
        // §5.2-v: captureAmount is a 2dp string on a PARTIAL capture; '' (segment kept) on FULL.
        $captureAmount = $partial ? $this->amountString($amount) : '';

        $body = [
            'merchantCode' => $this->config->merchantCode,
            'merchantRefNum' => $gatewayReference,
        ];
        if ($partial) {
            $body['captureAmount'] = $captureAmount;
        }
        // §5.2-v ordered segments: merchantRefNum, captureAmount(2dp|''), merchantCode.
        $body['requestSignature'] = $this->signature->sign([
            $gatewayReference,
            $captureAmount,
            $this->config->merchantCode,
        ]);

        $captureResponse = $this->post(self::PATH_CAPTURE, $body, ['operation' => 'capture', 'reference' => $gatewayReference]);

        // The REQUIRED follow-up — the SOLE truth source for the cumulative captured total AND
        // the fully-vs-partially-captured outcome (design §4.4).
        $statusBody = $this->statusV2Body($gatewayReference);

        $orderTotalMinor = $this->minor($this->str($statusBody['orderAmount'] ?? null));
        $orderStatus = strtoupper($this->str($statusBody['orderStatus'] ?? null));

        if ($partial) {
            // A cumulative-captured field if Status V2 surfaces one (Open Decision 8); else
            // this capture's own amount (the single-capture common case).
            $cumulativeMinor = $this->minor($this->str($statusBody['captureAmount'] ?? $statusBody['capturedAmount'] ?? null));
            if ($cumulativeMinor === 0) {
                $cumulativeMinor = $amount->minorUnits();
            }
        } else {
            $cumulativeMinor = $orderTotalMinor;
        }

        // Fully captured → Succeeded; a remainder → RequiresCapture.
        $fullyCaptured = ! $partial
            || $orderStatus === 'PAID'
            || ($orderTotalMinor > 0 && $cumulativeMinor >= $orderTotalMinor);

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: $fullyCaptured ? PaymentStatus::Succeeded : PaymentStatus::RequiresCapture,
            amountCaptured: $this->moneyMinor($cumulativeMinor),
            raw: ['capture' => $captureResponse, 'status' => $statusBody],
        );
    }

    /**
     * Void a Fawry order (design §4.3) — ROUTED by a PRE-RETRIEVE between Fawry's TWO cancels.
     * An UNPAID order (Status V2 orderStatus ∈ {NEW, PENDING} — a PayAtFawry reference or an
     * unpaid hosted order) → POST /api/orders/cancel-unpaid-order (keyed by the FAWRY
     * `referenceNumber`, resolved from the retrieve). Otherwise a card auth hold →
     * POST /api/payment/cancel. Both land Canceled (processing→canceled and
     * requires_capture→canceled are legal). A misroute degrades safely to a loud Fawry error.
     *
     * @param  string  $gatewayReference  the merchantRefNum
     */
    public function void(string $gatewayReference): GatewayResponse
    {
        $this->requireCapability(Capability::Void);
        $this->assertConfigured('void');

        $statusBody = $this->statusV2Body($gatewayReference);
        $orderStatus = strtoupper($this->str($statusBody['orderStatus'] ?? null));

        if (in_array($orderStatus, ['NEW', 'PENDING'], true)) {
            // An UNPAID order → kill the cash reference. Needs the FAWRY referenceNumber
            // (orderRefNo), resolved from the pre-retrieve (§3.1).
            $orderRefNo = $this->str($statusBody['referenceNumber'] ?? null);
            $lang = $this->language($this->config->defaults);
            $response = $this->post(
                self::PATH_CANCEL_UNPAID,
                [
                    'merchantAccount' => $this->config->merchantCode,
                    'orderRefNo' => $orderRefNo,
                    'lang' => $lang,
                    // §5.2-viii ordered segments: orderRefNo, merchantAccount(=merchantCode), lang.
                    'signature' => $this->signature->sign([$orderRefNo, $this->config->merchantCode, $lang]),
                ],
                ['operation' => 'void', 'reference' => $gatewayReference],
            );
        } else {
            // A card auth hold → cancel the hold.
            $response = $this->post(
                self::PATH_CANCEL_HOLD,
                [
                    'merchantCode' => $this->config->merchantCode,
                    'merchantRefNum' => $gatewayReference,
                    // §5.2-vi ordered segments: merchantRefNum, merchantCode.
                    'requestSignature' => $this->signature->sign([$gatewayReference, $this->config->merchantCode]),
                ],
                ['operation' => 'void', 'reference' => $gatewayReference],
            );
        }

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Canceled,
            raw: $response,
        );
    }

    /**
     * Refund a paid Fawry order (design §4.5): RESOLVE the Fawry `referenceNumber` first (the
     * refund endpoint does NOT accept merchantRefNum), then POST /Fawry/payments/refund.
     * Returns the INCREMENT of THIS call (contrast capture()'s CUMULATIVE) — PaymentManager::
     * refund accumulates cumulatively itself and re-derives Refunded vs PartiallyRefunded from
     * the ledger. $amount null → the retrieve's orderAmount (full). gatewayReference on the
     * response is the INPUT merchantRefNum (the row key never changes); the Fawry refs stay in
     * raw.
     */
    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        $this->requireCapability(Capability::Refund);
        $this->assertConfigured('refund');

        // Resolve the FAWRY referenceNumber first (§3.1 on-demand resolve).
        $statusBody = $this->statusV2Body($gatewayReference);
        $referenceNumber = $this->str($statusBody['referenceNumber'] ?? null);

        if ($amount !== null) {
            $refundAmount = $this->amountString($amount);
            $increment = $amount;
        } else {
            $refundAmount = $this->signature->amount2dp($this->str($statusBody['orderAmount'] ?? null));
            $increment = $this->money($refundAmount);
        }

        // reason is INSIDE the hash — send and hash the IDENTICAL string ('' when null), never
        // a default sentence that silently changes the digest (design §4.5).
        $reasonString = $reason ?? '';

        $response = $this->post(
            self::PATH_REFUND,
            [
                'merchantCode' => $this->config->merchantCode,
                'referenceNumber' => $referenceNumber,
                'refundAmount' => $refundAmount,
                'reason' => $reasonString,
                // §5.2-ii ordered segments: merchantCode, referenceNumber, refundAmount(2dp), reason.
                'signature' => $this->signature->sign([
                    $this->config->merchantCode,
                    $referenceNumber,
                    $refundAmount,
                    $reasonString,
                ]),
            ],
            ['operation' => 'refund', 'reference' => $gatewayReference],
        );

        return new GatewayResponse(
            gatewayReference: $gatewayReference,   // the INPUT reference — the row key never changes
            status: PaymentStatus::Refunded,
            amountRefunded: $increment,            // the INCREMENT of THIS call (§4.5)
            raw: $response,
        );
    }

    /**
     * The reconciliation primitive (design §4.6): GET /Fawry/payments/status/v2 (query
     * merchantCode, merchantRefNumber, signature — NO amount, §5.2-vii). Projects the state via
     * FawryStatusMapper::fromRetrieve (NEW/PENDING → Processing); amountCaptured = orderAmount
     * on the PAID-family statuses; the Fawry referenceNumber stays in raw (the §3.1/§4.3/§4.5
     * resolve source). This single primitive serves the return confirm, the reconcile sweep,
     * the void routing, the capture cumulative and the refund resolve. Not capability-gated.
     */
    public function retrieve(string $gatewayReference): GatewayResponse
    {
        $this->assertConfigured('retrieve');

        return $this->projectStatus($this->statusV2Body($gatewayReference), $gatewayReference);
    }

    /**
     * Verify + normalize a Fawry Notification V2 delivery — delegated to the shared parser
     * (design §3.4). Stays ?NormalizedEvent: a NEW/PENDING order-creation notification is
     * 200-ignored (null, §0.10); an absent/mismatched messageSignature (or an empty configured
     * secret) throws WebhookSignatureException → ingress 400.
     *
     * @param  array<string, mixed>  $headers
     */
    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        return $this->parser->fromWebhook($payload, $headers);
    }

    /**
     * Confirm a payment from the browser return (design §3.6) — RETRIEVE-CONFIRMED: Fawry
     * redirects with a ChargeResponse querystring whose `signature` layout is UNPUBLISHED, so
     * the return is never trusted alone. The driver reads `merchantRefNumber` (case-insensitive)
     * and server-side-retrieves via Status V2 — the SupportsReturnConfirmation contract
     * sanctions this (the MyFatoorah/Tamara/Tap posture), so there is NO PaymentRepository
     * coupling. The SAME parser owner (fromRetrieve) normalizes it → the return collapses onto
     * the webhook's dedupe slot.
     *
     *   - no `merchantRefNumber` → null (unconfirmable → ingress 200-ignore);
     *   - transport / 5xx → GatewayUnavailableException propagates (return ingress 500s; the
     *     webhook remains authoritative);
     *   - a Fawry "order not found" (9938) → WebhookSignatureException (a forged ref must not
     *     200 → ingress 400).
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function parseReturn(array $query, array $headers): ?NormalizedEvent
    {
        $merchantRefNumber = $this->queryValue($query, 'merchantRefNumber');
        if ($merchantRefNumber === '') {
            return null;
        }

        try {
            $statusBody = $this->statusV2Body($merchantRefNumber);
        } catch (GatewayUnavailableException $e) {
            // Transport / 5xx — the webhook remains authoritative; let it propagate.
            throw $e;
        } catch (PaymentException $e) {
            // Order not found / invalid ref: an unconfirmable (or forged) ref must never 200 —
            // surface it as a signature-class failure (ingress 400).
            throw WebhookSignatureException::for('fawry', 'unconfirmable_return', [], $e);
        }

        return $this->parser->fromRetrieve($statusBody);
    }

    /**
     * base URL + JSON/timeout plumbing ONLY (design §1) — NEVER withToken()/an auth header:
     * Fawry has no auth header, the signature IS the auth (a per-endpoint plain SHA-256 built
     * by the body builders). Every call rides SendsHttpRequests.
     */
    protected function http(): PendingRequest
    {
        return Http::asJson()
            ->acceptJson()
            ->baseUrl($this->config->baseUrl)
            ->timeout($this->config->timeout);   // NEVER withToken() — the signature is the auth
    }

    /**
     * The PayAtFawry / MWALLET server-charge body (design §7 — the 3-tier zero-code builder,
     * sign-LAST). Tier 1 synthesizes customer/chargeItems/webhook fields; Tier 2 the one-time
     * fawry.defaults block fills them; Tier 3 per-charge gatewayOptions shallow-merge in — then
     * the PROTECTED driver-owned keys (merchantCode / merchantRefNum / amount / currencyCode /
     * orderWebHookUrl / signature) are re-asserted AFTER the merge so no override wins. The
     * §5.2-i signature is computed LAST over the FINAL merchantCode / merchantRefNum /
     * customerProfileId / paymentMethod / amount.
     *
     * @return array<string, mixed>
     */
    private function chargeBody(FlowContext $ctx, string $method): array
    {
        $merchantRefNum = $ctx->idempotencyKey;
        $amount = $this->amountString($ctx->amount);
        $customerProfileId = $this->customerProfileId($ctx);
        $defaults = $this->config->defaults;

        $body = $this->commonChargeFields($ctx, $amount, $customerProfileId);
        $body['merchantCode'] = $this->config->merchantCode;
        $body['merchantRefNum'] = $merchantRefNum;
        $body['paymentMethod'] = $method;
        $body['amount'] = $amount;

        $body = $this->mergeGatewayOptions($body, $ctx);

        // PROTECTED driver-owned keys — re-asserted AFTER the merge (paymentMethod stays
        // overridable, so the signature reads its FINAL value).
        $body['merchantCode'] = $this->config->merchantCode;
        $body['merchantRefNum'] = $merchantRefNum;
        $body['amount'] = $amount;
        $body['currencyCode'] = strtoupper($ctx->amount->currency());
        $body['orderWebHookUrl'] = $this->orderWebHookUrl($defaults);
        unset($body['signature']);

        // §5.2-i signature — computed LAST over the final field values.
        $body['signature'] = $this->signature->sign([
            $this->config->merchantCode,
            $merchantRefNum,
            $customerProfileId,
            $this->str($body['paymentMethod'] ?? $method),
            $amount,
        ]);

        return $body;
    }

    /**
     * Build the SIGNED hosted-CARD-page payload and return a RedirectPost action the browser
     * form-POSTs to {base}{checkout_init_path} (design §4.1, §0.2, Open Decision 1). Reuses the
     * shared `payments::post-redirect` view. Because a RedirectAction carries scalar parameters
     * only, chargeItems is JSON-encoded for the hidden-input form; the structured payload
     * (chargeItems as an array) rides in `raw` for a storefront that must invoke fawrypay.js.
     * The §5.2-iv signature covers merchantCode / merchantRefNum / customerProfileId / returnUrl
     * / (per chargeItems item SORTED by itemId: itemId, quantity, price(2dp)).
     */
    private function cardHostedResponse(FlowContext $ctx, bool $authCaptureMode): GatewayResponse
    {
        $merchantRefNum = $ctx->idempotencyKey;
        $amount = $this->amountString($ctx->amount);
        $customerProfileId = $this->customerProfileId($ctx);
        $returnUrl = $this->returnUrl($ctx);
        $defaults = $this->config->defaults;

        $payload = $this->commonChargeFields($ctx, $amount, $customerProfileId);
        $payload['merchantCode'] = $this->config->merchantCode;
        $payload['merchantRefNum'] = $merchantRefNum;
        $payload['paymentMethod'] = 'CARD';
        $payload['amount'] = $amount;
        if ($returnUrl !== '') {
            $payload['returnUrl'] = $returnUrl;
        }
        if ($authCaptureMode) {
            $payload['authCaptureModePayment'] = true;
        }

        $payload = $this->mergeGatewayOptions($payload, $ctx);

        // PROTECTED driver-owned keys — re-asserted AFTER the merge.
        $payload['merchantCode'] = $this->config->merchantCode;
        $payload['merchantRefNum'] = $merchantRefNum;
        $payload['amount'] = $amount;
        $payload['currencyCode'] = strtoupper($ctx->amount->currency());
        if ($returnUrl !== '') {
            $payload['returnUrl'] = $returnUrl;
        }
        $payload['orderWebHookUrl'] = $this->orderWebHookUrl($defaults);
        unset($payload['signature']);

        // §5.2-iv signature — merchantCode, merchantRefNum, customerProfileId, returnUrl, then
        // per SORTED chargeItems item: itemId, quantity, price(2dp).
        $items = is_array($payload['chargeItems'] ?? null) ? $payload['chargeItems'] : [];
        $segments = array_merge(
            [$this->config->merchantCode, $merchantRefNum, $customerProfileId, $returnUrl],
            $this->hostedItemSegments($items),
        );
        $payload['signature'] = $this->signature->sign($segments);

        return new GatewayResponse(
            gatewayReference: $merchantRefNum,        // the only handle pre-payment (§3.1)
            status: PaymentStatus::Created,
            action: new RedirectAction(
                url: $this->config->baseUrl.$this->checkoutInitPath(),
                method: 'POST',
                parameters: $this->scalarizeForForm($payload),   // chargeItems → JSON string
                type: ActionType::RedirectPost,                  // reuses payments::post-redirect
            ),
            raw: $payload,   // the structured payload (chargeItems as an array) for fawrypay.js
        );
    }

    /**
     * The card-TOKEN authorize charge (design §4.2): POST /Fawry/payments/charge with the
     * token body + authCaptureModePayment:true + the §5.2-iii signature. A statusCode-200
     * response without a 3DS redirect → RequiresCapture (the driver KNOWS it sent auth mode);
     * a 3DS redirect in the response → Created + a RedirectAction (the AuthorizeCaptureFlow
     * handles it). card_token / cvv are consumed as inputs, never re-merged as body junk.
     */
    private function authorizeTokenResponse(FlowContext $ctx, string $cardToken, string $cvv): GatewayResponse
    {
        $merchantRefNum = $ctx->idempotencyKey;
        $amount = $this->amountString($ctx->amount);
        $customerProfileId = $this->customerProfileId($ctx);
        $returnUrl = $this->returnUrl($ctx);
        $defaults = $this->config->defaults;

        $body = $this->commonChargeFields($ctx, $amount, $customerProfileId);
        $body['merchantCode'] = $this->config->merchantCode;
        $body['merchantRefNum'] = $merchantRefNum;
        $body['paymentMethod'] = 'CARD';
        $body['amount'] = $amount;
        $body['cardToken'] = $cardToken;
        if ($cvv !== '') {
            $body['cvv'] = $cvv;
        }
        if ($returnUrl !== '') {
            $body['returnUrl'] = $returnUrl;
        }
        $body['authCaptureModePayment'] = true;

        $body = $this->mergeGatewayOptions($body, $ctx, ['card_token', 'cvv']);

        // PROTECTED driver-owned keys — re-asserted AFTER the merge.
        $body['merchantCode'] = $this->config->merchantCode;
        $body['merchantRefNum'] = $merchantRefNum;
        $body['amount'] = $amount;
        $body['currencyCode'] = strtoupper($ctx->amount->currency());
        $body['cardToken'] = $cardToken;
        $body['authCaptureModePayment'] = true;
        if ($returnUrl !== '') {
            $body['returnUrl'] = $returnUrl;
        }
        $body['orderWebHookUrl'] = $this->orderWebHookUrl($defaults);
        unset($body['signature']);

        // §5.2-iii signature: merchantCode, merchantRefNum, customerProfileId, paymentMethod,
        // amount(2dp), cardToken, cvv, returnUrl.
        $body['signature'] = $this->signature->sign([
            $this->config->merchantCode,
            $merchantRefNum,
            $customerProfileId,
            'CARD',
            $amount,
            $cardToken,
            $cvv,
            $returnUrl,
        ]);

        $response = $this->post(self::PATH_CHARGE, $body, ['operation' => 'authorize', 'reference' => $merchantRefNum]);

        $redirect = $this->threeDsRedirectUrl($response);
        if ($redirect !== '') {
            return new GatewayResponse(
                gatewayReference: $merchantRefNum,
                status: PaymentStatus::Created,
                action: new RedirectAction(url: $redirect, method: 'GET', type: ActionType::Redirect),
                raw: $response,
            );
        }

        return new GatewayResponse(
            gatewayReference: $merchantRefNum,
            status: PaymentStatus::RequiresCapture,
            amountAuthorized: $ctx->amount,
            raw: $response,
        );
    }

    /**
     * Project a Status V2 body onto a GatewayResponse for reconciliation (design §4.6). Maps
     * via fromRetrieve (NEW/PENDING → Processing); amountCaptured = orderAmount on the
     * PAID-family statuses.
     *
     * @param  array<string, mixed>  $body
     */
    private function projectStatus(array $body, string $fallbackReference): GatewayResponse
    {
        $status = $this->status->fromRetrieve($this->str($body['orderStatus'] ?? null), [
            'gateway_reference' => $fallbackReference,
            'operation' => 'retrieve',
        ]);

        $merchantRefNumber = $this->str($body['merchantRefNumber'] ?? null);
        $reference = $merchantRefNumber !== '' ? $merchantRefNumber : $fallbackReference;

        $captured = in_array($status, [
            PaymentStatus::Succeeded,
            PaymentStatus::Refunded,
            PaymentStatus::PartiallyRefunded,
        ], true)
            ? $this->money($this->str($body['orderAmount'] ?? null))
            : null;

        return new GatewayResponse(
            gatewayReference: $reference,
            status: $status,
            amountCaptured: $captured,
            raw: $body,   // referenceNumber (the Fawry ref) rides here — the resolve source
        );
    }

    /**
     * The Status V2 raw body (design §4.6, §5.2-vii) — GET /Fawry/payments/status/v2 keyed by
     * {merchantCode, merchantRefNumber} (NO amount, the shortest signature). One method serves
     * retrieve(), the capture follow-up, the void routing, the refund resolve and the
     * return-confirm. Routes HTTP 4xx / a non-200 body statusCode to FawryErrorMapper.
     *
     * @return array<string, mixed>
     */
    private function statusV2Body(string $merchantRefNumber): array
    {
        $response = $this->get(self::PATH_STATUS, [
            'merchantCode' => $this->config->merchantCode,
            'merchantRefNumber' => $merchantRefNumber,
            'signature' => $this->signature->sign([$this->config->merchantCode, $merchantRefNumber]),
        ]);

        $context = ['operation' => 'retrieve', 'reference' => $merchantRefNumber];

        if (! $response->successful()) {
            throw $this->errors->map($response->status(), $this->body($response), $context);
        }

        $body = $this->body($response);
        $this->assertBodySucceeded($body, $context);

        return $body;
    }

    /**
     * The synthesized Tier-1 + Tier-2 charge/hosted fields shared by the three branches
     * (design §7). Empties dropped so the body and the signature pre-image stay consistent by
     * construction; chargeItems is a SINGLE synthesized line item summing to the charge amount.
     *
     * @return array<string, mixed>
     */
    private function commonChargeFields(FlowContext $ctx, string $amount, string $customerProfileId): array
    {
        $defaults = $this->config->defaults;

        $fields = array_filter([
            'customerName' => $this->customerName($ctx, $defaults),
            'customerMobile' => $this->stringDefault($defaults, 'customer_mobile'),
            'customerEmail' => $this->customerEmail($ctx, $defaults),
            'customerProfileId' => $customerProfileId,
            'description' => $this->description($defaults),
            'language' => $this->language($defaults),
            'currencyCode' => strtoupper($ctx->amount->currency()),
        ], static fn (string $v): bool => $v !== '');

        // A single synthesized line item — kept even though it is a non-string value.
        $fields['chargeItems'] = [$this->chargeItem($ctx, $amount)];

        $paymentExpiry = $this->paymentExpiry($ctx, $defaults);
        if ($paymentExpiry !== null) {
            $fields['paymentExpiry'] = $paymentExpiry;
        }

        return $fields;
    }

    /**
     * The single synthesized chargeItems line item (design §7): itemId = merchantRefNum,
     * price = the 2dp charge amount, quantity 1 — sums to the charge amount and sorts trivially
     * in the §5.2-iv hosted signature.
     *
     * @return array<string, mixed>
     */
    private function chargeItem(FlowContext $ctx, string $amount): array
    {
        return [
            'itemId' => $ctx->idempotencyKey,
            'description' => $this->description($this->config->defaults),
            'price' => $amount,
            'quantity' => 1,
        ];
    }

    /**
     * The §5.2-iv hosted-item signature segments: for each chargeItems item SORTED by itemId,
     * append [itemId, quantity, price(2dp)] — verbatim "itemId1 + Item1quantity + Item1price
     * + itemId2 + …". Non-array items are skipped defensively.
     *
     * @param  list<mixed>|array<int|string, mixed>  $items
     * @return list<string>
     */
    private function hostedItemSegments(array $items): array
    {
        $normalized = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $normalized[] = [
                'itemId' => $this->str($item['itemId'] ?? null),
                'quantity' => $this->str($item['quantity'] ?? null),
                'price' => $this->signature->amount2dp($item['price'] ?? '0'),
            ];
        }

        usort($normalized, static fn (array $a, array $b): int => strcmp($a['itemId'], $b['itemId']));

        $segments = [];
        foreach ($normalized as $line) {
            $segments[] = $line['itemId'];
            $segments[] = $line['quantity'];
            $segments[] = $line['price'];
        }

        return $segments;
    }

    /**
     * Tier-3 merge: every gatewayOptions key shallow-replaces its field (Fawry HAS nested
     * fields — chargeItems — so non-scalars are permitted, unlike APS). Reserved input keys
     * ($except, e.g. the card_token/cvv authorize inputs) are never merged as body junk.
     *
     * @param  array<string, mixed>  $body
     * @param  list<string>  $except
     * @return array<string, mixed>
     */
    private function mergeGatewayOptions(array $body, FlowContext $ctx, array $except = []): array
    {
        foreach ($ctx->gatewayOptions as $key => $value) {
            $key = (string) $key;
            if (in_array($key, $except, true)) {
                continue;
            }
            $body[$key] = $value;
        }

        return $body;
    }

    /**
     * Flatten a structured payload to scalar form parameters for the RedirectPost hidden-input
     * form (design §4.1): scalars/null pass through; a nested value (chargeItems) is
     * JSON-encoded. The signature was computed over the STRUCTURED chargeItems, so the string
     * form is transport-only.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, scalar|null>
     */
    private function scalarizeForForm(array $payload): array
    {
        $form = [];
        foreach ($payload as $key => $value) {
            $key = (string) $key;
            $form[$key] = is_scalar($value) || $value === null ? $value : (string) json_encode($value);
        }

        return $form;
    }

    /**
     * A 3DS redirect URL from a card-charge response, if the token charge enrolled into 3DS
     * (design §4.2). Checks a `nextAction` object then top-level keys. '' when the charge
     * completed synchronously (the common auth-hold path).
     *
     * @param  array<string, mixed>  $body
     */
    private function threeDsRedirectUrl(array $body): string
    {
        $nextAction = is_array($body['nextAction'] ?? null) ? $body['nextAction'] : [];

        foreach (['redirectUrl', 'authenticationUrl', 'paymentUrl', 'url'] as $key) {
            $value = $nextAction[$key] ?? $body[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * The effective payment method (design §4.1): ctx->paymentMethod ?? defaults.payment_method
     * ?? 'PayAtFawry'.
     */
    private function effectiveMethod(FlowContext $ctx): string
    {
        if (is_string($ctx->paymentMethod) && trim($ctx->paymentMethod) !== '') {
            return trim($ctx->paymentMethod);
        }

        $default = $this->config->defaults['payment_method'] ?? null;

        return is_string($default) && trim($default) !== '' ? trim($default) : 'PayAtFawry';
    }

    /**
     * customerName ← ctx->customer?->name ?? defaults.customer_name ?? 'Customer' (design §7 —
     * Fawry takes the FULL name, no split needed).
     *
     * @param  array<string, mixed>  $defaults
     */
    private function customerName(FlowContext $ctx, array $defaults): string
    {
        $name = $ctx->customer?->name;
        if (is_string($name) && trim($name) !== '') {
            return trim($name);
        }

        $fallback = $this->stringDefault($defaults, 'customer_name');

        return $fallback !== '' ? $fallback : 'Customer';
    }

    /**
     * customerEmail ← ctx->customer?->email ?? defaults.customer_email (design §7).
     *
     * @param  array<string, mixed>  $defaults
     */
    private function customerEmail(FlowContext $ctx, array $defaults): string
    {
        $email = $ctx->customer?->email;
        if (is_string($email) && trim($email) !== '') {
            return trim($email);
        }

        return $this->stringDefault($defaults, 'customer_email');
    }

    /**
     * customerProfileId ← ctx->customer?->reference when NUMERIC-safe, else '' (kept empty in
     * every signature) (design §7).
     */
    private function customerProfileId(FlowContext $ctx): string
    {
        $reference = $ctx->customer?->reference;

        return is_string($reference) && $reference !== '' && ctype_digit($reference) ? $reference : '';
    }

    /**
     * orderWebHookUrl ← defaults.order_webhook_url ?? url({webhooks.prefix}/fawry) (design §7 —
     * the Tamara per-order notification-url precedent).
     *
     * @param  array<string, mixed>  $defaults
     */
    private function orderWebHookUrl(array $defaults): string
    {
        $configured = $defaults['order_webhook_url'] ?? null;
        if (is_string($configured) && trim($configured) !== '') {
            return $configured;
        }

        $prefix = trim((string) config('payments.webhooks.prefix', 'payments/webhook'), '/');

        return url($prefix.'/fawry');
    }

    /**
     * paymentExpiry ← ctx->expiresAt (ms epoch) ?? defaults.payment_expiry_hours → now+N h ??
     * null (Fawry account default) (design §7, §0.1d). Milliseconds since the epoch.
     *
     * @param  array<string, mixed>  $defaults
     */
    private function paymentExpiry(FlowContext $ctx, array $defaults): ?int
    {
        if ($ctx->expiresAt !== null) {
            return $ctx->expiresAt->getTimestamp() * 1000;
        }

        $hours = $defaults['payment_expiry_hours'] ?? null;
        if (is_numeric($hours) && (int) $hours > 0) {
            return (time() + (int) $hours * 3600) * 1000;
        }

        return null;
    }

    /**
     * returnUrl ← ctx->returnUrl ?? '' (design §4.1).
     */
    private function returnUrl(FlowContext $ctx): string
    {
        return is_string($ctx->returnUrl) && trim($ctx->returnUrl) !== '' ? trim($ctx->returnUrl) : '';
    }

    /**
     * @param  array<string, mixed>  $defaults
     */
    private function description(array $defaults): string
    {
        return $this->stringDefault($defaults, 'description', 'Order payment');
    }

    /**
     * @param  array<string, mixed>  $defaults
     */
    private function language(array $defaults): string
    {
        return $this->stringDefault($defaults, 'language', 'en-gb');
    }

    /**
     * @param  array<string, mixed>  $defaults
     */
    private function stringDefault(array $defaults, string $key, string $fallback = ''): string
    {
        $value = $defaults[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : $fallback;
    }

    /**
     * The hosted CARD-page entry path (design §4.1, Open Decision 1): defaults.checkout_init_path
     * ?? the FawryPay-SDK default.
     */
    private function checkoutInitPath(): string
    {
        $configured = $this->config->defaults['checkout_init_path'] ?? null;

        return is_string($configured) && trim($configured) !== '' ? trim($configured) : self::DEFAULT_CHECKOUT_INIT_PATH;
    }

    /**
     * A single per-charge gatewayOptions value coerced to a string ('' when absent/non-scalar).
     */
    private function gatewayOption(FlowContext $ctx, string $key): string
    {
        $value = $ctx->gatewayOptions[$key] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * The 2dp EGP amount STRING used IDENTICALLY in the body and the signature (design §6). For
     * EGP (2-decimal) toMajorUnits already yields "250.00"; routed through amount2dp so the body
     * and pre-image share the single formatter.
     */
    private function amountString(Money $money): string
    {
        return $this->signature->amount2dp($this->toMajorUnits($money));
    }

    /**
     * §1 fast-fail: the credentials are REQUIRED before any build/HTTP. A missing secure_key
     * would fail every signature closed (FawrySignature throws); a missing merchant_code cannot
     * authenticate (Fawry 9901). Caught pre-HTTP so it surfaces as a clear misconfiguration.
     */
    private function assertConfigured(string $operation): void
    {
        $missing = [];
        if ($this->config->merchantCode === '') {
            $missing[] = 'FAWRY_MERCHANT_CODE';
        }
        if ($this->config->secureKey === '') {
            $missing[] = 'FAWRY_SECURE_KEY';
        }

        if ($missing !== []) {
            throw new GatewayConfigurationException(
                sprintf(
                    'Fawry is not configured — set: %s. THE SIGNATURE IS THE AUTH (no bearer token): the '
                    .'merchant_code rides in every body and the secure_key SUFFIXES every request/webhook signature.',
                    implode(', ', $missing),
                ),
                ['gateway' => 'fawry', 'operation' => $operation, 'missing' => $missing],
            );
        }
    }

    /**
     * §1/§6 fast-fail: a non-enabled currency is a MISCONFIGURATION, not a decline.
     */
    private function assertCurrencyEnabled(string $currency, string $operation): void
    {
        if (! $this->config->allowsCurrency($currency)) {
            throw new GatewayConfigurationException(
                sprintf(
                    'Fawry is not enabled for currency [%s] — add it to payments.gateways.fawry.currencies '
                    .'(Fawry is Egypt-domestic; enabled: %s).',
                    $currency,
                    implode('/', $this->config->currencies),
                ),
                ['gateway' => 'fawry', 'currency' => $currency, 'operation' => $operation],
            );
        }
    }

    /**
     * A JSON POST → the decoded 2xx body (after the 200-with-error-body statusCode assert), or
     * the ErrorMapper's package exception on a non-retryable 4xx (transport / 5xx / 429 already
     * became GatewayUnavailableException inside SendsHttpRequests).
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function post(string $url, array $body, array $context): array
    {
        $response = $this->postJson($url, $body);

        if (! $response->successful()) {
            throw $this->errors->map($response->status(), $this->body($response), $context);
        }

        $decoded = $this->body($response);
        $this->assertBodySucceeded($decoded, $context);

        return $decoded;
    }

    /**
     * The 200-with-error-body trap (design §3.7): Fawry embeds a `statusCode` in a 200 body; a
     * value other than 200 is a body-level failure routed EXPLICITLY to the mapper. A body
     * WITHOUT a statusCode is treated as success (the HTTP 2xx already passed).
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $context
     */
    private function assertBodySucceeded(array $body, array $context): void
    {
        $statusCode = $this->str($body['statusCode'] ?? null);
        if ($statusCode !== '' && $statusCode !== self::BODY_SUCCESS) {
            throw $this->errors->map(200, $body, $context);
        }
    }

    /**
     * The integer minor units of an EGP amount STRING via brick/money. '' / over-precise → 0.
     */
    private function minor(string $amount): int
    {
        if ($amount === '') {
            return 0;
        }

        try {
            return Money::of($amount, 'EGP')->minorUnits();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Money::of an EGP amount, guarding a benign precision quirk → null. '' → null.
     */
    private function money(string $amount): ?Money
    {
        if ($amount === '') {
            return null;
        }

        try {
            return Money::of($amount, 'EGP');
        } catch (\Throwable) {
            return null;
        }
    }

    private function moneyMinor(int $minor): Money
    {
        return Money::ofMinor($minor, 'EGP');
    }

    /**
     * Read a return-query value CASE-INSENSITIVELY (design §3.6). '' when absent/non-scalar.
     *
     * @param  array<string, mixed>  $query
     */
    private function queryValue(array $query, string $name): string
    {
        $name = strtolower($name);
        foreach ($query as $key => $value) {
            if (strtolower((string) $key) === $name) {
                return is_scalar($value) ? (string) $value : '';
            }
        }

        return '';
    }

    /**
     * The decoded JSON body of a response, or [] when the body is not a JSON object.
     *
     * @return array<string, mixed>
     */
    private function body(Response $response): array
    {
        /** @var mixed $json */
        $json = $response->json();

        if (! is_array($json)) {
            return [];
        }

        /** @var array<string, mixed> $json */
        return $json;
    }

    private function str(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null || is_array($value)) {
            return '';
        }

        return (string) $value;
    }
}
