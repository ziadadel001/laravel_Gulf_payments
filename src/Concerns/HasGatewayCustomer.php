<?php

declare(strict_types=1);

namespace Gulf\Payments\Concerns;

use Gulf\Payments\CustomerManager;
use Gulf\Payments\Data\CustomerContext;
use Gulf\Payments\Data\CustomerProfile;
use Gulf\Payments\Data\CustomerResult;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\PaymentCustomer;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Database\Eloquent\Model;

/**
 * The write-aware customer trait for a gateway-customer-owning model
 * (User / Team / ...): the same owner referenced by PaymentCustomer::owner() and
 * read by Concerns\HasPaymentMethods.
 *
 * It resolves the owner's per-gateway/per-tenant "cus_..." identity from the
 * payment_customers owner morph (owner_type, owner_id) scoped to the current
 * tenant, and delegates the create-or-adopt to CustomerManager (N3), which is
 * race-safe via the owner-unique index + adopt-on-UniqueConstraintViolation the
 * Wave-2 migration adds (unique gateway, owner_type, owner_id, tenant_id).
 *
 * The gateway defaults to the configured default gateway and the tenant to the
 * bound TenantResolver's current tenant (null single-tenant), both via
 * GatewayManager — so ->for() semantics stay byte-identical for current installs
 * (builder auto-resolution of the owner's cus_ is a SEPARATE opt-in config flag,
 * payments.customers.auto_resolve).
 *
 * @mixin Model
 */
trait HasGatewayCustomer
{
    /**
     * A read-only carrier of this owner's gateway customer identity for $gateway
     * (defaulting to the configured default). $reference is null when the owner
     * has no gateway customer yet (createOrGet has not run).
     */
    public function asGatewayCustomer(?string $gateway = null): CustomerContext
    {
        $gateway ??= $this->defaultGatewayName();
        $tenantId = $this->currentTenantId();

        return new CustomerContext(
            gateway: $gateway,
            reference: $this->resolveGatewayCustomer($gateway, $tenantId)?->gateway_reference,
            owner: $this,
            tenantId: $tenantId,
        );
    }

    /**
     * Create — or adopt an existing — gateway customer for this owner, returning
     * the driver CustomerResult. Delegates to CustomerManager::createOrGet, which
     * carries the deterministic idempotency key and the owner-unique race guard.
     */
    public function createOrGetGatewayCustomer(?CustomerProfile $profile = null, ?string $gateway = null): CustomerResult
    {
        /** @var CustomerManager $customers */
        $customers = app(CustomerManager::class);

        return $customers->createOrGet($this, $profile, $gateway);
    }

    /**
     * This owner's "cus_..." for $gateway, or null when none is vaulted yet.
     */
    public function gatewayCustomerId(?string $gateway = null): ?string
    {
        $gateway ??= $this->defaultGatewayName();

        return $this->resolveGatewayCustomer($gateway, $this->currentTenantId())?->gateway_reference;
    }

    /**
     * The owner's PaymentCustomer row for a gateway/tenant, or null. Tenant-scoped
     * (whereNull-aware: where('tenant_id', null) resolves to IS NULL in Laravel).
     *
     * Fable finding 7: degrades to null when the customers module is off (table
     * absent) so asGatewayCustomer()/gatewayCustomerId() never raise a missing-table
     * error — mirroring how CustomerManager's local reads degrade.
     */
    private function resolveGatewayCustomer(string $gateway, ?string $tenantId): ?PaymentCustomer
    {
        if (! app(SchemaFeatures::class)->enabled('customers')) {
            return null;
        }

        return PaymentCustomer::query()
            ->where('gateway', $gateway)
            ->where('owner_type', $this->getMorphClass())
            ->where('owner_id', $this->getKey())
            ->where('tenant_id', $tenantId)
            ->first();
    }

    private function defaultGatewayName(): string
    {
        return app(GatewayManager::class)->defaultGatewayName();
    }

    private function currentTenantId(): ?string
    {
        return app(GatewayManager::class)->currentTenantId();
    }
}
