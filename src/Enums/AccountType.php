<?php

declare(strict_types=1);

namespace Gulf\Payments\Enums;

/**
 * The Stripe Connect account-type vocabulary (v2.0.0 Wave 3: connected accounts).
 *
 * Maps 1:1 onto Stripe's `accounts.create` `type` values. It selects who owns the
 * onboarding / dashboard / requirements experience:
 * - Express: platform-managed onboarding + a Stripe-hosted Express dashboard
 *   (the login-link surface); the first-class default for marketplaces.
 * - Standard: the connected user owns a full Stripe dashboard; the platform only
 *   creates + links for onboarding.
 * - Custom: the platform owns everything (no Stripe dashboard); requirements are
 *   surfaced to the platform to resolve.
 */
enum AccountType: string
{
    case Express = 'express';
    case Standard = 'standard';
    case Custom = 'custom';
}
