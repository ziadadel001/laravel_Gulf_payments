<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * The input DTO for listing transfers (Contracts\SupportsTransfers::listTransfers,
 * v2.0.0 Wave 5).
 *
 * $destinationAccount filters to a single "acct_..." recipient (Stripe's
 * `destination`); $transferGroup filters to one transfer group. $limit caps the
 * page size (Stripe's `limit`); $startingAfter is the cursor for the next page
 * (Stripe's `starting_after`, a prior tr_ id), null for the first page. Every
 * transfer op is issued with the PLATFORM key and NO Stripe-Account header.
 */
final readonly class TransferQuery
{
    public function __construct(
        public ?string $destinationAccount = null,
        public ?string $transferGroup = null,
        public int $limit = 20,
        public ?string $startingAfter = null,
    ) {}
}
