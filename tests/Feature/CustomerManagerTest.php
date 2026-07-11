<?php

declare(strict_types=1);

use Gulf\Payments\Data\Address;
use Gulf\Payments\Data\CustomerProfile;
use Gulf\Payments\Data\CustomerResult;
use Gulf\Payments\Data\PaymentMethodResult;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Events\CustomerCreated;
use Gulf\Payments\Exceptions\CustomerException;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Models\PaymentCustomer;
use Gulf\Payments\Models\PaymentMethod;
use Gulf\Payments\Services\VaultSync;
use Gulf\Payments\Tests\Support\CustomerManagementDriver;
use Gulf\Payments\Tests\Support\CustomerOwner;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Payments::customers() — the Wave-2 customer sub-manager over the OPTIONAL
 * ManagesCustomers side-interface + the CustomerSync/VaultSync sole-writers.
 * Driven by a network-free CustomerManagementDriver so the whole surface runs
 * without Stripe. The customers + vault schema modules are loaded so the local
 * mirror rows are actually written.
 */
beforeEach(function (): void {
    $this->driver = new CustomerManagementDriver;

    config()->set('payments.gateways.custmgmt', ['driver' => CustomerManagementDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'custmgmt');

    $driver = $this->driver;
    Payments::extend('custmgmt', fn () => $driver);

    loadPaymentModule('vault'); // pulls the 'customers' dependency too.

    Schema::create('customer_owners', function ($table): void {
        $table->id();
    });
});

it('creates a gateway customer and persists an owner-morphed local mirror + fires CustomerCreated', function (): void {
    $owner = CustomerOwner::query()->create();

    $fired = null;
    $this->app->make('events')->listen(CustomerCreated::class, function ($e) use (&$fired): void {
        $fired = $e->customer;
    });

    $result = Payments::customers()->create(
        new CustomerProfile(email: 'a@example.test', name: 'Amina', phone: '+96500000000', address: new Address(city: 'Kuwait City', country: 'KW')),
        $owner,
    );

    expect($result)->toBeInstanceOf(CustomerResult::class)
        ->and($result->reference)->toStartWith('cus_cm_')
        ->and($result->email)->toBe('a@example.test');

    $row = PaymentCustomer::query()->where('gateway_reference', $result->reference)->first();

    expect($row)->not->toBeNull()
        ->and($row->gateway)->toBe('custmgmt')
        ->and($row->email)->toBe('a@example.test')
        ->and($row->name)->toBe('Amina')
        ->and($row->phone)->toBe('+96500000000')
        ->and($row->owner_type)->toBe($owner->getMorphClass())
        ->and($row->owner_id)->toBe($owner->getKey())
        ->and($fired)->not->toBeNull()
        ->and($fired->is($row))->toBeTrue();
});

it('retrieves a gateway customer (a driver read)', function (): void {
    $result = Payments::customers()->retrieve('cus_known');

    expect($result->reference)->toBe('cus_known')
        ->and($result->email)->toBe('retrieved@example.test');
});

it('updates a gateway customer and re-syncs the local mirror', function (): void {
    $created = Payments::customers()->create(new CustomerProfile(email: 'old@example.test', name: 'Old'));

    $updated = Payments::customers()->update($created->reference, new CustomerProfile(email: 'new@example.test', name: 'New', defaultPaymentMethod: 'pm_new'));

    expect($updated->email)->toBe('new@example.test');

    $row = PaymentCustomer::query()->where('gateway_reference', $created->reference)->first();
    expect($row->email)->toBe('new@example.test')
        ->and($row->name)->toBe('New')
        ->and($row->default_payment_method)->toBe('pm_new');
});

it('soft-deletes the local row only when onGateway is false, and hits the gateway when true', function (): void {
    $created = Payments::customers()->create(new CustomerProfile(email: 'del@example.test'));
    $reference = $created->reference;

    // LOCAL-only delete: soft-deleted row, and the driver's own delete projection
    // was NOT used (fallback result carries an empty raw envelope).
    $localResult = Payments::customers()->delete($reference);

    expect($localResult->deleted)->toBeTrue()
        ->and($localResult->raw)->toBe([])
        ->and(PaymentCustomer::query()->where('gateway_reference', $reference)->exists())->toBeFalse()
        ->and(PaymentCustomer::withTrashed()->where('gateway_reference', $reference)->first()->trashed())->toBeTrue();

    // onGateway delete: the driver's {id, deleted:true} projection comes back.
    $created2 = Payments::customers()->create(new CustomerProfile(email: 'del2@example.test'));
    $gatewayResult = Payments::customers()->delete($created2->reference, onGateway: true);

    expect($gatewayResult->deleted)->toBeTrue()
        ->and($gatewayResult->raw)->toHaveKey('deleted');
});

it('attaches a payment method and populates the vault card columns (closes vault-null)', function (): void {
    $customer = Payments::customers()->create(new CustomerProfile(email: 'v@example.test'));

    $pm = Payments::customers()->attach($customer->reference, 'pm_attach_1');

    expect($pm)->toBeInstanceOf(PaymentMethodResult::class)
        ->and($pm->brand)->toBe('visa');

    $row = PaymentMethod::query()->where('gateway_reference', 'pm_attach_1')->first();
    $customerRow = PaymentCustomer::query()->where('gateway_reference', $customer->reference)->first();

    expect($row)->not->toBeNull()
        ->and($row->gateway)->toBe('custmgmt')
        ->and($row->type)->toBe('card')
        ->and($row->brand)->toBe('visa')
        ->and($row->last4)->toBe('4242')
        ->and($row->exp_month)->toBe(8)
        ->and($row->exp_year)->toBe(2032)
        ->and($row->fingerprint)->not->toBeNull()
        ->and($row->payment_customer_id)->toBe($customerRow->getKey());
});

it('detaches a payment method and hard-removes the local vault row', function (): void {
    $customer = Payments::customers()->create(new CustomerProfile(email: 'd@example.test'));
    Payments::customers()->attach($customer->reference, 'pm_detach_1');

    expect(PaymentMethod::query()->where('gateway_reference', 'pm_detach_1')->exists())->toBeTrue();

    Payments::customers()->detach('pm_detach_1');

    expect(PaymentMethod::query()->where('gateway_reference', 'pm_detach_1')->exists())->toBeFalse();
});

it('sets the default payment method (invoice_settings) and mirrors one-per-customer is_default', function (): void {
    $customer = Payments::customers()->create(new CustomerProfile(email: 'def@example.test'));
    Payments::customers()->attach($customer->reference, 'pm_a');
    Payments::customers()->attach($customer->reference, 'pm_b');

    Payments::customers()->setDefault($customer->reference, 'pm_a');

    expect(PaymentMethod::query()->where('gateway_reference', 'pm_a')->first()->is_default)->toBeTrue()
        ->and(PaymentMethod::query()->where('gateway_reference', 'pm_b')->first()->is_default)->toBeFalse();

    // Re-defaulting flips it: exactly one default per (customer, gateway, tenant).
    Payments::customers()->setDefault($customer->reference, 'pm_b');

    expect(PaymentMethod::query()->where('gateway_reference', 'pm_a')->first()->is_default)->toBeFalse()
        ->and(PaymentMethod::query()->where('gateway_reference', 'pm_b')->first()->is_default)->toBeTrue();

    // The customer mirror reflects the durable Stripe default.
    $row = PaymentCustomer::query()->where('gateway_reference', $customer->reference)->first();
    expect($row->default_payment_method)->toBe('pm_b');
});

it('lists a customer payment methods as a Collection<PaymentMethod> (never the driver array shape)', function (): void {
    $customer = Payments::customers()->create(new CustomerProfile(email: 'l@example.test'));

    $methods = Payments::customers()->paymentMethods($customer->reference);

    expect($methods)->toBeInstanceOf(Collection::class)
        ->and($methods)->toHaveCount(2)
        ->and($methods->every(fn ($m): bool => $m instanceof PaymentMethod))->toBeTrue()
        ->and($methods->pluck('gateway_reference')->all())->toEqualCanonicalizing(['pm_cm_1', 'pm_cm_2'])
        ->and($methods->first()->brand)->toBe('visa');
});

it('createOrGet mints once and then returns the existing owner mirror (idempotent), threading the gateway-segmented key', function (): void {
    $owner = CustomerOwner::query()->create();

    $first = Payments::customers()->createOrGet($owner);
    $second = Payments::customers()->createOrGet($owner);

    expect($first->reference)->toBe($second->reference)
        ->and(PaymentCustomer::query()->where('owner_id', $owner->getKey())->count())->toBe(1);

    // Exactly one gateway createCustomer call, carrying the deterministic
    // 'customer:<gateway>:<owner-type>:<owner-id>:<tenant>' idempotency key.
    expect($this->driver->customerCalls)->toHaveCount(1);
    $key = $this->driver->customerCalls[0]['profile']->metadata['pkg_idem'] ?? null;
    expect($key)->toBe('customer:custmgmt:'.$owner->getMorphClass().':'.$owner->getKey().':');
});

it('createOrGet adopts a concurrently-inserted owner row on a unique violation instead of duplicating', function (): void {
    $owner = CustomerOwner::query()->create();

    // Simulate the race winner: a row already owns (gateway, owner_type, owner_id,
    // tenant_id). The deterministic idempotency key makes the driver return the
    // SAME cus_, so createOrGet's syncFromResult converges onto this exact row.
    $key = 'customer:custmgmt:'.$owner->getMorphClass().':'.$owner->getKey().':';
    $reference = 'cus_cm_'.substr(md5($key), 0, 16);

    PaymentCustomer::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'gateway' => 'custmgmt',
        'gateway_reference' => $reference,
        'tenant_id' => null,
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
        'email' => 'race@example.test',
    ]);

    $result = Payments::customers()->createOrGet($owner);

    expect($result->reference)->toBe($reference)
        ->and(PaymentCustomer::query()->where('owner_id', $owner->getKey())->count())->toBe(1);
});

