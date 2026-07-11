<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * The input DTO for creating a transfer (Contracts\SupportsTransfers::createTransfer,
 * v2.0.0 Wave 5).
 *
 * Moves money from the platform balance to a connected account. $amount +
 * $currency are the transfer's face value; $destinationAccount is the "acct_..."
 * recipient. $sourceTransaction is the OPTIONAL originating charge ("ch_...") that
 * funds the transfer (the SEPARATE charges+transfers model — pairs with the ch_
 * returned by retrieve()); $transferGroup is the OPTIONAL string that ties a set
 * of charges + transfers together (the Wave-4 ->transferGroup() tag).
 *
 * The Stripe-Account header is NEVER set for a transfer — it is issued with the
 * PLATFORM key.
 */
final readonly class TransferRequest
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public Money $amount,
        public string $currency,
        public string $destinationAccount,
        public ?string $sourceTransaction = null,
        public ?string $transferGroup = null,
        public array $metadata = [],
    ) {}
}
