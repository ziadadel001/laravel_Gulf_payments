<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * The input DTO for listing a connected account's payouts
 * (Contracts\SupportsPayouts::listPayouts, v2.0.0 Wave 5).
 *
 * $limit caps the page size (Stripe's `limit`); $startingAfter is the cursor for
 * the next page (Stripe's `starting_after`, a prior po_ id), null for the first
 * page. The connected account is passed separately to listPayouts and rides the
 * Stripe-Account header (on the PLATFORM key), so it is NOT carried here.
 */
final readonly class PayoutQuery
{
    public function __construct(
        public int $limit = 20,
        public ?string $startingAfter = null,
    ) {}
}
