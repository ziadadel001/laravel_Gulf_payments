<?php

declare(strict_types=1);

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Gateways\Fawry\FawryStatusMapper;

beforeEach(function (): void {
    $this->mapper = new FawryStatusMapper;
});

/**
 * The authoritative 7-status Fawry orderStatus table (design §3.3). NEW/PENDING map to
 * Processing in the channel-agnostic core; the webhook 200-ignore is a separate axis
 * (isIgnorableStatus).
 */
dataset('fawry_status_matrix', [
    'NEW → Processing' => ['NEW', PaymentStatus::Processing],
    'PENDING → Processing' => ['PENDING', PaymentStatus::Processing],
    'PAID → Succeeded' => ['PAID', PaymentStatus::Succeeded],
    'EXPIRED → Expired' => ['EXPIRED', PaymentStatus::Expired],
    'CANCELED → Canceled' => ['CANCELED', PaymentStatus::Canceled],
    'FAILED → Failed' => ['FAILED', PaymentStatus::Failed],
    'REFUNDED → Refunded' => ['REFUNDED', PaymentStatus::Refunded],
    'PARTIAL_REFUNDED → PartiallyRefunded' => ['PARTIAL_REFUNDED', PaymentStatus::PartiallyRefunded],
]);

it('maps every orderStatus via map()', function (string $orderStatus, PaymentStatus $expected): void {
    expect($this->mapper->map($orderStatus))->toBe($expected);
})->with('fawry_status_matrix');

it('maps every orderStatus identically via fromRetrieve() (NEW/PENDING → Processing on the retrieve channel)', function (string $orderStatus, PaymentStatus $expected): void {
    expect($this->mapper->fromRetrieve($orderStatus))->toBe($expected);
})->with('fawry_status_matrix');

it('matches case-insensitively (strtoupper + trim before the match)', function (string $given): void {
    expect($this->mapper->map($given))->toBe(PaymentStatus::Succeeded);
})->with(['paid', 'Paid', '  PAID  ', "PAID\n"]);

it('reads the Status V2 doc casing "New" as Processing', function (): void {
    expect($this->mapper->fromRetrieve('New'))->toBe(PaymentStatus::Processing)
        ->and($this->mapper->fromRetrieve('Pending'))->toBe(PaymentStatus::Processing);
});

// ── Channel-aware NEW/PENDING (design §0.10, §3.3) ──────────────────────────────

it('flags NEW/PENDING as ignorable (the webhook 200-ignore path)', function (string $orderStatus): void {
    expect($this->mapper->isIgnorableStatus($orderStatus))->toBeTrue();
})->with(['NEW', 'PENDING', 'new', 'pending', '  New  ']);

it('does NOT flag any resolved status as ignorable', function (string $orderStatus): void {
    expect($this->mapper->isIgnorableStatus($orderStatus))->toBeFalse();
})->with(['PAID', 'EXPIRED', 'CANCELED', 'FAILED', 'REFUNDED', 'PARTIAL_REFUNDED', 'TOTALLY_BOGUS', '']);

// ── Loud on unknown (design §3.3 — the never-guess rule) ────────────────────────

it('throws loud (UnmappedGatewayStatus) on an unknown orderStatus rather than guessing', function (string $orderStatus): void {
    $this->mapper->map($orderStatus);
})->with(['TOTALLY_BOGUS', 'AUTHORIZED', 'SETTLED', 'CHARGEBACK', ''])
    ->throws(UnmappedGatewayStatus::class);

it('throws loud on an unknown orderStatus via fromRetrieve too', function (): void {
    $this->mapper->fromRetrieve('WEIRD_STATE');
})->throws(UnmappedGatewayStatus::class);

it('carries the gateway and native status in the unmapped exception context', function (): void {
    try {
        $this->mapper->map('TOTALLY_BOGUS', ['gateway_reference' => 'gp-1f2e3d4c']);
        test()->fail('expected UnmappedGatewayStatus');
    } catch (UnmappedGatewayStatus $e) {
        expect($e->context())->toMatchArray([
            'gateway' => 'fawry',
            'gateway_reference' => 'gp-1f2e3d4c',
        ])->and($e->context()['native_status'])->toContain('TOTALLY_BOGUS');
    }
});
