<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

use Gulf\Payments\Enums\PaymentStatus;

/**
 * The normalized outcome of a refund primitive call.
 *
 * $status reflects the resulting payment status (PartiallyRefunded or Refunded
 * — decided by the amount ledger, not this call alone), and $amountRefunded is
 * the new cumulative refunded total the ledger should record.
 */
final readonly class RefundResult
{
    public function __construct(
        public string $gatewayReference,
        public string $refundReference,
        public Money $amountRefunded,
        public PaymentStatus $status,
        public GatewayResponse $raw = new GatewayResponse,
    ) {}
}
