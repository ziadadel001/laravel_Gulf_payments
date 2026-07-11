<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentRefund;

/**
 * Module event (refunds): an individual refund reached the `failed` status.
 *
 * Dispatched via DB::afterCommit by the refund write sites — the
 * Payments::refunds() API path and Services\RefundSync::syncLifecycle on
 * refund.failed / charge.refund.updated(status=failed). When the module is on,
 * a failed refund also triggers the RATIFIED reversal recompute (the parent
 * payment's amount_refunded is decremented back through the transitioner), so a
 * listener on this event observes a durable row whose failure has already been
 * reconciled against the ledger.
 *
 * Not a PaymentEvent — it carries the PaymentRefund, not a PaymentRecord.
 */
final readonly class RefundFailed
{
    public function __construct(
        public PaymentRefund $refund,
    ) {}
}
