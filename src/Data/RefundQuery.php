<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * The input DTO for listing refunds via the refund surface
 * (Contracts\SupportsRefundManagement::listRefunds).
 *
 * $paymentUuid anchors the query to a package payment row; the driver filters
 * the gateway side by whichever of $chargeReference (ch_) / $paymentIntentReference
 * (pi_) is set. $accountId, when present, becomes the Stripe-Account header for a
 * DIRECT-charge listing (dormant in Wave 1). When the 'refunds' schema module is
 * ON the manager hydrates from local PaymentRefund rows instead and never calls
 * this at all.
 */
final readonly class RefundQuery
{
    public function __construct(
        public string $paymentUuid,
        public ?string $chargeReference = null,
        public ?string $paymentIntentReference = null,
        public int $limit = 100,
        public ?string $accountId = null,
    ) {}
}
