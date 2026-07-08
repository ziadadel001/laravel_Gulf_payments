<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentDispute;

/**
 * Module event (disputes): a dispute reached a terminal outcome
 * (won | lost | warning_closed) via charge.dispute.closed. Dispatched via
 * DB::afterCommit by DisputeSync. Carries the PaymentDispute row.
 */
final readonly class DisputeClosed
{
    public function __construct(
        public PaymentDispute $dispute,
    ) {}
}
