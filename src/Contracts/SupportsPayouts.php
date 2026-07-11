<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts;

use Gulf\Payments\Data\ApplicationFeeQuery;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\PayoutQuery;

/**
 * OPTIONAL side-interface (v2.0.0 Wave 5): a driver implements this when the
 * gateway can pay out a connected account's balance to its bank — create / list /
 * retrieve payouts — and refund/list the platform's application fees, beyond the
 * frozen GatewayDriver surface.
 *
 * The FROZEN GatewayDriver contract is UNTOUCHED — the payout surface rides
 * entirely on this separate interface, instanceof-gated exactly like
 * Contracts\SupportsConnectedAccounts / SupportsTransfers / SupportsRefundManagement.
 * An implementing driver SHOULD requireCapability(Capability::Payouts) at the top
 * of each op so a driver that offers the interface but disclaims the capability
 * fails loudly rather than silently.
 *
 * SCOPING: the payout ops act on a CONNECTED account, so each carries the
 * "acct_..." reference and rides the Stripe-Account header on the PLATFORM key
 * (the header always rides the platform key). The application-fee ops
 * (refundApplicationFee / listApplicationFees) are PLATFORM-scoped — no
 * Stripe-Account header — since application fees live on the platform. All ops
 * return the lossless Data\GatewayResponse envelope (the ConnectManager surface
 * re-projects them into Data\Payout / Data\ApplicationFeeRefund; PayoutSync upserts
 * the acct-scoped payment_payouts row).
 */
interface SupportsPayouts
{
    /**
     * Create a payout of the connected account's balance to its bank. Returns the
     * lossless envelope carrying the minted "po_..." payout.
     */
    public function createPayout(string $connectedAccountRef, Money $amount): GatewayResponse;

    /**
     * List a connected account's payouts matching the query. Returns the lossless
     * envelope whose raw payload carries the payout page (the manager re-wraps it).
     */
    public function listPayouts(string $connectedAccountRef, PayoutQuery $query): GatewayResponse;

    /**
     * Retrieve a single payout by its "po_..." reference, scoped to the connected
     * account.
     */
    public function retrievePayout(string $connectedAccountRef, string $payoutRef): GatewayResponse;

    /**
     * Refund an application fee by its "fee_..." reference (PLATFORM-scoped, no
     * Stripe-Account header). $amount null refunds the full remaining refundable
     * fee; a non-null $amount refunds partially. Returns the lossless envelope
     * carrying the "fr_..." fee refund.
     */
    public function refundApplicationFee(string $applicationFeeRef, ?Money $amount = null): GatewayResponse;

    /**
     * List application fees matching the query (PLATFORM-scoped). Returns the
     * lossless envelope whose raw payload carries the fee page (the manager
     * re-wraps it).
     */
    public function listApplicationFees(ApplicationFeeQuery $query): GatewayResponse;
}
