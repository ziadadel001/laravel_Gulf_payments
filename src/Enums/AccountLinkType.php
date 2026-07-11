<?php

declare(strict_types=1);

namespace Gulf\Payments\Enums;

/**
 * The Stripe Connect account-link vocabulary (v2.0.0 Wave 3: connected accounts).
 *
 * Maps 1:1 onto Stripe's `accountLinks.create` `type` values. It selects which
 * single-use, short-lived hosted flow the generated link opens:
 * - AccountOnboarding: the initial onboarding flow (collect requirements).
 * - AccountUpdate: re-open onboarding to update an already-onboarded account.
 *
 * Login links (the Express dashboard) are a SEPARATE surface (createLoginLink)
 * and are NOT modeled here.
 */
enum AccountLinkType: string
{
    case AccountOnboarding = 'account_onboarding';
    case AccountUpdate = 'account_update';
}
