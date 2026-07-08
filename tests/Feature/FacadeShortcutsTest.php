<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\PendingPaymentBuilder;
use Gulf\Payments\Tests\Support\Order;
use Illuminate\Support\Facades\Schema;

/**
 * The PaymentManager facade shortcuts: charge()/forSubject() return a builder on
 * the default flow; find() reads a persisted record by uuid. Exercised through
 * Payments::fake() so they run end-to-end network-free.
 */
beforeEach(function (): void {
    $this->fake = Payments::fake();

    Schema::create('test_orders', function ($table): void {
        $table->id();
    });
});

it('charge() returns a builder on the default flow and executes', function (): void {
    $builder = Payments::charge(Money::of('10.00', 'USD'));

    expect($builder)->toBeInstanceOf(PendingPaymentBuilder::class)
        ->and($builder->flowName())->toBe('pay_now');

    $pending = $builder->idempotencyKey('fc-charge')->execute();

    expect($pending->status())->toBe(PaymentStatus::Succeeded);
    $this->fake->assertInitiated('pay_now');
});

it('find() locates a persisted record by uuid and returns null for a miss', function (): void {
    $pending = Payments::charge(Money::of('25.00', 'USD'))
        ->idempotencyKey('fc-find')
        ->execute();

    $uuid = $pending->payment()->uuid();

    $found = Payments::find($uuid);

    expect($found)->not->toBeNull()
        ->and($found->uuid())->toBe($uuid)
        ->and(Payments::find('00000000-0000-0000-0000-000000000000'))->toBeNull();
});

it('forSubject() attaches the morph subject to the ledger row', function (): void {
    $order = Order::query()->create();

    $builder = Payments::forSubject($order);

    expect($builder)->toBeInstanceOf(PendingPaymentBuilder::class);

    $pending = $builder->charge(Money::of('15.00', 'USD'))
        ->idempotencyKey('fc-subject')
        ->execute();

    $row = Payment::query()->find($pending->payment()->id());

    expect($row->subject_id)->toBe($order->id)
        ->and($row->subject_type)->toBe($order->getMorphClass());
});
