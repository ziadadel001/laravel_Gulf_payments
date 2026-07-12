<?php

declare(strict_types=1);

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Gateways\PayTabs\PayTabsStatusMapper;

beforeEach(function (): void {
    $this->mapper = new PayTabsStatusMapper;
});

/**
 * The (response_status × tran_type) table (design §3.7). `A` is polysemous and
 * branches on tran_type; every other letter is type-independent.
 */
dataset('status_matrix', [
    'A + sale → Succeeded' => ['A', 'sale', PaymentStatus::Succeeded],
    'A + capture → Succeeded' => ['A', 'capture', PaymentStatus::Succeeded],
    'A + (no type) → Succeeded' => ['A', '', PaymentStatus::Succeeded],
    'A + auth → RequiresCapture' => ['A', 'auth', PaymentStatus::RequiresCapture],
    'A + void → Canceled' => ['A', 'void', PaymentStatus::Canceled],
    'A + release → Canceled' => ['A', 'release', PaymentStatus::Canceled],
    'A + refund → Refunded' => ['A', 'refund', PaymentStatus::Refunded],
    'H → Processing' => ['H', 'sale', PaymentStatus::Processing],
    'P → Processing' => ['P', 'refund', PaymentStatus::Processing],
    'V → Canceled' => ['V', 'auth', PaymentStatus::Canceled],
    'E → Failed' => ['E', 'sale', PaymentStatus::Failed],
    'D → Failed' => ['D', 'sale', PaymentStatus::Failed],
    'X → Expired' => ['X', 'sale', PaymentStatus::Expired],
]);

it('maps every (response_status × tran_type) cell via map()', function (string $status, string $type, PaymentStatus $expected): void {
    expect($this->mapper->map($status, $type))->toBe($expected);
})->with('status_matrix');

it('maps a transaction object off payment_result.response_status × tran_type', function (string $status, string $type, PaymentStatus $expected): void {
    $tx = [
        'tran_type' => $type,
        'payment_result' => ['response_status' => $status],
    ];

    expect($this->mapper->fromTransaction($tx))->toBe($expected);
})->with('status_matrix');

it('reads a top-level response_status when payment_result is absent (child transactions)', function (): void {
    expect($this->mapper->fromTransaction(['tran_type' => 'refund', 'response_status' => 'A']))
        ->toBe(PaymentStatus::Refunded);
});

it('prefers payment_result.response_status over a top-level response_status', function (): void {
    $tx = [
        'tran_type' => 'sale',
        'response_status' => 'D',                        // stale/root value
        'payment_result' => ['response_status' => 'A'],  // authoritative
    ];

    expect($this->mapper->fromTransaction($tx))->toBe(PaymentStatus::Succeeded);
});

it('case-folds both the status and the tran_type defensively', function (): void {
    expect($this->mapper->map('a', 'AUTH'))->toBe(PaymentStatus::RequiresCapture)
        ->and($this->mapper->map(' a ', ' Sale '))->toBe(PaymentStatus::Succeeded)
        ->and($this->mapper->map('h', 'sale'))->toBe(PaymentStatus::Processing)
        ->and($this->mapper->fromTransaction([
            'tran_type' => 'ReFuNd',
            'payment_result' => ['response_status' => 'a'],
        ]))->toBe(PaymentStatus::Refunded);
});

it('throws loud on a status outside the authoritative A/H/P/V/E/D/X set', function (string $status): void {
    // Including a stray `C` — the authoritative set (RESEARCH §7.2) does NOT contain
    // it, so it is unmapped rather than guessed at (design §3.7).
    $this->mapper->map($status, 'sale');
})->with(['C', 'Z', 'AUTHORISED', 'PENDING', ''])->throws(UnmappedGatewayStatus::class);

it('throws on an empty/missing response_status', function (): void {
    $this->mapper->fromTransaction(['tran_type' => 'sale']);
})->throws(UnmappedGatewayStatus::class);

it('carries the gateway, native status, and tran_type in the unmapped exception context', function (): void {
    try {
        $this->mapper->map('Z', 'sale', ['gateway_reference' => 'TST123']);
        $this->fail('expected UnmappedGatewayStatus');
    } catch (UnmappedGatewayStatus $e) {
        expect($e->context())->toMatchArray([
            'gateway' => 'paytabs',
            'gateway_reference' => 'TST123',
            'tran_type' => 'sale',
        ])->and($e->context()['native_status'])->toContain('Z');
    }
});
