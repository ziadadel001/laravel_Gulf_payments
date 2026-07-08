<?php

declare(strict_types=1);

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Tests\Support\ProgrammableDriver;

/**
 * pay_now → PaymentIntentFlow (strategy 'payment_intent').
 * Automatic confirm settles synchronously; manual/webhook returns a next-action.
 */
beforeEach(function (): void {
    $this->driver = new ProgrammableDriver;

    config()->set('payments.gateways.prog', ['driver' => ProgrammableDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'prog');
    config()->set('payments.flows.pay_now.strategy', 'payment_intent');

    $driver = $this->driver;
    Payments::extend('prog', fn () => $driver);

    $this->app->make(GatewayManager::class)
        ->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class);
});

it('confirms automatically and reaches Succeeded', function (): void {
    $pending = Payments::flow('pay_now')
        ->charge(Money::of('12.50', 'USD'))
        ->idempotencyKey('pay-now-auto')
        ->execute();

    expect($pending->status())->toBe(PaymentStatus::Succeeded)
        ->and($pending->requiresAction())->toBeFalse()
        ->and($pending->gatewayReference())->toStartWith('pi_prog_');

    $row = Payment::query()->where('idempotency_key', 'pay-now-auto')->first();

    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->amountCaptured()->minorUnits())->toBe(1250);
});

it('returns a client-action (client_secret) when confirmation is deferred', function (): void {
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_sca_1',
        status: PaymentStatus::RequiresAction,
        action: new RedirectAction(url: 'https://prog.test/sca', clientSecret: 'pi_sca_1_secret'),
        raw: ['prog' => true],
    ));

    config()->set('payments.flows.pay_now.params.confirmation', 'manual');

    $pending = Payments::flow('pay_now')
        ->charge(Money::of('20.00', 'USD'))
        ->idempotencyKey('pay-now-sca')
        ->execute();

    expect($pending->status())->toBe(PaymentStatus::RequiresAction)
        ->and($pending->requiresAction())->toBeTrue()
        ->and($pending->clientSecret())->toBe('pi_sca_1_secret');
});

it('fires the onSucceeded sugar for a synchronous confirm', function (): void {
    $fired = null;

    Payments::flow('pay_now')
        ->charge(Money::of('5.00', 'USD'))
        ->idempotencyKey('pay-now-sugar')
        ->onSucceeded(function (Payment $p) use (&$fired): void {
            $fired = $p->uuid();
        })
        ->execute();

    expect($fired)->not->toBeNull();
});
