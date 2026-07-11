<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * The normalized return DTO for an application-fee refund (v2.0.0 Wave 5).
 *
 * The value the ConnectManager surface returns from refundApplicationFee; Edge 2
 * OWNS the ApplicationFeeRefunded event + the payment_fees.refunded_amount write
 * derived from it (Edge 1 records fr_ only as a 1:1 attribute on the refund row —
 * no double bookkeeping).
 *
 * $reference is the fr_ id (Stripe's fee_refund). $applicationFee is the parent
 * application fee's fee_ id. $amount is the amount clawed back. $raw is the
 * lossless gateway payload (redacted before it is ever logged/stored).
 */
final readonly class ApplicationFeeRefund
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $reference,
        public string $applicationFee,
        public Money $amount,
        public array $raw,
    ) {}
}
