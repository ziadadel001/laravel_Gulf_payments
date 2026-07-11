<?php

declare(strict_types=1);

namespace Gulf\Payments\Concerns;

use Gulf\Payments\ConnectManager;
use Gulf\Payments\Data\ConnectAccountRequest;
use Gulf\Payments\Data\ConnectedAccount;
use Gulf\Payments\Enums\AccountType;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\PaymentConnectedAccount;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Database\Eloquent\Model;

/**
 * The connected-account trait for a seller/vendor model (User / Team / ...): the
 * same owner referenced by PaymentConnectedAccount::owner().
 *
 * v2.0.0 Wave 3 (Connect ACCOUNTS). It resolves the owner's per-gateway/per-tenant
 * Stripe Connect "acct_..." identity from the payment_connected_accounts owner
 * morph (owner_type, owner_id) scoped to the current tenant, and delegates the
 * create to ConnectManager (N3), which routes the persist through the sole writer
 * ConnectedAccountSync.
 *
 * The gateway defaults to the configured default gateway and the tenant to the
 * bound TenantResolver's current tenant (null single-tenant), both via
 * GatewayManager — mirroring Concerns\HasGatewayCustomer.
 *
 * MODULE-GUARD (R1 / Wave-2 lesson): the read methods return null when
 * SchemaFeatures::enabled('connected_accounts') is false, so an off-module install
 * never hits a missing table.
 *
 * @mixin Model
 */
trait HasConnectedAccount
{
    /**
     * A read-only Data\ConnectedAccount view of this owner's connected account for
     * $gateway (defaulting to the configured default), or null when the owner has
     * no connected account yet OR the module is off.
     */
    public function asConnectedAccount(?string $gateway = null): ?ConnectedAccount
    {
        $gateway ??= $this->defaultGatewayName();

        $row = $this->resolveConnectedAccount($gateway, $this->currentTenantId());

        if ($row === null) {
            return null;
        }

        $requirements = is_array($row->requirements) ? $row->requirements : [];
        $raw = is_array($row->raw) ? $row->raw : [];

        return new ConnectedAccount(
            reference: $row->gateway_reference,
            type: AccountType::tryFrom((string) $row->type) ?? AccountType::Express,
            chargesEnabled: (bool) $row->charges_enabled,
            payoutsEnabled: (bool) $row->payouts_enabled,
            detailsSubmitted: (bool) $row->details_submitted,
            requirements: $requirements,
            disabledReason: $row->disabled_reason,
            raw: $raw,
        );
    }

    /**
     * Create a Stripe Connect account for this owner and return the driver
     * Data\ConnectedAccount. Delegates to ConnectManager::createAccount, which
     * carries the owner morph binding and routes the persist through
     * ConnectedAccountSync.
     */
    public function createConnectedAccount(AccountType $type, ?string $gateway = null): ConnectedAccount
    {
        /** @var ConnectManager $connect */
        $connect = app(ConnectManager::class);

        return $connect->createAccount(new ConnectAccountRequest(
            type: $type,
            owner: $this,
        ));
    }

    /**
     * This owner's "acct_..." for $gateway, or null when none exists yet OR the
     * module is off.
     */
    public function connectedAccountReference(?string $gateway = null): ?string
    {
        $gateway ??= $this->defaultGatewayName();

        return $this->resolveConnectedAccount($gateway, $this->currentTenantId())?->gateway_reference;
    }

    /**
     * The owner's PaymentConnectedAccount row for a gateway/tenant, or null.
     * Tenant-scoped (where('tenant_id', null) resolves to IS NULL in Laravel).
     *
     * Degrades to null when the connected_accounts module is off (table absent)
     * so the read methods never raise a missing-table error — mirroring how
     * HasGatewayCustomer's local reads degrade.
     */
    private function resolveConnectedAccount(string $gateway, ?string $tenantId): ?PaymentConnectedAccount
    {
        if (! app(SchemaFeatures::class)->enabled('connected_accounts')) {
            return null;
        }

        return PaymentConnectedAccount::query()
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
