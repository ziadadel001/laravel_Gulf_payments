<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * The input DTO for listing application fees
 * (Contracts\SupportsPayouts::listApplicationFees, v2.0.0 Wave 5).
 *
 * $charge filters to a single originating charge ("ch_..."); $limit caps the page
 * size (Stripe's `limit`); $startingAfter is the cursor for the next page
 * (Stripe's `starting_after`, a prior fee_ id), null for the first page.
 * Application fees are read with the PLATFORM key (no Stripe-Account header).
 */
final readonly class ApplicationFeeQuery
{
    public function __construct(
        public ?string $charge = null,
        public int $limit = 20,
        public ?string $startingAfter = null,
    ) {}
}
