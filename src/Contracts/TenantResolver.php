<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts;

/**
 * Optional multi-tenant seam. When configured via
 * config('payments.tenancy.resolver'), the manager consults this to key
 * resolved drivers (and their credentials) per request. null / unbound selects
 * the single-tenant fast path.
 */
interface TenantResolver
{
    /**
     * The current tenant identifier, or null when unscoped / single-tenant.
     */
    public function currentTenantId(): ?string;

    /**
     * Per-tenant credential/config overrides merged over a gateway's base
     * config before the driver is constructed. Empty array = no overrides.
     *
     * @return array<string, mixed>
     */
    public function gatewayConfig(string $gateway, ?string $tenantId): array;
}
