<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentConnectedAccount;

/**
 * Module event (connected_accounts): a connected-account row was first recorded.
 * Dispatched via DB::afterCommit by ConnectedAccountSync on a genuine INSERT
 * (the API create path or the first account.updated connect webhook). Not a
 * PaymentEvent — it carries the PaymentConnectedAccount, not a PaymentRecord.
 */
final readonly class ConnectedAccountCreated
{
    public function __construct(
        public PaymentConnectedAccount $account,
    ) {}
}
