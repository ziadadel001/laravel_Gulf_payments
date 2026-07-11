<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

use Gulf\Payments\Enums\RefundReason;

/**
 * The input DTO for the enriched refund surface (Contracts\SupportsRefundManagement).
 *
 * A refund targets EXACTLY ONE of a payment intent (pi_) or a charge (ch_):
 * the constructor asserts that invariant and throws InvalidArgumentException
 * when both or neither is set, rather than deferring to a Stripe 400 (Fable's
 * ratified tightening). $amount null means "the full remaining refundable
 * amount".
 *
 * $idempotencyKey is the row-first uuid7 the RefundManager mints and PERSISTS on
 * the payment_refunds row BEFORE the gateway call (already tenant/acct-namespaced
 * by GatewayManager::effectiveIdempotencyKey when the caller relies on the
 * builder). Forwarded verbatim as Stripe's idempotency_key.
 *
 * $refundApplicationFee / $reverseTransfer / $accountId are the Connect flags —
 * DORMANT in Wave 1 (only reachable via the builder's ->onConnectedAccount()
 * explicit override) and consumed for real by Edge 2. $accountId, when present,
 * becomes the Stripe-Account header for a DIRECT-charge refund.
 */
final readonly class RefundRequest
{
    /**
     * @param  array<string, mixed>  $metadata
     *
     * @throws \InvalidArgumentException when neither or both of
     *                                   $paymentIntentReference / $chargeReference are set.
     */
    public function __construct(
        public ?string $paymentIntentReference = null,
        public ?string $chargeReference = null,
        public ?Money $amount = null,
        public ?RefundReason $reason = null,
        public string $idempotencyKey = '',
        public bool $refundApplicationFee = false,
        public bool $reverseTransfer = false,
        public ?string $accountId = null,
        public array $metadata = [],
    ) {
        $hasIntent = $paymentIntentReference !== null && $paymentIntentReference !== '';
        $hasCharge = $chargeReference !== null && $chargeReference !== '';

        if ($hasIntent === $hasCharge) {
            throw new \InvalidArgumentException(
                'RefundRequest must target EXACTLY ONE of a payment intent (pi_) or a charge (ch_); '
                .($hasIntent ? 'both were provided.' : 'neither was provided.'),
            );
        }
    }
}
