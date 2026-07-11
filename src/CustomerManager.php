<?php

declare(strict_types=1);

namespace Gulf\Payments;

use Gulf\Payments\Contracts\ManagesCustomers;
use Gulf\Payments\Data\CustomerProfile;
use Gulf\Payments\Data\CustomerResult;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\PaymentMethodResult;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Exceptions\CustomerException;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Models\PaymentCustomer;
use Gulf\Payments\Models\PaymentMethod;
use Gulf\Payments\Services\CustomerSync;
use Gulf\Payments\Services\VaultSync;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * The v2.0.0 Wave 2 customer sub-manager behind Payments::customers().
 *
 *   Payments::customers()->create($profile, $user);
 *   Payments::customers()->createOrGet($user);
 *   Payments::customers()->attach($cus, $pm);
 *   Payments::customers()->saveCard($user, ['return_url' => ...]);
 *
 * It is a THIN orchestration surface over the OPTIONAL Contracts\ManagesCustomers
 * side-interface (instanceof-gated + Capability::ManageCustomers, the
 * SupportsReturnConfirmation precedent) plus the Services\CustomerSync /
 * Services\VaultSync sole-writer services. The driver layer speaks array shapes
 * for list/search; this surface NEVER leaks them — every list/search/methods op
 * returns an Illuminate\Support\Collection (Fable change 4).
 *
 * PLATFORM-ONLY (v2.0.0): customers are account-local on Stripe, so every
 * ManagesCustomers op is called with a null connectedAccountId; a caller-supplied
 * connected-account context is rejected with a clear error (full Connect-customer
 * support is deferred to v2.1).
 *
 * Local reads (all/search-local/forOwner/paymentMethods) degrade to an empty
 * Collection / null when the owning schema module is off, so an install that has
 * not published the customers/vault modules never queries an absent table.
 */
final class CustomerManager
{
    public function __construct(
        private readonly PaymentManager $manager,
        private readonly GatewayManager $gateways,
        private readonly CustomerSync $customers,
        private readonly VaultSync $vault,
        private readonly SchemaFeatures $schema,
    ) {}

    /**
     * Create a gateway customer from a profile and persist the local mirror
     * (optionally owner-morphed). Returns the enriched CustomerResult.
     */
    public function create(CustomerProfile $profile, ?Model $owner = null, ?string $gateway = null): CustomerResult
    {
        // Fable finding 6: an owner that ALREADY has a mirrored customer must not
        // mint a SECOND gateway customer — that would orphan a cus_ on the gateway
        // and then blow up on the owner-unique local insert. Pre-check BEFORE the
        // gateway call and direct the caller to the idempotent createOrGet()/update()
        // path, so no orphan gateway customer is ever created.
        if ($owner !== null
            && $this->schema->enabled('customers')
            && $this->findOwnerRow($owner, $gateway) !== null) {
            throw CustomerException::ownerAlreadyMapped($this->gatewayName($gateway), $owner->getMorphClass());
        }

        $result = $this->customerDriver($gateway)->createCustomer($profile, null);

        $this->persistCustomer($gateway, $result, $owner);

        return $result;
    }

    /**
     * Retrieve a gateway customer by its cus_ reference (a gateway read).
     */
    public function retrieve(string $reference, ?string $gateway = null): CustomerResult
    {
        return $this->customerDriver($gateway)->retrieveCustomer($reference, null);
    }

    /**
     * Update a gateway customer and re-sync the local mirror.
     */
    public function update(string $reference, CustomerProfile $profile, ?string $gateway = null): CustomerResult
    {
        $result = $this->customerDriver($gateway)->updateCustomer($reference, $profile, null);

        $this->persistCustomer($gateway, $result);

        return $result;
    }

    /**
     * Delete a customer. The LOCAL row is always soft-deleted; with
     * $onGateway=true the (irreversible, subscription-canceling) gateway delete is
     * also issued. Returns a CustomerResult projecting deleted=true.
     */
    public function delete(string $reference, bool $onGateway = false, ?string $gateway = null): CustomerResult
    {
        $gatewayResult = null;

        if ($onGateway) {
            $gatewayResult = $this->customerDriver($gateway)->deleteCustomer($reference, null);
        }

        if ($this->schema->enabled('customers')) {
            $this->customers->syncDeleted($this->gatewayName($gateway), $reference, $this->gateways->currentTenantId());
        }

        return $gatewayResult ?? new CustomerResult(
            reference: $reference,
            email: null,
            name: null,
            phone: null,
            defaultPaymentMethod: null,
            deleted: true,
        );
    }