it('forOwner returns the local mirror, or null when none exists', function (): void {
    $owner = CustomerOwner::query()->create();

    expect(Payments::customers()->forOwner($owner))->toBeNull();

    $created = Payments::customers()->createOrGet($owner);

    expect(Payments::customers()->forOwner($owner)?->reference)->toBe($created->reference);
});

it('all() and local search() return Collections of the local mirror', function (): void {
    Payments::customers()->create(new CustomerProfile(email: 'alpha@example.test', name: 'Alpha'));
    Payments::customers()->create(new CustomerProfile(email: 'beta@example.test', name: 'Beta'));

    $all = Payments::customers()->all();
    expect($all)->toBeInstanceOf(Collection::class)->and($all)->toHaveCount(2);

    $filtered = Payments::customers()->all(['email' => 'alpha@example.test']);
    expect($filtered)->toHaveCount(1)->and($filtered->first()->email)->toBe('alpha@example.test');

    $searched = Payments::customers()->search('beta');
    expect($searched)->toBeInstanceOf(Collection::class)
        ->and($searched)->toHaveCount(1)
        ->and($searched->first())->toBeInstanceOf(PaymentCustomer::class);
});

it('rejects a connected-account context on saveCard (PLATFORM-ONLY guard)', function (): void {
    expect(fn () => Payments::customers()->saveCard('cus_1', ['connected_account' => 'acct_1']))
        ->toThrow(GatewayConfigurationException::class);

    expect(fn () => Payments::customers()->saveCard('cus_1', ['account' => 'acct_1']))
        ->toThrow(GatewayConfigurationException::class);
});

