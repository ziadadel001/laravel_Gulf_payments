<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts;

use Gulf\Payments\Data\RefundDetail;
use Gulf\Payments\Data\RefundQuery;
use Gulf\Payments\Data\RefundRequest;

/**
 * OPTIONAL side-interface (v2.0.0 Wave 1): a driver implements this when the
 * gateway exposes a first-class refund object with its own identity and
 * lifecycle (create / retrieve / cancel / list), beyond the frozen
 * GatewayDriver::refund() primitive.
 *
 * The FROZEN GatewayDriver contract is UNTOUCHED — the enriched refund surface
 * rides entirely on this separate interface, instanceof-gated exactly like
 * Contracts\SupportsReturnConfirmation. A driver that does NOT implement it
 * DEGRADES to the frozen refund() primitive (RefundManager handles the
 * fallback), which keeps its documented same-amount-partial limitation.
 *
 * An implementing driver SHOULD requireCapability(Capability::RefundManagement)
 * at the top of createRefund() so a driver that offers the interface but
 * disclaims the capability fails loudly rather than silently.
 *
 * cancelRefund() is valid ONLY for a refund whose status is
 * RefundStatus::RequiresAction — Stripe rejects canceling a pending refund. The
 * manager enforces that precondition BEFORE calling here (throwing a clear
 * PaymentException), so this method is never handed a doomed cancel.
 */
interface SupportsRefundManagement
{
    /**
     * Create a refund from a RefundRequest (pi_ XOR ch_, optional partial
     * amount, reason, Connect flags). Returns the enriched RefundDetail.
     */
    public function createRefund(RefundRequest $request): RefundDetail;

    /**
     * Retrieve a single refund by its re_ reference. $accountId, when non-null,
     * is replayed as the Stripe-Account header for a DIRECT-charge refund.
     */
    public function retrieveRefund(string $refundReference, ?string $accountId = null): RefundDetail;

    /**
     * Cancel a requires_action refund by its re_ reference. $accountId, when
     * non-null, is replayed as the Stripe-Account header for a DIRECT-charge
     * refund.
     */
    public function cancelRefund(string $refundReference, ?string $accountId = null): RefundDetail;

    /**
     * List refunds matching the query. Returns a driver-layer array of
     * RefundDetail (the manager wraps it in a Collection at its surface).
     *
     * @return array<int, RefundDetail>
     */
    public function listRefunds(RefundQuery $query): array;
}