    /**
     * LOCAL-FIRST list of the local customer mirror rows. $filters applies simple
     * equality on a whitelist of columns (email, owner_type, owner_id,
     * gateway_reference). Returns a Collection of PaymentCustomer models.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, PaymentCustomer>
     */
    public function all(array $filters = [], ?string $gateway = null): Collection
    {
        if (! $this->schema->enabled('customers')) {
            return collect();
        }

        $query = PaymentCustomer::query()
            ->where('gateway', $this->gatewayName($gateway))
            ->where('tenant_id', $this->gateways->currentTenantId());

        foreach (['email', 'owner_type', 'owner_id', 'gateway_reference'] as $column) {
            if (array_key_exists($column, $filters)) {
                $query->where($column, $filters[$column]);
            }
        }

        return $query->orderBy('id')->get();
    }

    /**
     * Search customers. LOCAL-FIRST (a LIKE over the always-present email /
     * gateway_reference columns); with $onGateway=true the driver's Stripe Search
     * is used instead. ALWAYS a Collection (never the driver's array shape):
     * Collection<PaymentCustomer> for the local path, Collection<CustomerResult>
     * for the gateway path.
     *
     * @return Collection<int, PaymentCustomer>|Collection<int, CustomerResult>
     */
    public function search(string $query, bool $onGateway = false, ?string $gateway = null): Collection
    {
        if (! $onGateway) {
            if (! $this->schema->enabled('customers')) {
                return collect();
            }

            $like = '%'.$query.'%';

            return PaymentCustomer::query()
                ->where('gateway', $this->gatewayName($gateway))
                ->where('tenant_id', $this->gateways->currentTenantId())
                ->where(function ($q) use ($like): void {
                    /** @var Builder<PaymentCustomer> $q */
                    $q->where('email', 'like', $like)
                        ->orWhere('gateway_reference', 'like', $like);
                })
                ->orderBy('id')
                ->get();
        }

        $response = $this->customerDriver($gateway)->searchCustomers($query, null, 20, null);

        /** @var list<CustomerResult> $data */
        $data = $response['data'] ?? [];

        return collect($data);
    }

    /**
     * The local CustomerResult for an owner model, or null when none is mirrored.
     */
    public function forOwner(Model $owner, ?string $gateway = null): ?CustomerResult
    {
        $row = $this->findOwnerRow($owner, $gateway);

        return $row === null ? null : $this->resultFromRow($row);
    }

    /**
     * Return the owner's existing customer or create one. Idempotent + race-safe:
     * a deterministic Stripe idempotency key (Fable change 2) —
     * 'customer:<gateway>:<owner-type>:<owner-id>:<tenant>' — dedupes the gateway
     * create, and the owner-scoped local unique + adopt-on-UniqueConstraintViolation
     * dedupes the local row.
     */
    public function createOrGet(Model $owner, ?CustomerProfile $profile = null, ?string $gateway = null): CustomerResult
    {
        $existing = $this->forOwner($owner, $gateway);

        if ($existing !== null) {
            return $existing;
        }

        $name = $this->gatewayName($gateway);
        $tenant = $this->gateways->currentTenantId();
        $idempotencyKey = 'customer:'.$name.':'.$owner->getMorphClass().':'.$owner->getKey().':'.($tenant ?? '');

        // The deterministic key rides in metadata['pkg_idem'] (the same convention
        // the SetupIntent create uses); the StripeGateway maps it to the Stripe
        // request's idempotency key so two concurrent createOrGet calls return the
        // SAME cus_ rather than minting a duplicate gateway customer.
        $profile = $this->withIdempotencyKey($profile ?? new CustomerProfile, $idempotencyKey);

        $result = $this->customerDriver($gateway)->createCustomer($profile, null);

        if ($this->schema->enabled('customers')) {
            try {
                $this->customers->syncFromResult($name, $result, $tenant, $owner);
            } catch (UniqueConstraintViolationException) {
                // A concurrent createOrGet won the owner-unique race — adopt its row.
                $adopted = $this->forOwner($owner, $gateway);

                if ($adopted !== null) {
                    return $adopted;
                }
            }
        }

        return $result;
    }

    /**
     * Attach a payment method to a customer and mirror it into the local vault
     * (populating the card columns, closing the v1 vault-null caveat).
     */
    public function attach(string $customerReference, string $paymentMethodReference, ?string $gateway = null): PaymentMethodResult
    {
        $result = $this->customerDriver($gateway)->attachPaymentMethod($customerReference, $paymentMethodReference, null);

        $this->persistPaymentMethod($gateway, $result);

        return $result;
    }

