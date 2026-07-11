<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\PaymentPartiallyRefunded;
use Gulf\Payments\Events\PaymentSucceeded;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\State\PaymentTransitioner;
use Illuminate\Support\Str;

/*
 * v2.0.0 Wave 1 — PaymentTransitioner::applyRefundReversal (the guarded
 * decrement that walks the ratified reversal edges). This drives the transitioner
 * DIRECTLY (RefundSync's syncLifecycle wiring + events are OPUS-B's feature test);
 * here we prove the ledger recompute + status re-derivation + payment-level event.
 */

/**
 * @param  array<string, mixed>  $attributes
 */
function reversalRow(array $attributes): Payment
{
    return Payment::query()->create(array_merge([
        'uuid' => (string) Str::orderedUuid(),
        'flow' => 'pay_now',
        'gateway' => 'prog',
        'strategy' => 'payment_intent',
        'currency' => 'USD',
        'amount_authorized' => 0,
        'amount_captured' => 10000,
        'amount_refunded' => 0,
    ], $attributes));
}

it('reverses a full refund back to succeeded and zeroes the refunded ledger', function (): void {
    $fired = false;
    app('events')->listen(PaymentSucceeded::class, function () use (&$fired): void {
        $fired = true;
    });

    $payment = reversalRow([
        'status' => PaymentStatus::Refunded,
        'amount_refunded' => 10000,
    ]);

    $applied = app(PaymentTransitioner::class)
        ->applyRefundReversal($payment, Money::ofMinor(10000, 'USD'));

    expect($applied)->toBeTrue();

    $fresh = $payment->fresh();
    expect($fresh->status())->toBe(PaymentStatus::Succeeded)
        ->and($fresh->amountRefunded()->minorUnits())->toBe(0)
        ->and($fired)->toBeTrue();
});

it('reverses part of a refund back to partially_refunded', function (): void {
    $fired = false;
    app('events')->listen(PaymentPartiallyRefunded::class, function () use (&$fired): void {
        $fired = true;
    });

    $payment = reversalRow([
        'status' => PaymentStatus::Refunded,
        'amount_refunded' => 10000,
    ]);

    // One of several refunds (4000 of the 10000) failed → 6000 remains refunded.
    $applied = app(PaymentTransitioner::class)
        ->applyRefundReversal($payment, Money::ofMinor(4000, 'USD'));

    expect($applied)->toBeTrue();

    $fresh = $payment->fresh();
    expect($fresh->status())->toBe(PaymentStatus::PartiallyRefunded)
        ->and($fresh->amountRefunded()->minorUnits())->toBe(6000)
        ->and($fired)->toBeTrue();
});

it('climbs a partially_refunded row back to succeeded when its last refund reverses', function (): void {
    $payment = reversalRow([
        'status' => PaymentStatus::PartiallyRefunded,
        'amount_refunded' => 4000,
    ]);

    $applied = app(PaymentTransitioner::class)
        ->applyRefundReversal($payment, Money::ofMinor(4000, 'USD'));

    expect($applied)->toBeTrue();

    $fresh = $payment->fresh();
    expect($fresh->status())->toBe(PaymentStatus::Succeeded)
        ->and($fresh->amountRefunded()->minorUnits())->toBe(0);
});

it('never drives the refunded ledger below zero', function (): void {
    $payment = reversalRow([
        'status' => PaymentStatus::Refunded,
        'amount_refunded' => 3000,
    ]);

    // Reverse more than is recorded (defensive) — clamps at 0 → succeeded.
    $applied = app(PaymentTransitioner::class)
        ->applyRefundReversal($payment, Money::ofMinor(5000, 'USD'));

    expect($applied)->toBeTrue();
    expect($payment->fresh()->amountRefunded()->minorUnits())->toBe(0);
});
