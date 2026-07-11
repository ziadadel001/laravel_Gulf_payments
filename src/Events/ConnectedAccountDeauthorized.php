<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentConnectedAccount;

/**
 * Module event (connected_accounts): a connected account revoked the platform's
 * OAuth access (account.application.deauthorized). Dispatched via DB::afterCommit
 * by ConnectedAccountSync ONCE, when a live row's deauthorized_at is first
 * stamped; a redelivery of the same deauthorization is a no-op. Carries the
 * PaymentConnectedAccount.
 */
final readonly class ConnectedAccountDeauthorized
{
    public function __construct(
        public PaymentConnectedAccount $account,
    ) {}
}