    /**
     * Detach a payment method from its customer and reflect it in the local vault.
     */
    public function detach(string $paymentMethodReference, ?string $gateway = null): PaymentMethodResult
    {
        $result = $this->customerDriver($gateway)->detachPaymentMethod($paymentMethodReference, null);

        if ($this->schema->enabled('vault')) {
            $this->vault->syncDetached($this->gatewayName($gateway), $paymentMethodReference, $this->gateways->currentTenantId());
        }

        return $result;
    }

    /**
     * List a customer's payment methods. The driver list is upserted through
     * VaultSync (enriching the card columns), then the LOCAL mirror rows are
     * returned as a Collection<PaymentMethod> (Fable change 4 — never the driver
     * array shape). Empty Collection when the vault module is off.
     *
     * @return Collection<int, PaymentMethod>
     */
    public function paymentMethods(string $customerReference, ?string $type = 'card', ?string $gateway = null): Collection
    {
        $results = $this->customerDriver($gateway)->listPaymentMethods($customerReference, $type, null);

        if (! $this->schema->enabled('vault')) {
            return collect();
        }

        $name = $this->gatewayName($gateway);
        $tenant = $this->gateways->currentTenantId();

        $references = [];

        foreach ($results as $paymentMethod) {
            $this->vault->syncAttached($name, $paymentMethod, $tenant);
            $references[] = $paymentMethod->reference;
        }

        if ($references === []) {
            return collect();
        }

        return PaymentMethod::query()
            ->where('gateway', $name)
            ->where('tenant_id', $tenant)
            ->whereIn('gateway_reference', $references)
            ->orderBy('id')
            ->get();
    }

    /**
     * Set a customer's default payment method (Stripe invoice_settings.
     * default_payment_method — the only durable Stripe default). VaultSync mirrors
     * the one-per-customer is_default locally in the same transaction.
     */
    public function setDefault(string $customerReference, string $paymentMethodReference, ?string $gateway = null): CustomerResult
    {
        $result = $this->customerDriver($gateway)->setDefaultPaymentMethod($customerReference, $paymentMethodReference, null);

        $name = $this->gatewayName($gateway);
        $tenant = $this->gateways->currentTenantId();

        if ($this->schema->enabled('vault')) {
            // VaultSync::setDefault finds the vault row by its pm_ and clears its
            // siblings' is_default (one-per-payment_customer) in one transaction.
            $this->vault->setDefault($name, $paymentMethodReference, $tenant);
        }

        // Re-sync the customer mirror so its default_payment_method reflects the change.
        $this->persistCustomer($gateway, $result);

        return $result;
    }

    /**
     * Sugar over Payments::flow('save_card'): tokenize a card for an owner (its
     * cus_ resolved via createOrGet) or a bare cus_ reference. Returns the
     * PendingPayment whose amount-0 save_card row is confirmed client-side
     * (clientSecret / redirect) then completed by the setup_intent.* webhook.
     *
     * $opts keys: currency (the ledger row currency, default 'USD'),
     * payment_method (pm_ to set up), return_url, metadata, idempotency_key.
     *
     * @param  array<string, mixed>  $opts
     */
    public function saveCard(Model|string $ownerOrCustomerRef, array $opts = [], ?string $gateway = null): PendingPayment
    {
        // PLATFORM-ONLY: a connected-account context is not supported for customer
        // ops in v2.0.0 (customers are account-local on Stripe).
        if (isset($opts['connected_account']) || isset($opts['account'])) {
            throw new GatewayConfigurationException(
                'Connected-account customers are not supported in v2.0.0; save_card is platform-only '.
                '(Connect-customer support is deferred to v2.1).',
                ['flow' => 'save_card'],
            );
        }

        $customerReference = $ownerOrCustomerRef instanceof Model
            ? $this->createOrGet($ownerOrCustomerRef, null, $gateway)->reference
            : $ownerOrCustomerRef;

        $currencyOpt = $opts['currency'] ?? null;
        $currency = strtoupper(is_string($currencyOpt) ? $currencyOpt : 'USD');

        // amount 0 — a save_card row never moves money (the manager persists it
        // BEFORE initiate per SPEC §5.4; the SaveCardFlow keeps amount_captured 0).
        $builder = $this->manager->flow('save_card')->charge(Money::ofMinor(0, $currency));

        if ($gateway !== null) {
            $builder->via($gateway);
        }

        $builder->customer($customerReference);

        $paymentMethod = $opts['payment_method'] ?? null;
        if (is_string($paymentMethod)) {
            $builder->paymentMethod($paymentMethod);
        }

        $returnUrl = $opts['return_url'] ?? null;
        if (is_string($returnUrl)) {
            $builder->returnUrl($returnUrl);
        }

        $metadata = $opts['metadata'] ?? null;
        if (is_array($metadata)) {
            /** @var array<string, mixed> $metadata */
            $builder->metadata($metadata);
        }

        $idempotencyKey = $opts['idempotency_key'] ?? null;
        if (is_string($idempotencyKey)) {
            $builder->idempotencyKey($idempotencyKey);
        }

        return $builder->execute();
    }

