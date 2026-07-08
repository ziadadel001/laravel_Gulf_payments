<?php

declare(strict_types=1);

use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Support\ConfigValidator;
use Gulf\Payments\Tests\Support\ProgrammableDriver;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * A flow whose resolved driver reports supports() === false for a required
 * capability must throw UnsupportedCapability (network-free, via ConfigValidator —
 * the boot-time capability gate).
 */
it('throws UnsupportedCapability when the driver lacks a flow-required capability', function (): void {
    $driver = new ProgrammableDriver;
    $driver->markUnsupported(Capability::CreateIntent);

    config()->set('payments.gateways.prog', ['driver' => ProgrammableDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'prog');
    config()->set('payments.flows.pay_now.strategy', 'payment_intent');

    Payments::extend('prog', fn () => $driver);

    /** @var GatewayManager $manager */
    $manager = app(GatewayManager::class);
    $manager->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class);

    $validator = new ConfigValidator(app(ConfigRepository::class), $manager, app('log'));

    expect(fn () => $validator->validate())->toThrow(UnsupportedCapability::class);
});

it('reports the offending gateway and capability in the exception context', function (): void {
    $exception = UnsupportedCapability::for('prog', Capability::Refund);

    expect($exception)->toBeInstanceOf(UnsupportedCapability::class)
        ->and($exception->context())->toMatchArray([
            'gateway' => 'prog',
            'capability' => 'Refund',
        ]);
});

it('confirms a supports()=false driver is honored', function (): void {
    $driver = new ProgrammableDriver;
    $driver->markUnsupported(Capability::Refund);

    expect($driver->supports(Capability::Refund))->toBeFalse()
        ->and($driver->supports(Capability::CreateIntent))->toBeTrue();
});
