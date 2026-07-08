<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentRefund;

/**
 * Module event (refunds): a per-refund row was recorded. Dispatched via
 * DB::afterCommit from the refund write sites (API path + charge.refunded
 * webhook). Not a PaymentEvent — it carries the PaymentRefund, not a
 * PaymentRecord.
 */
final readonly class RefundCreated
{
    public function __construct(
        public PaymentRefund $refund,
    ) {}
}
