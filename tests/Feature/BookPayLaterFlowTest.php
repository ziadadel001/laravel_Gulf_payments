<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\PaymentCaptured;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\AuthorizeCaptureFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\PaymentManager;
use Gulf\Payments\Tests\Support\ProgrammableDriver;

/**
 * book_pay_later → AuthorizeCaptureFlow (strategy 'authorize_capture').
 * Authorize holds funds; capture() charges; void() releases.
 */
beforeEach(function (): void {
    $this->driver = new ProgrammableDriver;

    config()->set('payments.gateways.prog', ['driver' => ProgrammableDriver::class]);
    config()->set('payments.flows.book_pay_later.gateway', 'prog');
    config()->set('payments.flows.book_pay_later.strategy', 'authorize_capture');

    $driver = $this->driver;
    Payments::extend('prog', fn () => $driver);

    $this->app->make(GatewayManager::class)
        ->registerFlow(AuthorizeCaptureFlow::name(), AuthorizeCaptureFlow::class);
});

it('authorizes a hold to RequiresCapture with the amount authorized and expiry stamped', function (): void {
    $pending = Payments::flow('book_pay_later')
        ->hold(Money::of('100.00', 'USD'))
        ->expiresIn(hours: 24)
        ->idempotencyKey('book-hold')
        ->execute();

    expect($pending->status())->toBe(PaymentStatus::RequiresCapture);

    $row = Payment::query()->where('idempotency_key', 'book-hold')->first();

    expect($row->status())->toBe(PaymentStatus::RequiresCapture)
        ->and($row->amountAuthorized()->minorUnits())->toBe(10000)
        ->and($row->amountCaptured()->minorUnits())->toBe(0)
        ->and($row->expiresAt())->not->toBeNull();
});

it('captures a held authorization to Succeeded, firing PaymentCaptured and onCapture', function (): void {
    $captured = false;

    $this->app->make('events')->listen(PaymentCaptured::class, function () use (&$captured): void {
        $captured = true;
    });

    $sugarFired = null;

    $pending = Payments::flow('book_pay_later')
        ->hold(Money::of('100.00', 'USD'))
        ->idempotencyKey('book-capture')
        ->onCapture(function (Payment $p) use (&$sugarFired): void {
            $sugarFired = $p->uuid();
        })
        ->execute();

    $uuid = $pending->payment()->uuid();

    $captured2 = $this->app->make(PaymentManager::class)->capture($uuid);

    expect($captured2->status())->toBe(PaymentStatus::Succeeded)
        ->and($captured)->toBeTrue()
        ->and($sugarFired)->toBe($uuid);

    $row = Payment::query()->where('uuid', $uuid)->first();

    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->amountCaptured()->minorUnits())->toBe(10000);
});

it('voids a held authorization to Canceled', function (): void {
    $pending = Payments::flow('book_pay_later')
        ->hold(Money::of('50.00', 'USD'))
        ->idempotencyKey('book-void')
        ->execute();

    $uuid = $pending->payment()->uuid();

    $voided = $this->app->make(PaymentManager::class)->void($uuid);

    expect($voided->status())->toBe(PaymentStatus::Canceled);

    $row = Payment::query()->where('uuid', $uuid)->first();

    expect($row->status())->toBe(PaymentStatus::Canceled);
});
