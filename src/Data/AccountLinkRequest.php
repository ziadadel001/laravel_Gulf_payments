<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

use Gulf\Payments\Enums\AccountLinkType;

/**
 * The input DTO for minting a single-use account link
 * (Contracts\SupportsConnectedAccounts::createAccountLink, v2.0.0 Wave 3).
 *
 * $accountReference is the acct_ the link onboards/updates. $refreshUrl is where
 * Stripe sends the user when the (short-lived) link expires or is re-requested;
 * $returnUrl is where the user lands on completion. $type selects the onboarding
 * vs. update flow (defaults to AccountOnboarding). The resulting AccountLink is
 * single-use, short-lived, and NEVER persisted.
 */
final readonly class AccountLinkRequest
{
    public function __construct(
        public string $accountReference,
        public string $refreshUrl,
        public string $returnUrl,
        public AccountLinkType $type = AccountLinkType::AccountOnboarding,
    ) {}
}
