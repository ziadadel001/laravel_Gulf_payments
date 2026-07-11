<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts;

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\TransferQuery;
use Gulf\Payments\Data\TransferRequest;

/**
 * OPTIONAL side-interface (v2.0.0 Wave 5): a driver implements this when the
 * gateway can move money from the PLATFORM balance to a connected account —
 * create / reverse / retrieve / list transfers — beyond the frozen GatewayDriver
 * surface.
 *
 * The FROZEN GatewayDriver contract is UNTOUCHED — the transfer surface rides
 * entirely on this separate interface, instanceof-gated exactly like
 * Contracts\SupportsConnectedAccounts / SupportsPayouts / SupportsRefundManagement.
 * An implementing driver SHOULD requireCapability(Capability::Transfers) at the top
 * of each op so a driver that offers the interface but disclaims the capability
 * fails loudly rather than silently. SeparateChargesAndTransfers rides Transfers
 * (there is no separate capability) — the caller pairs createTransfer's
 * $sourceTransaction + $transferGroup with a prior platform charge.
 *
 * PLATFORM-KEY: every transfer op is issued with the platform key and NO
 * Stripe-Account header (the transfer's `destination` addresses the connected
 * account instead). The ops return the lossless Data\GatewayResponse envelope (the
 * ConnectManager surface re-projects them into Data\Transfer and TransferSync
 * upserts the payment_transfers row).
 */
interface SupportsTransfers
{
    /**
     * Create a transfer from a TransferRequest (platform balance → connected
     * account). Returns the lossless envelope carrying the minted "tr_..." transfer.
     */
    public function createTransfer(TransferRequest $request): GatewayResponse;

    /**
     * Reverse a transfer by its "tr_..." reference, clawing money back to the
     * platform. $amount null reverses the full remaining reversible amount; a
     * non-null $amount reverses partially. Returns the lossless envelope carrying
     * the "trr_..." reversal.
     */
    public function reverseTransfer(string $transferRef, ?Money $amount = null): GatewayResponse;

    /**
     * Retrieve a single transfer by its "tr_..." reference.
     */
    public function retrieveTransfer(string $transferRef): GatewayResponse;

    /**
     * List transfers matching the query. Returns the lossless envelope whose raw
     * payload carries the transfer page (the manager re-wraps it).
     */
    public function listTransfers(TransferQuery $query): GatewayResponse;
}
