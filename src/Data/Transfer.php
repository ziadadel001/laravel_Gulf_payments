<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * The normalized return DTO for a transfer (v2.0.0 Wave 5).
 *
 * The value the ConnectManager surface returns from transfer/reverseTransfer/
 * retrieveTransfer and the projection TransferSync upserts a PaymentTransfer row
 * from.
 *
 * $reference is the tr_ id. $amount is the transfer's face value; $amountReversed
 * is the running total clawed back by transfer reversals (0 until the first
 * reversal — the delta TransferReversed carries). $destinationAccount is the
 * "acct_..." recipient. $transferGroup is the optional group tag; $sourceTransaction
 * is the optional funding charge ("ch_...", the SEPARATE charges+transfers model).
 * $status mirrors Stripe's transfer status when present. $raw is the lossless
 * gateway payload (redacted before it is ever logged/stored).
 */
final readonly class Transfer
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $reference,
        public Money $amount,
        public Money $amountReversed,
        public string $destinationAccount,
        public ?string $transferGroup,
        public ?string $sourceTransaction,
        public ?string $status,
        public array $raw,
    ) {}
}
