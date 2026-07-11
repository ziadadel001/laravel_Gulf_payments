<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * The input DTO for listing Connect accounts
 * (Contracts\SupportsConnectedAccounts::listAccounts, v2.0.0 Wave 3).
 *
 * $limit caps the page size (Stripe's `limit`); $startingAfter is the cursor for
 * the next page (Stripe's `starting_after`, a prior acct_ id), null for the first
 * page. When the connected_accounts schema module is ON the ConnectManager lists
 * LOCAL-FIRST from PaymentConnectedAccount rows and never calls this at all.
 */
final readonly class ConnectAccountQuery
{
    public function __construct(
        public int $limit = 20,
        public ?string $startingAfter = null,
    ) {}
}
