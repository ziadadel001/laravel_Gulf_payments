<?php

declare(strict_types=1);

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Tests\Support\PayableOrder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Concerns\HasPayments is a pure read layer over the existing 'payments'
 * ledger — no writes, no new columns. These rows are seeded directly (not via
 * the manager) so the trait's reads are exercised in isolation.
 */
beforeEach(function (): void {
    Schema::create('payable_orders', function ($table): void {
        $table->id();
    });
});

/**
 * @param  array<string, mixed>  $attributes
 */
function makeLedgerPayment(PayableOrder $order, array $attributes = []): Payment
{
    return Payment::query()->create(array_merge([
        'uuid' => (string) Str::orderedUuid(),
        'flow' => 'pay_now',
        'gateway' => 'stripe',
        'strategy' => 'payment_intent',
        'status' => PaymentStatus::Succeeded,
        'currency' => 'USD',
        'amount_authorized' => 0,
        'amount_captured' => 0,
        'amount_refunded' => 0,
        'subject_type' => $order->getMorphClass(),
        'subject_id' => $order->getKey(),
    ], $attributes));
}

it('reports null/false defaults for a subject with no payment yet', function (): void {
    $order = PayableOrder::query()->create();

    expect($order->payment())->toBeNull()
        ->and($order->paymentStatus())->toBeNull()
        ->and($order->isPaid())->toBeFalse()
        ->and($order->isPaymentPending())->toBeFalse()
        ->and($order->totalPaid()->minorUnits())->toBe(0)
        ->and($order->totalRefunded()->minorUnits())->toBe(0);
});

it('reports isPaid/totalPaid/totalRefunded over a seeded succeeded payment', function (): void {
    $order = PayableOrder::query()->create();

    $payment = makeLedgerPayment($order, [
        'amount_captured' => 5000,
        'amount_refunded' => 1200,
    ]);

    $order->refresh();

    expect($order->payment()?->uuid())->toBe($payment->uuid())
        ->and($order->paymentStatus())->toBe(PaymentStatus::Succeeded)
        ->and($order->isPaid())->toBeTrue()
        ->and($order->isPaymentPending())->toBeFalse()
        ->and($order->totalPaid()->minorUnits())->toBe(5000)
        ->and($order->totalRefunded()->minorUnits())->toBe(1200);
});

it('reports isPaymentPending for a non-terminal, not-yet-captured payment', function (): void {
    $order = PayableOrder::query()->create();

    makeLedgerPayment($order, [
        'status' => PaymentStatus::Processing,
        'amount_captured' => 0,
    ]);

    expect($order->isPaid())->toBeFalse()
        ->and($order->isPaymentPending())->toBeTrue();
});

it('is not pending once terminal without ever being paid', function (): void {
    $order = PayableOrder::query()->create();

    makeLedgerPayment($order, [
        'status' => PaymentStatus::Failed,
        'amount_captured' => 0,
    ]);

    expect($order->isPaid())->toBeFalse()
        ->and($order->isPaymentPending())->toBeFalse();
});

it('picks the latest payment when several exist for the same subject', function (): void {
    $order = PayableOrder::query()->create();

    makeLedgerPayment($order, ['status' => PaymentStatus::Failed, 'amount_captured' => 0]);
    $latest = makeLedgerPayment($order, ['status' => PaymentStatus::Succeeded, 'amount_captured' => 2000]);

    expect($order->payment()?->uuid())->toBe($latest->uuid())
        ->and($order->totalPaid()->minorUnits())->toBe(2000);
});