it('throws UnsupportedCapability when the driver disclaims ManageCustomers', function (): void {
    $this->driver->markUnsupported(Capability::ManageCustomers);

    expect(fn () => Payments::customers()->create(new CustomerProfile(email: 'x@example.test')))
        ->toThrow(UnsupportedCapability::class);
});

it('create() rejects a duplicate for an owner that already has a customer, minting no orphan cus_ (Fable finding 6)', function (): void {
    $owner = CustomerOwner::query()->create();

    Payments::customers()->create(new CustomerProfile(email: 'once@example.test'), $owner);

    expect(PaymentCustomer::query()->where('owner_id', $owner->getKey())->count())->toBe(1);

    $callsAfterFirst = count($this->driver->customerCalls);

    // A second create() for the SAME owner is rejected BEFORE the gateway call.
    expect(fn () => Payments::customers()->create(new CustomerProfile(email: 'twice@example.test'), $owner))
        ->toThrow(CustomerException::class);

    // No second gateway customer was minted (no orphan cus_), and still exactly one
    // local mirror row.
    expect($this->driver->customerCalls)->toHaveCount($callsAfterFirst)
        ->and(PaymentCustomer::query()->where('owner_id', $owner->getKey())->count())->toBe(1);
});

it('setDefault leaves OTHER orphan (customer-less) rows untouched (Fable finding 3)', function (): void {
    /** @var VaultSync $vault */
    $vault = $this->app->make(VaultSync::class);

    // Two customer-less (payment_customer_id null) vault rows, both flagged default.
    foreach (['pm_orphan_a', 'pm_orphan_b'] as $reference) {
        PaymentMethod::query()->create([
            'uuid' => (string) Str::orderedUuid(),
            'gateway' => 'custmgmt',
            'gateway_reference' => $reference,
            'tenant_id' => null,
            'payment_customer_id' => null,
            'is_default' => true,
        ]);
    }

    $vault->setDefault('custmgmt', 'pm_orphan_a', null);

    // The target keeps its default; the UNRELATED orphan's default is untouched —
    // the old where('payment_customer_id', null) compiled to IS NULL and cleared
    // every orphan for the gateway/tenant.
    expect(PaymentMethod::query()->where('gateway_reference', 'pm_orphan_a')->first()->is_default)->toBeTrue()
        ->and(PaymentMethod::query()->where('gateway_reference', 'pm_orphan_b')->first()->is_default)->toBeTrue();
});
