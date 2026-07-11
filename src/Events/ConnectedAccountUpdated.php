<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentConnectedAccount;

/**
 * Module event (connected_accounts): an existing connected-account row was
 * upserted. Dispatched via DB::afterCommit by ConnectedAccountSync on every
 * converging write to an existing row (each account.updated after the first, or
 * an API retrieve/sync). Carries the PaymentConnectedAccount.
 */
final readonly class ConnectedAccountUpdated
{
    public function __construct(
        public PaymentConnectedAccount $account,
    ) {}
}
