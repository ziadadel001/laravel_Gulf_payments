<?php

declare(strict_types=1);

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Gateways\Paymob\PaymobStatusMapper;

beforeEach(function (): void {
    $this->mapper = new PaymobStatusMapper;
});

/**
 * DESIGN §3 tuple table. Columns: success, pending, is_auth, is_capture,
 * is_refunded, is_voided → expected PaymentStatus.
 */
dataset('callback_tuples', [
    'pending processing' => [false, true, false, false, false, false, PaymentStatus::Processing],
    'success + voided → canceled' => [true, false, false, false, false, true, PaymentStatus::Canceled],
    'success + refunded → refunded' => [true, false, false, false, true, false, PaymentStatus::Refunded],
    'success + auth (no capture) → requires capture' => [true, false, true, false, false, false, PaymentStatus::RequiresCapture],
    'success + auth + captured → succeeded' => [true, false, true, true, false, false, PaymentStatus::Succeeded],
    'plain success → succeeded' => [true, false, false, false, false, false, PaymentStatus::Succeeded],
    'not success, not pending → failed' => [false, false, false, false, false, false, PaymentStatus::Failed],
    // voided precedence over refunded when both set
    'success + voided + refunded → canceled (voided wins)' => [true, false, false, false, true, true, PaymentStatus::Canceled],
]);

it('maps every documented callback tuple', function (
    bool $success,
    bool $pending,
    bool $isAuth,
    bool $isCapture,
    bool $isRefunded,
    bool $isVoided,
    PaymentStatus $expected,
): void {
    expect($this->mapper->fromCallback($success, $pending, $isAuth, $isCapture, $isRefunded, $isVoided))
        ->toBe($expected);
})->with('callback_tuples');

it('throws UnmappedGatewayStatus on the impossible success+pending tuple', function (): void {
    $this->mapper->fromCallback(success: true, pending: true, isAuth: false, isCapture: false, isRefunded: false, isVoided: false);
})->throws(UnmappedGatewayStatus::class);

it('carries the gateway and native tuple in the unmapped exception context', function (): void {
    try {
        $this->mapper->fromCallback(
            success: true, pending: true, isAuth: false, isCapture: false, isRefunded: false, isVoided: false,
            context: ['gateway_reference' => 'txn_9'],
        );
        $this->fail('expected UnmappedGatewayStatus');
    } catch (UnmappedGatewayStatus $e) {
        expect($e->context())->toMatchArray([
            'gateway' => 'paymob',
            'gateway_reference' => 'txn_9',
        ])->and($e->context()['native_status'])->toContain('success=true')
            ->and($e->context()['native_status'])->toContain('pending=true');
    }
});

it('maps the intention create status "intended" to Created', function (): void {
    expect($this->mapper->fromIntentionStatus('intended'))->toBe(PaymentStatus::Created);
});

it('throws on an unknown intention status', function (): void {
    $this->mapper->fromIntentionStatus('teleported');
})->throws(UnmappedGatewayStatus::class);
