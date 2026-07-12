<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahHmac;

const MYFATOORAH_HMAC_SECRET = 'MFSECRET000000000000000000000000';

/**
 * The worked PAYMENT example from MYFATOORAH_API_RESEARCH.md §5.5 / the Payment
 * Status Data Model page — the ground-truth `Key=Value,...` string MyFatoorah's
 * docs publish for the sample event. This LOCKS the 5-field per-event order +
 * value rendering (Open Decision 1); a re-sort or a rendering regression fails
 * here loudly. When the sandbox capture pins the field order, update this.
 */
const MYFATOORAH_PAYMENT_CONCAT =
    'Invoice.Id=6409988,Invoice.Status=PAID,Transaction.Status=SUCCESS,Transaction.PaymentId=07076409988323998875,Invoice.ExternalIdentifier=asdqwd-f13sdf-fasjkz';

/** The worked REFUND example (RESEARCH §5.5 / Refund Data Model page). */
const MYFATOORAH_REFUND_CONCAT =
    'Refund.Id=111147,Refund.Status=REFUNDED,Amount.ValueInBaseCurrency=30,ReferencedInvoice.Id=5620277';

/**
 * The `Data` node whose fields reproduce the payment worked example.
 *
 * @return array<string, mixed>
 */
function mfPaymentData(): array
{
    return [
        'Invoice' => [
            'Id' => 6409988,
            'Status' => 'PAID',
            'ExternalIdentifier' => 'asdqwd-f13sdf-fasjkz',
        ],
        'Transaction' => [
            'Status' => 'SUCCESS',
            'PaymentId' => '07076409988323998875',
        ],
    ];
}

/**
 * The `Data` node whose fields reproduce the refund worked example.
 *
 * @return array<string, mixed>
 */
function mfRefundData(): array
{
    return [
        'Refund' => ['Id' => '111147', 'Status' => 'REFUNDED'],
        'Amount' => ['ValueInBaseCurrency' => '30', 'BaseCurrency' => 'KWD'],
        'ReferencedInvoice' => ['Id' => '5620277'],
    ];
}

beforeEach(function (): void {
    $this->hmac = new MyFatoorahHmac(MYFATOORAH_HMAC_SECRET);
});

it('builds the documented PAYMENT worked-example concatenation', function (): void {
    expect($this->hmac->concatenatePayment(mfPaymentData()))
        ->toBe(MYFATOORAH_PAYMENT_CONCAT);
});

it('builds the documented REFUND worked-example concatenation', function (): void {
    expect($this->hmac->concatenateRefund(mfRefundData()))
        ->toBe(MYFATOORAH_REFUND_CONCAT);
});

it('keeps a null/missing field as "Key=" (empty value, key retained)', function (): void {
    $data = ['Invoice' => ['Id' => 1, 'Status' => 'PAID'], 'Transaction' => ['Status' => 'SUCCESS']];

    // Transaction.PaymentId and Invoice.ExternalIdentifier are absent → "Key=".
    expect($this->hmac->concatenatePayment($data))
        ->toBe('Invoice.Id=1,Invoice.Status=PAID,Transaction.Status=SUCCESS,Transaction.PaymentId=,Invoice.ExternalIdentifier=');
});

it('computes base64(HMAC-SHA256 raw binary), not hex', function (): void {
    $expected = base64_encode(hash_hmac('sha256', MYFATOORAH_PAYMENT_CONCAT, MYFATOORAH_HMAC_SECRET, true));

    expect($this->hmac->compute(MYFATOORAH_PAYMENT_CONCAT))
        ->toBe($expected)
        // base64 of a 32-byte digest → 44 chars ending in '='.
        ->toMatch('#^[A-Za-z0-9+/]{43}=$#');
});

it('signs and verifies a payment event round-trip via hash_equals', function (): void {
    $sig = $this->hmac->signPayment(mfPaymentData());

    expect($this->hmac->verifyPayment(mfPaymentData(), $sig))->toBeTrue()
        ->and($this->hmac->verify(MYFATOORAH_PAYMENT_CONCAT, $sig))->toBeTrue();
});

it('signs and verifies a refund event round-trip', function (): void {
    $sig = $this->hmac->signRefund(mfRefundData());

    expect($this->hmac->verifyRefund(mfRefundData(), $sig))->toBeTrue();
});

it('rejects a tampered payment field', function (): void {
    $sig = $this->hmac->signPayment(mfPaymentData());

    $tampered = mfPaymentData();
    $tampered['Invoice']['Status'] = 'PENDING'; // attacker downgrades the status

    expect($this->hmac->verifyPayment($tampered, $sig))->toBeFalse();
});

it('rejects a payment signature made with a different secret', function (): void {
    $elsewhere = (new MyFatoorahHmac('OTHER-SECRET'))->signPayment(mfPaymentData());

    expect($this->hmac->verifyPayment(mfPaymentData(), $elsewhere))->toBeFalse();
});

it('rejects an empty/absent signature', function (): void {
    expect($this->hmac->verifyPayment(mfPaymentData(), ''))->toBeFalse();
});

it('produces distinct signatures for the two event types (per-event field lists)', function (): void {
    expect($this->hmac->signPayment(mfPaymentData()))
        ->not->toBe($this->hmac->signRefund(mfRefundData()));
});
