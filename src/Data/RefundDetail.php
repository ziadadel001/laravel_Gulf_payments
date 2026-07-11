<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

use Gulf\Payments\Enums\RefundReason;
use Gulf\Payments\Enums\RefundStatus;

/**
 * The enriched return DTO of the refund surface (Contracts\SupportsRefundManagement).
 *
 * Distinct from the BYTE-FROZEN Data\RefundResult (which the legacy primitive
 * path returns): this carries the refund's OWN identity (re_) and full
 * lifecycle — status, reason, failure reason — plus the 1:1 Connect attributes
 * (application_fee_refund fr_, transfer_reversal trr_/source_transfer_reversal,
 * connectedAccountId) that ride on the refund row rather than in their own
 * tables. $gatewayReference is the parent payment's pi_ so a RefundDetail keys
 * back to its payment; $raw is the lossless gateway envelope.
 */
final readonly class RefundDetail
{
    public function __construct(
        public string $refundReference,
        public string $gatewayReference,
        public ?string $chargeReference,
        public Money $amount,
        public RefundStatus $status,
        public ?RefundReason $reason,
        public ?string $failureReason,
        public ?string $applicationFeeRefund,
        public ?string $transferReversal,
        public ?string $connectedAccountId,
        public GatewayResponse $raw = new GatewayResponse,
    ) {}
}
