<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentConnectedAccount;

/**
 * Module event (connected_accounts): a connected account became restricted —
 * its requirements moved to past_due OR a requirements.disabled_reason became
 * non-null (before->after). Dispatched via DB::afterCommit by
 * ConnectedAccountSync only on that transition, so a redelivered/steady-state
 * account.updated does not refire. Carries the PaymentConnectedAccount.
 */
final readonly class ConnectedAccountRestricted
{
    public function __construct(
        public PaymentConnectedAccount $account,
    ) {}
}