    // --- internals ----------------------------------------------------------

    /**
     * Resolve the driver and gate it on Contracts\ManagesCustomers +
     * Capability::ManageCustomers. There is no primitive to degrade to (unlike
     * refunds), so an unsupported driver fails with a clear UnsupportedCapability.
     */
    private function customerDriver(?string $gateway): ManagesCustomers
    {
        $driver = $this->gateways->gateway($gateway);

        if (! $driver instanceof ManagesCustomers || ! $driver->supports(Capability::ManageCustomers)) {
            throw UnsupportedCapability::for($this->gatewayName($gateway), Capability::ManageCustomers);
        }

        return $driver;
    }

    /**
     * The effective gateway name used for local persistence keys (explicit name,
     * or the default flow's gateway).
     */
    private function gatewayName(?string $gateway): string
    {
        return $gateway ?? $this->gateways->defaultGatewayName();
    }

    /**
     * Delegate a customer write to the sole-writer CustomerSync (no-op when the
     * customers module is off).
     */
    private function persistCustomer(?string $gateway, CustomerResult $result, ?Model $owner = null): void
    {
        if (! $this->schema->enabled('customers')) {
            return;
        }

        $this->customers->syncFromResult($this->gatewayName($gateway), $result, $this->gateways->currentTenantId(), $owner);
    }

    /**
     * Delegate a payment-method write to the sole-writer VaultSync (no-op when the
     * vault module is off).
     */
    private function persistPaymentMethod(?string $gateway, PaymentMethodResult $result): void
    {
        if (! $this->schema->enabled('vault')) {
            return;
        }

        $this->vault->syncAttached($this->gatewayName($gateway), $result, $this->gateways->currentTenantId());
    }

    private function findOwnerRow(Model $owner, ?string $gateway): ?PaymentCustomer
    {
        if (! $this->schema->enabled('customers')) {
            return null;
        }

        return PaymentCustomer::query()
            ->where('gateway', $this->gatewayName($gateway))
            ->where('tenant_id', $this->gateways->currentTenantId())
            ->where('owner_type', $owner->getMorphClass())
            ->where('owner_id', $owner->getKey())
            ->first();
    }

    /**
     * Hydrate a CustomerResult from a local PaymentCustomer row. The additive
     * name/phone/default_payment_method columns are read via getAttribute so a row
     * from a not-yet-migrated customers table (which lacks them) yields null rather
     * than erroring.
     */
    private function resultFromRow(PaymentCustomer $row): CustomerResult
    {
        $name = $row->getAttribute('name');
        $phone = $row->getAttribute('phone');
        $default = $row->getAttribute('default_payment_method');
        $raw = $row->getAttribute('raw');

        return new CustomerResult(
            reference: (string) $row->gateway_reference,
            email: is_string($row->email) ? $row->email : null,
            name: is_string($name) ? $name : null,
            phone: is_string($phone) ? $phone : null,
            defaultPaymentMethod: is_string($default) ? $default : null,
            deleted: false,
            raw: is_array($raw) ? $raw : [],
        );
    }

    /**
     * Return a copy of the profile carrying the deterministic Stripe idempotency
     * key in metadata['pkg_idem'] (the SetupIntent convention). CustomerProfile is
     * readonly, so this reconstructs it with the merged metadata.
     */
    private function withIdempotencyKey(CustomerProfile $profile, string $key): CustomerProfile
    {
        return new CustomerProfile(
            email: $profile->email,
            name: $profile->name,
            phone: $profile->phone,
            address: $profile->address,
            shippingAddress: $profile->shippingAddress,
            shippingName: $profile->shippingName,
            shippingPhone: $profile->shippingPhone,
            preferredLocales: $profile->preferredLocales,
            defaultPaymentMethod: $profile->defaultPaymentMethod,
            metadata: $profile->metadata + ['pkg_idem' => $key],
        );
    }
}
