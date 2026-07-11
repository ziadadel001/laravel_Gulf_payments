<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

use Illuminate\Database\Eloquent\Model;

/**
 * The value Concerns\HasGatewayCustomer::asGatewayCustomer() returns: a minimal
 * carrier binding an application model to its gateway customer identity.
 *
 * $gateway is the resolved gateway name; $reference is the "cus_..." id (null
 * when the owner has no gateway customer yet — createOrGet has not run);
 * $owner is the owning Eloquent model (null when constructed reference-first);
 * $tenantId scopes the lookup in a multi-tenant install (null single-tenant).
 */
final readonly class CustomerContext
{
    public function __construct(
        public string $gateway,
        public ?string $reference = null,
        public ?Model $owner = null,
        public ?string $tenantId = null,
    ) {}
}
