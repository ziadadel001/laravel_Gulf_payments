<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

use Gulf\Payments\Enums\AccountType;
use Illuminate\Database\Eloquent\Model;

/**
 * The input DTO for creating a Connect account
 * (Contracts\SupportsConnectedAccounts::createAccount, v2.0.0 Wave 3).
 *
 * $type selects the Express / Standard / Custom onboarding model. $country is the
 * account's ISO country (null lets the gateway default); $email is the account
 * holder's contact (null when collected during onboarding). $requestedCapabilities
 * are the Stripe capability keys requested at creation — defaults to the
 * marketplace baseline ['card_payments','transfers'] — each mapped to
 * ['requested' => true] by the driver.
 *
 * $owner is the OPTIONAL owning Eloquent model (the seller/vendor) recorded on the
 * morph when the connected_accounts module is on; null for a bare create.
 * $metadata is forwarded verbatim as Stripe metadata.
 */
final readonly class ConnectAccountRequest
{
    /**
     * @param  list<string>  $requestedCapabilities
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public AccountType $type,
        public ?string $country = null,
        public ?string $email = null,
        public array $requestedCapabilities = ['card_payments', 'transfers'],
        public ?Model $owner = null,
        public array $metadata = [],
    ) {}
}
