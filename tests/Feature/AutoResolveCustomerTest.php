<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentCustomer;
use Gulf\Payments\Tests\Support\CustomerOwner;
use Gulf\Payments\Tests\Support\EchoGatewayDriver;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Fable finding 5 (ratified v2.1 "complete customers" deliverable): the opt-in
 * config('payments.customers.auto_resolve') threads the ->for() owner's existing
 * cus_ into the charge (FlowContext->customer + the ledger row) when the builder
 * set no explicit ->customer(). Default-false is byte-identical to v2.0.
 */
beforeEach(function (): void {
    $this->driver = new EchoGatewayDriver;

    config()->set('payments.gateways.echo', ['driver' => EchoGatewayDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'echo');
    config()->set('payments.flows.pay_now.strategy', 'payment_intent');

    $driver = $this->driver;
    Payments::extend('echo', fn () => $driver);

    $this->app->make(GatewayManager::class)->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class);

    loadPaymentModule('customers');

    Schema::create('customer_owners', function ($table): void {
        $table->id();
    });
});

/**
 * Create an owner that already has an "echo" gateway customer (cus_).
 */
function ownerWithGatewayCustomer(): CustomerOwner
{
    $owner = CustomerOwner::query()->create();

    PaymentCustomer::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'gateway' => 'echo',
        'gateway_reference' => 'cus_owner_echo',
        'tenant_id' => null,
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]);

    return $owner;
}

it('does NOT thread the owner cus_ when auto_resolve is off (byte-identical default)', function (): void {
    config()->set('payments.customers.auto_resolve', false);

    $owner = ownerWithGatewayCustomer();

    Payments::flow('pay_now')
        ->for($owner)
        ->charge(Money::ofMinor(1000, 'USD'))
        ->idempotencyKey('ar-off')
        ->execute();

    // FlowContext carried NO customer, and the ledger row's customer_reference is
    // null — exactly as before this deliverable.
    expect($this->driver->calls[0]['ctx']->customer)->toBeNull();

    $row = Payment::query()->where('idempotency_key', 'ar-off')->first();
    expect($row->customerReference())->toBeNull();
});

it('threads the ->for() owner cus_ into the charge when auto_resolve is on', function (): void {
    config()->set('payments.customers.auto_resolve', true);

    $owner = ownerWithGatewayCustomer();

    Payments::flow('pay_now')
        ->for($owner)
        ->charge(Money::ofMinor(1000, 'USD'))
        ->idempotencyKey('ar-on')
        ->execute();

    // The owner's existing cus_ is threaded into FlowContext->customer AND recorded
    // on the ledger row.
    expect($this->driver->calls[0]['ctx']->customer)->not->toBeNull()
        ->and($this->driver->calls[0]['ctx']->customer->reference)->toBe('cus_owner_echo');

    $row = Payment::query()->where('idempotency_key', 'ar-on')->first();
    expect($row->customerReference())->toBe('cus_owner_echo');
});

it('an EXPLICIT ->customer() always wins over auto_resolve', function (): void {
    config()->set('payments.customers.auto_resolve', true);

    $owner = ownerWithGatewayCustomer();

    Payments::flow('pay_now')
        ->for($owner)
        ->customer('cus_explicit')
        ->charge(Money::ofMinor(1000, 'USD'))
        ->idempotencyKey('ar-explicit')
        ->execute();

    expect($this->driver->calls[0]['ctx']->customer->reference)->toBe('cus_explicit');

    $row = Payment::query()->where('idempotency_key', 'ar-explicit')->first();
    expect($row->customerReference())->toBe('cus_explicit');
});
