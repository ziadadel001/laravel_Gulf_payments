<?php

declare(strict_types=1);

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Gateways\Aps\ApsStatusMapper;

beforeEach(function (): void {
    $this->mapper = new ApsStatusMapper;
});

/**
 * The authoritative 2-digit APS status table (design §4.7). 12 (Check Status success)
 * is deliberately ABSENT — it is the query envelope's own status, never a payment state.
 */
dataset('status_matrix', [
    '14 purchase success → Succeeded' => ['14', PaymentStatus::Succeeded],
    '04 capture success → Succeeded' => ['04', PaymentStatus::Succeeded],
    '02 auth held → RequiresCapture' => ['02', PaymentStatus::RequiresCapture],
    '20 on hold → Processing' => ['20', PaymentStatus::Processing],
    '06 refund success → Refunded' => ['06', PaymentStatus::Refunded],
    '08 void success → Canceled' => ['08', PaymentStatus::Canceled],
    '03 auth failed → Failed' => ['03', PaymentStatus::Failed],
    '05 capture failed → Failed' => ['05', PaymentStatus::Failed],
    '07 refund failed → Failed' => ['07', PaymentStatus::Failed],
    '09 void failed → Failed' => ['09', PaymentStatus::Failed],
    '15 purchase failed → Failed' => ['15', PaymentStatus::Failed],
]);

it('maps every 2-digit status via map()', function (string $status2, PaymentStatus $expected): void {
    expect($this->mapper->map($status2))->toBe($expected);
})->with('status_matrix');

it('maps a feedback param set off the 5-digit response_code prefix', function (string $status2, PaymentStatus $expected): void {
    // response_code = status(2) + message(3); e.g. 14000, 02000, 06000.
    expect($this->mapper->fromFeedback(['response_code' => $status2.'000']))->toBe($expected);
})->with('status_matrix');

it('takes the 2-digit status from the `status` field when response_code is absent', function (string $status2, PaymentStatus $expected): void {
    expect($this->mapper->fromFeedback(['status' => $status2]))->toBe($expected);
})->with('status_matrix');

it('lets the response_code PREFIX win over a disagreeing `status` field (the void-doc typo lesson §4.4)', function (): void {
    // The documented Void response carried status:"04" but response_code:"08000" — 08 (Void)
    // is the truth; the prefix wins.
    $params = ['status' => '04', 'response_code' => '08000'];

    expect($this->mapper->fromFeedback($params))->toBe(PaymentStatus::Canceled);
});

it('falls back to `status` when response_code is present but not a clean 5-digit code', function (): void {
    expect($this->mapper->fromFeedback(['status' => '14', 'response_code' => 'garbage']))
        ->toBe(PaymentStatus::Succeeded)
        ->and($this->mapper->fromFeedback(['status' => '06', 'response_code' => '140']))
        ->toBe(PaymentStatus::Refunded);
});

it('does NOT map 12 (Check Status success — the query envelope status, not a payment state)', function (): void {
    $this->mapper->map('12');
})->throws(UnmappedGatewayStatus::class);

it('throws loud (UnmappedGatewayStatus) on an unknown 2-digit status rather than guessing', function (string $status2): void {
    $this->mapper->map($status2);
})->with(['00', '01', '10', '11', '13', '99', ''])
    ->throws(UnmappedGatewayStatus::class);

it('throws loud on a feedback with neither a usable response_code nor status', function (): void {
    $this->mapper->fromFeedback(['response_message' => 'Success']);
})->throws(UnmappedGatewayStatus::class);

it('carries the gateway and native status in the unmapped exception context', function (): void {
    try {
        $this->mapper->map('99', ['gateway_reference' => '149295435400084008']);
        test()->fail('expected UnmappedGatewayStatus');
    } catch (UnmappedGatewayStatus $e) {
        expect($e->context())->toMatchArray([
            'gateway' => 'aps',
            'gateway_reference' => '149295435400084008',
        ])->and($e->context()['native_status'])->toContain('99');
    }
});
