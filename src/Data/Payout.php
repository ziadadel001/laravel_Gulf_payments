<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * The normalized return DTO for a payout (v2.0.0 Wave 5).
 *
 * The value the ConnectManager surface returns from createPayout/retrievePayout
 * and the projection PayoutSync upserts a PaymentPayout row from.
 *
 * $reference is the po_ id. $amount is the payout's face value. $status mirrors
 * Stripe's payout status when present. $connectedAccountId is the "acct_..." the
 * payout was issued on behalf of (set for a connected payout, null for a platform
 * payout) — the guarded column PayoutSync writes to distinguish the two. $raw is
 * the lossless gateway payload (redacted before it is ever logged/stored).
 */
final readonly class Payout
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $reference,
        public Money $amount,
        public ?string $status,
        public ?string $connectedAccountId,
        public array $raw,
    ) {}
}
