<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentRefund;

/**
 * Module event (refunds): an individual refund was canceled.
 *
 * Only a `requires_action` refund is cancelable (Stripe rejects canceling a
 * pending refund); the Payments::refunds()->cancel() manager op enforces that
 * precondition before it ever calls the gateway. Dispatched via DB::afterCommit
 * by that API path and by Services\RefundSync::syncLifecycle on
 * refund.updated(status=canceled). Like a failed refund, a cancel triggers the
 * reversal recompute when the module is on, so the parent ledger is decremented
 * back through the transitioner before this fires.
 *
 * Not a PaymentEvent — it carries the PaymentRefund, not a PaymentRecord.
 */
final readonly class RefundCanceled
{
    public function __construct(
        public PaymentRefund $refund,
    ) {}
}
