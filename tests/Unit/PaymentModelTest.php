<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Models\Payment;

it('casts status to the PaymentStatus enum', function (): void {
    $payment = Payment::factory()->succeeded()->create();

    $fresh = Payment::query()->findOrFail($payment->getKey());

    expect($fresh->status)->toBe(PaymentStatus::Succeeded)
        ->and($fresh->status())->toBe(PaymentStatus::Succeeded);
});

it('exchanges the amount ledger as Money over the contract', function (): void {
    $payment = Payment::factory()->create([
        'currency' => 'KWD',
        'amount_authorized' => 12500,
        'amount_captured' => 12500,
        'amount_refunded' => 2500,
    ]);

    expect($payment->amountAuthorized())->toBeInstanceOf(Money::class)
        ->and($payment->amountAuthorized()->minorUnits())->toBe(12500)
        ->and($payment->amountAuthorized()->currency())->toBe('KWD')
        ->and($payment->amountCaptured()->minorUnits())->toBe(12500)
        ->and($payment->amountRefunded()->minorUnits())->toBe(2500);
});

it('stores a Money ledger setter back as integer minor units', function (): void {
    $payment = Payment::factory()->create(['currency' => 'USD']);

    $payment->setAmountCaptured(Money::of('30.00', 'USD'));
    $payment->save();

    $fresh = Payment::query()->findOrFail($payment->getKey());

    expect($fresh->amount_captured)->toBe(3000)
        ->and($fresh->amountCaptured()->minorUnits())->toBe(3000);
});

it('casts metadata to and from an array', function (): void {
    $payment = Payment::factory()->create([
        'metadata' => ['order_id' => 7, 'source' => 'web'],
    ]);

    $fresh = Payment::query()->findOrFail($payment->getKey());

    expect($fresh->metadata())->toBe(['order_id' => 7, 'source' => 'web']);
});

it('wraps a nullable balance_due as Money', function (): void {
    $withBalance = Payment::factory()->create([
        'currency' => 'USD',
        'balance_due' => 7500,
    ]);

    $withoutBalance = Payment::factory()->create(['balance_due' => null]);

    expect($withBalance->balanceDue())->toBeInstanceOf(Money::class)
        ->and($withBalance->balanceDue()->minorUnits())->toBe(7500)
        ->and($withoutBalance->balanceDue())->toBeNull();
});

it('exposes the idempotency key via the contract accessor', function (): void {
    $payment = Payment::factory()->create(['idempotency_key' => 'tenant-1:order-42']);

    expect($payment->idempotencyKey())->toBe('tenant-1:order-42');
});

it('casts datetime flow fields', function (): void {
    $when = new DateTimeImmutable('2026-07-08 09:00:00');

    $payment = Payment::factory()->create([
        'expires_at' => $when,
        'balance_due_at' => $when,
    ]);

    $fresh = Payment::query()->findOrFail($payment->getKey());

    expect($fresh->expiresAt())->toBeInstanceOf(DateTimeInterface::class)
        ->and($fresh->expiresAt()->format('Y-m-d H:i:s'))->toBe('2026-07-08 09:00:00')
        ->and($fresh->balanceDueAt())->toBeInstanceOf(DateTimeInterface::class);
});
