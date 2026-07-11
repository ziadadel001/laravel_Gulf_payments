<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * The input DTO for updating a Connect account
 * (Contracts\SupportsConnectedAccounts::updateAccount, v2.0.0 Wave 3).
 *
 * Every field is nullable and OMITTED from the gateway call when null, so an
 * update carries only the fields the caller actually changed:
 * - $email: the account holder's contact email.
 * - $businessProfile: the Stripe `business_profile` sub-object bits (e.g. url, mcc,
 *   name, support_email) forwarded verbatim.
 * - $requestedCapabilities: capability keys to (re)request, each mapped to
 *   ['requested' => true] by the driver.
 * - $metadata: metadata to merge onto the account.
 *
 * The account TYPE is immutable in Stripe and is intentionally NOT updatable here.
 */
final readonly class ConnectAccountUpdate
{
    /**
     * @param  array<string, mixed>  $businessProfile
     * @param  list<string>|null  $requestedCapabilities
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public ?string $email = null,
        public array $businessProfile = [],
        public ?array $requestedCapabilities = null,
        public array $metadata = [],
    ) {}
}
