<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\RefundRequest;
use Gulf\Payments\Enums\RefundReason;

/*
 * v2.0.0 Wave 1 — Data\RefundRequest asserts the pi_-XOR-charge invariant in its
 * constructor (Fable's ratified tightening: throw rather than defer to a Stripe 400).
 */

it('accepts a payment-intent-only request', function (): void {
    $request = new RefundRequest(
        paymentIntentReference: 'pi_123',
        amount: Money::ofMinor(500, 'USD'),
        reason: RefundReason::RequestedByCustomer,
        idempotencyKey: 'k1',
    );

    expect($request->paymentIntentReference)->toBe('pi_123')
        ->and($request->chargeReference)->toBeNull()
        ->and($request->reason)->toBe(RefundReason::RequestedByCustomer);
});

it('accepts a charge-only request', function (): void {
    $request = new RefundRequest(chargeReference: 'ch_123', idempotencyKey: 'k2');

    expect($request->chargeReference)->toBe('ch_123')
        ->and($request->paymentIntentReference)->toBeNull();
});

it('throws when NEITHER a payment intent nor a charge is provided', function (): void {
    new RefundRequest(idempotencyKey: 'k3');
})->throws(InvalidArgumentException::class);

it('throws when BOTH a payment intent and a charge are provided', function (): void {
    new RefundRequest(paymentIntentReference: 'pi_1', chargeReference: 'ch_1', idempotencyKey: 'k4');
})->throws(InvalidArgumentException::class);

it('treats an empty-string reference as "not provided"', function (): void {
    // Empty pi_ + empty ch_ => neither => throws.
    expect(fn () => new RefundRequest(paymentIntentReference: '', chargeReference: '', idempotencyKey: 'k5'))
        ->toThrow(InvalidArgumentException::class);

    // Empty pi_ but a real ch_ => exactly one => valid.
    $request = new RefundRequest(paymentIntentReference: '', chargeReference: 'ch_ok', idempotencyKey: 'k6');
    expect($request->chargeReference)->toBe('ch_ok');
});

it('carries the Connect flags and metadata verbatim (dormant in Wave 1)', function (): void {
    $request = new RefundRequest(
        paymentIntentReference: 'pi_9',
        idempotencyKey: 'k7',
        refundApplicationFee: true,
        reverseTransfer: true,
        accountId: 'acct_9',
        metadata: ['order' => '42'],
    );

    expect($request->refundApplicationFee)->toBeTrue()
        ->and($request->reverseTransfer)->toBeTrue()
        ->and($request->accountId)->toBe('acct_9')
        ->and($request->metadata)->toBe(['order' => '42']);
});
