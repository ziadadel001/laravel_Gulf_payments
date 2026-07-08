<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\AuthorizeCaptureFlow;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\PaymentManager;
use Gulf\Payments\Testing\FakePaymentManager;

/**
 * Payments::fake() runs the real fluent builder + flows against a network-free
 * FakeGatewayDriver and records intents/operations for assertions.
 */
beforeEach(function (): void {
    config()->set('payments.flows.pay_now.gateway', 'stripe');
    config()->set('payments.flows.pay_now.strategy', 'payment_intent');
    config()->set('payments.flows.book_pay_later.gateway', 'stripe');
    config()->set('payments.flows.book_pay_later.strategy', 'authorize_capture');

    $this->app->make(GatewayManager::class)
        ->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class)
        ->registerFlow(AuthorizeCaptureFlow::name(), AuthorizeCaptureFlow::class);
});

it('rebinds the PaymentManager to a FakePaymentManager', function (): void {
    $fake = Payments::fake();

    expect($fake)->toBeInstanceOf(FakePaymentManager::class)
        ->and($this->app->make(PaymentManager::class))->toBe($fake);
});

it('runs a real flow through the fake and records the initiation', function (): void {
    $fake = Payments::fake();

    $pending = Payments::flow('pay_now')
        ->charge(Money::of('12.50', 'USD'))
        ->idempotencyKey('fake-1')
        ->execute();

    expect($pending->status())->toBe(PaymentStatus::Succeeded);

    $fake->assertInitiated();
    $fake->assertInitiated('pay_now');
});

it('asserts a capture through the fake', function (): void {
    $fake = Payments::fake();

    $pending = Payments::flow('book_pay_later')
        ->hold(Money::of('100.00', 'USD'))
        ->idempotencyKey('fake-hold')
        ->execute();

    $uuid = $pending->payment()->uuid();

    expect($pending->status())->toBe(PaymentStatus::RequiresCapture);

    $captured = $fake->capture($uuid);

    expect($captured->status())->toBe(PaymentStatus::Succeeded);

    $fake->assertCaptured($uuid);
    $fake->assertCaptured();
});

it('asserts a refund through the fake', function (): void {
    $fake = Payments::fake();

    $pending = Payments::flow('pay_now')
        ->charge(Money::of('40.00', 'USD'))
        ->idempotencyKey('fake-refund')
        ->execute();

    $uuid = $pending->payment()->uuid();

    $fake->refund($uuid);

    $fake->assertRefunded($uuid);
});

it('asserts nothing charged when no payment ran', function (): void {
    $fake = Payments::fake();

    $fake->assertNothingCharged();
});

it('exercises a decline via the programmable fake driver', function (): void {
    $fake = Payments::fake();

    $fake->driver()->program('createIntent', function (): void {
        throw new PaymentDeclinedException('declined', declineCode: 'card_declined');
    });

    $threw = null;

    try {
        Payments::flow('pay_now')
            ->charge(Money::of('9.99', 'USD'))
            ->idempotencyKey('fake-decline')
            ->execute();
    } catch (PaymentDeclinedException $e) {
        $threw = $e;
    }

    expect($threw)->toBeInstanceOf(PaymentDeclinedException::class);
});
