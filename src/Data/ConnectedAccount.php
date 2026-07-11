<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

use Gulf\Payments\Enums\AccountType;

/**
 * The normalized return DTO for a Connect account (v2.0.0 Wave 3).
 *
 * The value the ConnectManager surface returns from create/retrieve/update/sync
 * and the projection ConnectedAccountSync upserts a PaymentConnectedAccount row
 * from.
 *
 * $reference is the acct_ id. $type is the onboarding model. The three booleans
 * mirror Stripe's account flags: $chargesEnabled / $payoutsEnabled gate money
 * movement (their false→true flip is what fires ConnectedAccountReady exactly
 * once), $detailsSubmitted signals onboarding completion. $requirements is the
 * Stripe `requirements` sub-object (currently_due / past_due / etc.);
 * $disabledReason is Stripe's `requirements.disabled_reason` (null when enabled).
 * $raw is the lossless gateway envelope (redacted before it is ever logged/stored).
 */
final readonly class ConnectedAccount
{
    /**
     * @param  array<string, mixed>  $requirements
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $reference,
        public AccountType $type,
        public bool $chargesEnabled,
        public bool $payoutsEnabled,
        public bool $detailsSubmitted,
        public array $requirements,
        public ?string $disabledReason,
        public array $raw,
    ) {}
}
