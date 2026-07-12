<?php

declare(strict_types=1);

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Gateways\Tamara\TamaraStatusMapper;

beforeEach(function (): void {
    $this->mapper = new TamaraStatusMapper;
});

/**
 * The full case-folded order-status table (design §4.1). Columns: raw Tamara
 * status → canonical PaymentStatus. `new` is excluded — it is the ignorable
 * initiation posture the parser 200-ignores (see the isIgnorableStatus block).
 */
dataset('order_statuses', [
    'approved → Processing (funds NOT yet held)' => ['approved', PaymentStatus::Processing],
    'authorised → RequiresCapture (manual-capture auth held)' => ['authorised', PaymentStatus::RequiresCapture],
    'partially_captured → RequiresCapture (same-state, still capturable)' => ['partially_captured', PaymentStatus::RequiresCapture],
    'fully_captured → Succeeded' => ['fully_captured', PaymentStatus::Succeeded],
    'partially_refunded → PartiallyRefunded' => ['partially_refunded', PaymentStatus::PartiallyRefunded],
    'fully_refunded → Refunded' => ['fully_refunded', PaymentStatus::Refunded],
    'canceled → Canceled' => ['canceled', PaymentStatus::Canceled],
    'updated → RequiresCapture (partial authorised-cancel, same-state)' => ['updated', PaymentStatus::RequiresCapture],
    'declined → Failed' => ['declined', PaymentStatus::Failed],
    'expired → Expired' => ['expired', PaymentStatus::Expired],
]);

it('maps every order status to its canonical PaymentStatus', function (string $status, PaymentStatus $expected): void {
    expect($this->mapper->fromOrderStatus($status))->toBe($expected);
})->with('order_statuses');

/**
 * Normalization (design §4.1): Tamara spells multi-word statuses with spaces in
 * sample payloads but underscores in the enum, and casing drifts. Both spellings
 * and any casing must map identically.
 */
it('maps the space-spelled and underscore-spelled forms of a status identically', function (): void {
    expect($this->mapper->fromOrderStatus('fully captured'))
        ->toBe($this->mapper->fromOrderStatus('fully_captured'))
        ->toBe(PaymentStatus::Succeeded);
});

it('folds casing and whitespace across every documented spelling form', function (string $status, PaymentStatus $expected): void {
    expect($this->mapper->fromOrderStatus($status))->toBe($expected);
})->with([
    'UPPERCASE underscore' => ['FULLY_CAPTURED', PaymentStatus::Succeeded],
    'UPPERCASE spaced' => ['FULLY CAPTURED', PaymentStatus::Succeeded],
    'Title spaced' => ['Fully Captured', PaymentStatus::Succeeded],
    'mixed spaced' => ['pArTiAlLy captured', PaymentStatus::RequiresCapture],
    'padded whitespace' => ['  approved  ', PaymentStatus::Processing],
    'partially refunded spaced' => ['partially refunded', PaymentStatus::PartiallyRefunded],
    'fully refunded spaced' => ['fully refunded', PaymentStatus::Refunded],
]);

it('maps the two approval-vs-authorisation states to distinct canonical states', function (): void {
    // approved (funds not held) and authorised (auth held) are DISTINCT — the two
    // real transitions the §3 seam bridges, never collapsed by the mapper.
    expect($this->mapper->fromOrderStatus('approved'))->toBe(PaymentStatus::Processing)
        ->and($this->mapper->fromOrderStatus('authorised'))->toBe(PaymentStatus::RequiresCapture)
        ->and($this->mapper->fromOrderStatus('approved'))
        ->not->toBe($this->mapper->fromOrderStatus('authorised'));
});

it('throws loud on an unknown order status', function (): void {
    $this->mapper->fromOrderStatus('teleported');
})->throws(UnmappedGatewayStatus::class);

it('throws loud on an empty/blank order status', function (string $status): void {
    $this->mapper->fromOrderStatus($status);
})->with(['', '   '])->throws(UnmappedGatewayStatus::class);

it('throws loud on the `new` status through fromOrderStatus (the parser must 200-ignore it first)', function (): void {
    $this->mapper->fromOrderStatus('new');
})->throws(UnmappedGatewayStatus::class);

it('does NOT silently accept the British/American cancel-spelling drift it was not given', function (): void {
    // The design maps `canceled` (single-l); `cancelled` is NOT in the table and
    // must fail LOUD rather than be guessed.
    $this->mapper->fromOrderStatus('cancelled');
})->throws(UnmappedGatewayStatus::class);

it('carries the gateway and normalized native status in the unmapped exception context', function (): void {
    try {
        $this->mapper->fromOrderStatus('WEIRD STATUS', ['gateway_reference' => 'order_123']);
        $this->fail('expected UnmappedGatewayStatus');
    } catch (UnmappedGatewayStatus $e) {
        expect($e->context())->toMatchArray([
            'gateway' => 'tamara',
            'gateway_reference' => 'order_123',
        ])->and($e->context()['native_status'])->toContain('weird_status');
    }
});

/**
 * isIgnorableStatus — the `new` 200-ignore predicate (design §4.1, §6.1).
 */
it('flags the `new` status (any casing / padding) as ignorable', function (string $status): void {
    expect($this->mapper->isIgnorableStatus($status))->toBeTrue();
})->with(['new', 'NEW', 'New', '  new  ']);

it('does not flag any non-`new` status as ignorable', function (string $status): void {
    expect($this->mapper->isIgnorableStatus($status))->toBeFalse();
})->with(['approved', 'authorised', 'fully_captured', 'canceled', 'declined', 'expired', '']);
