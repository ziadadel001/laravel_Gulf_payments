<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

use Gulf\Payments\Enums\AccountLinkType;

/**
 * The return DTO of the account-link surface
 * (Contracts\SupportsConnectedAccounts::createAccountLink / createLoginLink,
 * v2.0.0 Wave 3).
 *
 * $url is the single-use, short-lived hosted URL to redirect the user to.
 * $expiresAt is the link's expiry (null for a login link, which carries no
 * expiry). $type records which flow this link opens (AccountOnboarding /
 * AccountUpdate); a login link reuses AccountLinkType for its shape but is a
 * distinct Express-dashboard surface.
 *
 * NEVER persisted — an account link is a transient redirect target.
 */
final readonly class AccountLink
{
    public function __construct(
        public string $url,
        public ?\DateTimeInterface $expiresAt,
        public AccountLinkType $type,
    ) {}
}
