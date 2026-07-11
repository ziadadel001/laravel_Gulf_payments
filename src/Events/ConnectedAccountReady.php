<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentConnectedAccount;

/**
 * Module event (connected_accounts): a connected account became fully usable —
 * charges_enabled && payouts_enabled flipped false->true. Dispatched via
 * DB::afterCommit by ConnectedAccountSync EXACTLY ONCE, derived from the
 * before->after compare inside the upsert (NO marker column); event-id dedupe at
 * the webhook layer plus that compare make redelivery safe, so this never fires
 * on a later account.updated where the account was already ready. Carries the
 * PaymentConnectedAccount.
 */
final readonly class ConnectedAccountReady
{
    public function __construct(
        public PaymentConnectedAccount $account,
    ) {}
}
