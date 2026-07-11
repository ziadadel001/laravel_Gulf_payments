<?php

declare(strict_types=1);

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\DepositBalanceFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\PaymentCustomer;
use Gulf\Payments\Models\PaymentMethod;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Gulf\Payments\Tests\Support\ProgrammableDriver;
use Illuminate\Support\Str;

/**
 * The recordVault refactor (PaymentManager::upsertCustomer/upsertPaymentMethod ->
 * CustomerSync::ensureReference / VaultSync::syncSaved) must be BEHAVIOR-
 * PRESERVING: identical rows + uniqueness + adopt-on-violation, now routed
 * THROUGH the sole-writers — and it must NOT clobber contact fields an API/webhook
 * customer sync already populated (the opportunistic save path is identity-only).
 */
beforeEach(function (): void {
    $this->driver = new ProgrammableDriver;

    config()->set('payments.gateways.prog', ['driver' => ProgrammableDriver::class]);
    config()->set('payments.flows.deposit_balance.gateway', 'prog');
    config()->set('payments.flows.deposit_balance.strategy', 'deposit_balance');

    $driver = $this->driver;
    Payments::extend('prog', fn () => $driver);

    $this->app->make(GatewayManager::class)->registerFlow(DepositBalanceFlow::name(), DepositBalanceFlow::class);

    loadPaymentModule('vault'); // pulls the 'customers' dependency too.
});

it('routes the saved-PM path through the sole-writers, producing the identical customer + method rows', function (): void {
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_ref_1',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('30.00', 'USD'),
        raw: ['prog' => true, 'payment_method' => 'pm_ref_1'],
    ));

    Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->customer('cus_ref_1')
        ->idempotencyKey('dep-ref-1')
        ->execute();

    $customer = PaymentCustomer::query()->where('gateway_reference', 'cus_ref_1')->first();
    $method = PaymentMethod::query()->where('gateway_reference', 'pm_ref_1')->first();

    expect($customer)->not->toBeNull()
        ->and($customer->gateway)->toBe('prog')
        ->and($method)->not->toBeNull()
        ->and($method->gateway)->toBe('prog')
        ->and($method->payment_customer_id)->toBe($customer->getKey());
});

it('does NOT clobber an existing customer email on the opportunistic save path (identity-only ensureReference)', function (): void {
    // A customer already recorded (e.g. via the API / a customer.created webhook)
    // carrying an email the payment-save path must NOT null out.
    PaymentCustomer::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'gateway' => 'prog',
        'gateway_reference' => 'cus_keep',
        'tenant_id' => null,
        'email' => 'keep@example.test',
        'name' => 'Keep Me',
    ]);

    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_keep',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('30.00', 'USD'),
        raw: ['prog' => true, 'payment_method' => 'pm_keep'],
    ));

    Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->customer('cus_keep')
        ->idempotencyKey('dep-keep')
        ->execute();

    $customer = PaymentCustomer::query()->where('gateway_reference', 'cus_keep')->first();

    // Identity-only ensure: still exactly one row, email + name preserved.
    expect(PaymentCustomer::query()->where('gateway_reference', 'cus_keep')->count())->toBe(1)
        ->and($customer->email)->toBe('keep@example.test')
        ->and($customer->name)->toBe('Keep Me')
        ->and(PaymentMethod::query()->where('gateway_reference', 'pm_keep')->first()->payment_customer_id)->toBe($customer->getKey());
});
