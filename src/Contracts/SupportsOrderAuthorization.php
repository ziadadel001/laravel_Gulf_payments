<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts;

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;

/**
 * OPTIONAL side-interface (v2.5.0, Tamara): a driver implements this when the
 * gateway's lifecycle contains a post-approval MERCHANT-authorisation step that
 * must be fired as an OUTBOUND COMMAND in reaction to a webhook (Tamara: the
 * customer finishes the hosted flow → `order_approved` → the merchant must
 * `POST /orders/{order_id}/authorise` within 72h or the order wedges at
 * `approved` and expires, uncapturable).
 *
 * The FROZEN GatewayDriver contract is UNTOUCHED. This is the same kind of
 * instanceof-gated seam as Contracts\SupportsReturnConfirmation
 * (WebhookController::return) and Contracts\SupportsConnectedAccountScoping
 * (ReconcilePendingPayments) — it gets NO Capability case: appending one would
 * force a driver whose supports() is a blanket `return true` (StripeGateway) to
 * silently CLAIM this capability it does not implement, the exact class of
 * dishonesty the package forbids. The `instanceof` check is the only gate.
 *
 * The reactor that drives this — Listeners\AuthorizeApprovedOrder, a generic,
 * config-gated, post-commit QUEUED listener on the EXISTING PaymentProcessing
 * event — calls authorizeOrder() as a PURE side-effect. A future BNPL with the
 * same shape reuses the whole seam by implementing this one method.
 *
 * ── The idempotent-tolerance + no-local-write contract (load-bearing) ─────────
 * authorizeOrder() is an OUTBOUND COMMAND primitive — it NEVER writes the local
 * ledger. State progression (Processing → RequiresCapture) arrives SOLELY via the
 * gateway's own later webhook / retrieve() reconciliation, so the webhook remains
 * the single ledger applier and PaymentAuthorized is emitted exactly once
 * (deterministically). It MUST also tolerate repeated invocation:
 *   - an already-authorised / no-longer-authorisable order MUST surface as a
 *     NON-retryable PaymentDeclinedException (the caller treats decline-class as
 *     benign-final and does NOT retry) — never corrupt state, never a hard error;
 *   - a transport / 5xx failure MUST surface as a retryable
 *     GatewayUnavailableException (the queued caller retries per its backoff).
 */
interface SupportsOrderAuthorization
{
    /**
     * Fire the gateway's post-approval merchant-authorisation step for
     * $gatewayReference (Tamara: POST /orders/{order_id}/authorise). An OUTBOUND
     * COMMAND — it writes NOTHING to the local ledger. See the class docblock for
     * the idempotent-tolerance / retry contract.
     *
     * @throws PaymentDeclinedException already-authorised / no-longer-authorisable (benign, no retry)
     * @throws GatewayUnavailableException transport / 5xx (retryable)
     */
    public function authorizeOrder(string $gatewayReference): GatewayResponse;
}
