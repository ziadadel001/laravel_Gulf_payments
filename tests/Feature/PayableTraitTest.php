<?php

declare(strict_types=1);

use Gulf\Payments\PendingPaymentBuilder;
use Gulf\Payments\Tests\Support\PayableBooking;
use Illuminate\Support\Facades\Schema;

/**
 * Concerns\Payable is write-side sugar over Facades\Payments: every method
 * returns a builder pre-attached to the subject and NEVER executes it.
 */
beforeEach(function (): void {
    Schema::create('payable_bookings', function ($table): void {
        $table->id();
    });
});

it('returns a PendingPaymentBuilder pre-attached to the subject without executing', function (): void {
    $booking = PayableBooking::query()->create();

    foreach (['pay', 'holdPayment', 'depositPayment'] as $method) {
        $builder = $booking->{$method}();

        expect($builder)->toBeInstanceOf(PendingPaymentBuilder::class)
            ->and($builder->subject())->toBe($booking);
    }

    // None of the above ever calls execute() — no ledger row was created.
    expect($booking->payments()->count())->toBe(0);
});

it('defaults holdPayment/depositPayment to their named flows', function (): void {
    $booking = PayableBooking::query()->create();

    expect($booking->holdPayment()->flowName())->toBe('book_pay_later')
        ->and($booking->depositPayment()->flowName())->toBe('deposit_balance')
        ->and($booking->pay()->flowName())->toBe((string) config('payments.default'));

    // payment() is the READ accessor (latest row) from HasPayments — NOT the
    // builder — so it must not be shadowed by the write sugar; null with no rows.
    expect($booking->payment())->toBeNull();
});

it('lets an explicit flow name override the default on pay()', function (): void {
    $booking = PayableBooking::query()->create();

    expect($booking->pay('book_pay_later')->flowName())->toBe('book_pay_later')
        ->and($booking->holdPayment('deposit_balance')->flowName())->toBe('deposit_balance');
});
