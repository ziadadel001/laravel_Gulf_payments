<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Data\Money;
use Gulf\Payments\Models\PaymentTransfer;

/**
 * Module event (transfers): a transfer was reversed (fully or partially).
 * Dispatched via DB::afterCommit by Services\TransferSync ONLY on a genuine
 * reversal increase (amount_reversed grew), derived from the locked
 * before-snapshot inside the upsert so a redelivered transfer.reversed /
 * transfer.updated does not refire. Carries the PaymentTransfer row plus the
 * DELTA that was reversed in this transition (not the cumulative total), so a
 * partial-then-full reversal fires twice with each incremental amount. NEVER
 * implies a payment mutation (§5.4 — transfer.* is a pure upsert).
 */
final readonly class TransferReversed
{
    public function __construct(
        public PaymentTransfer $transfer,
        public Money $reversedAmount,
    ) {}
}
