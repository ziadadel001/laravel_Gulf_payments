<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentRefund;

/**
 * Module event (refunds): an individual refund reached the `succeeded` status.
 *
 * Dispatched via DB::afterCommit by the refund write sites — the
 * Payments::refunds() API path (Contracts\SupportsRefundManagement::createRefund)
 * and Services\RefundSync::syncLifecycle on refund.updated/created(status=succeeded).
 * Idempotent across those converging paths: it fires when the row's status
 * actually transitions TO succeeded, not on every observation.
 *
 * Not a PaymentEvent — it carries the PaymentRefund, not a PaymentRecord. The
 * payment-level PaymentSucceeded / PaymentPartiallyRefunded still fire from the
 * PaymentTransitioner for the parent ledger; this is the refund-grained signal.
 */
final readonly class RefundSucceeded
{
    public function __construct(
        public PaymentRefund $refund,
    ) {}
}
