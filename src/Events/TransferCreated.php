<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentTransfer;

/**
 * Module event (transfers): a transfer row was first recorded. Dispatched via
 * DB::afterCommit by Services\TransferSync on a genuine INSERT (the API
 * ConnectManager transfer op or the first transfer.created connect webhook).
 * Not a PaymentEvent — it carries the PaymentTransfer row, not a PaymentRecord,
 * and NEVER implies a payment mutation (§5.4).
 */
final readonly class TransferCreated
{
    public function __construct(
        public PaymentTransfer $transfer,
    ) {}
}
