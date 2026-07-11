<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Data\Money;

/**
 * Module event (fees / connect): an application fee was refunded on a connected
 * charge. Dispatched via DB::afterCommit by the application-fee-refund op after
 * the payment_fees.refunded_amount write (Edge 2 is the SINGLE OWNER of this
 * event AND that column — Edge 1 records fr_/trr_ as 1:1 attributes on the
 * refund row, so there is no double bookkeeping).
 *
 * Carries the gateway references and the refunded amount rather than an Eloquent
 * row so it is dispatchable whether or not the fees module persisted a fee row
 * (a fee row only exists once harvested):
 *  - $applicationFeeReference — the Stripe application fee "fee_..." refunded;
 *  - $refundReference        — the application-fee-refund "fr_..." created;
 *  - $amount                 — the amount refunded.
 */
final readonly class ApplicationFeeRefunded
{
    public function __construct(
        public string $applicationFeeReference,
        public string $refundReference,
        public Money $amount,
    ) {}
}
