<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentDispute;

/**
 * Module event (disputes): a dispute's evidence deadline is approaching.
 * Dispatched by the RemindDisputeEvidence sweep job so no team misses a
 * response window. Carries the PaymentDispute row.
 */
final readonly class DisputeEvidenceDue
{
    public function __construct(
        public PaymentDispute $dispute,
    ) {}
}
