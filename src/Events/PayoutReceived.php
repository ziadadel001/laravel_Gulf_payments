<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentPayout;

/**
 * Module event (payouts): a gateway settlement row was recorded/updated from a
 * payout webhook. Dispatched via DB::afterCommit by the payout write site.
 * Carries the PaymentPayout row.
 */
final readonly class PayoutReceived
{
    public function __construct(
        public PaymentPayout $payout,
    ) {}
}
