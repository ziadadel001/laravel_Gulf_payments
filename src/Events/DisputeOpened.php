<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentDispute;

/**
 * Module event (disputes): a chargeback was opened (charge.dispute.created).
 * Dispatched via DB::afterCommit by DisputeSync. Carries the PaymentDispute row.
 */
final readonly class DisputeOpened
{
    public function __construct(
        public PaymentDispute $dispute,
    ) {}
}
