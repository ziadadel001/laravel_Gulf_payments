<?php

declare(strict_types=1);

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Gateways\Tap\TapStatusMapper;

beforeEach(function (): void {
    $this->mapper = new TapStatusMapper;
});

/**
 * The lifecycle table (design §3.5). Every terminal/hold status Tap emits on a
 * charge or authorize object → the canonical PaymentStatus.
 */
dataset('lifecycle_statuses', [
    'CAPTURED → Succeeded' => ['CAPTURED', PaymentStatus::Succeeded],
    'AUTHORIZED → RequiresCapture' => ['AUTHORIZED', PaymentStatus::RequiresCapture],
    'VOID → Canceled' => ['VOID', PaymentStatus::Canceled],
    'VOIDED → Canceled' => ['VOIDED', PaymentStatus::Canceled],
    'CANCELLED → Canceled' => ['CANCELLED', PaymentStatus::Canceled],
    'ABANDONED → Expired' => ['ABANDONED', PaymentStatus::Expired],
    'TIMEDOUT → Expired' => ['TIMEDOUT', PaymentStatus::Expired],
    'FAILED → Failed' => ['FAILED', PaymentStatus::Failed],
    'DECLINED → Failed' => ['DECLINED', PaymentStatus::Failed],
    'RESTRICTED → Failed' => ['RESTRICTED', PaymentStatus::Failed],
]);

it('maps every lifecycle status via fromStatus', function (string $status, PaymentStatus $expected): void {
    expect($this->mapper->fromStatus($status))->toBe($expected);
})->with('lifecycle_statuses');

it('maps a lifecycle status off an object via fromObject', function (string $status, PaymentStatus $expected): void {
    expect($this->mapper->fromObject(['status' => $status]))->toBe($expected);
})->with('lifecycle_statuses');

it('case-folds the status defensively', function (): void {
    expect($this->mapper->fromStatus('captured'))->toBe(PaymentStatus::Succeeded)
        ->and($this->mapper->fromStatus('  Authorized  '))->toBe(PaymentStatus::RequiresCapture)
        ->and($this->mapper->fromObject(['status' => 'DeClInEd']))->toBe(PaymentStatus::Failed);
});

it('throws loud on the UNKNOWN indeterminate status (routes to reconcile, never guesses)', function (): void {
    $this->mapper->fromStatus('UNKNOWN');
})->throws(UnmappedGatewayStatus::class);

it('throws on the INITIATED lifecycle status (the parser must 200-ignore it first)', function (): void {
    // INITIATED is the pre-redirect state; a lifecycle re-announcement is 200-ignored
    // by isIgnorableStatus() before fromStatus() is ever reached.
    $this->mapper->fromStatus('INITIATED');
})->throws(UnmappedGatewayStatus::class);

it('throws on an unknown lifecycle status', function (): void {
    $this->mapper->fromStatus('TOTALLY_BOGUS');
})->throws(UnmappedGatewayStatus::class);

it('throws on an empty/missing status', function (): void {
    $this->mapper->fromObject([]);
})->throws(UnmappedGatewayStatus::class);

it('carries the gateway and native status in the unmapped exception context', function (): void {
    try {
        $this->mapper->fromStatus('weird', ['gateway_reference' => 'chg_123']);
        $this->fail('expected UnmappedGatewayStatus');
    } catch (UnmappedGatewayStatus $e) {
        expect($e->context())->toMatchArray([
            'gateway' => 'tap',
            'gateway_reference' => 'chg_123',
        ])->and($e->context()['native_status'])->toContain('WEIRD');
    }
});

/**
 * fromCreateResponse — the CREATE-response eligibility axis (design §4.1), a
 * different vocabulary slice from the lifecycle table.
 */
dataset('create_response_statuses', [
    'INITIATED → Created (pre-redirect)' => ['INITIATED', PaymentStatus::Created],
    'AUTHORIZED → RequiresCapture (inline auth)' => ['AUTHORIZED', PaymentStatus::RequiresCapture],
    'CAPTURED → Succeeded (inline charge)' => ['CAPTURED', PaymentStatus::Succeeded],
    'FAILED → Failed (clean 200-decline)' => ['FAILED', PaymentStatus::Failed],
    'DECLINED → Failed (clean 200-decline)' => ['DECLINED', PaymentStatus::Failed],
]);

it('maps the create-response statuses', function (string $status, PaymentStatus $expected): void {
    expect($this->mapper->fromCreateResponse($status))->toBe($expected);
})->with('create_response_statuses');

it('case-folds the create-response status', function (): void {
    expect($this->mapper->fromCreateResponse('initiated'))->toBe(PaymentStatus::Created);
});

it('throws on an unknown create-response status', function (): void {
    $this->mapper->fromCreateResponse('teleported');
})->throws(UnmappedGatewayStatus::class);

it('carries the native create status in the unmapped context', function (): void {
    try {
        $this->mapper->fromCreateResponse('teleported', ['gateway_reference' => 'chg_9']);
        $this->fail('expected UnmappedGatewayStatus');
    } catch (UnmappedGatewayStatus $e) {
        expect($e->context())->toMatchArray([
            'gateway' => 'tap',
            'gateway_reference' => 'chg_9',
        ])->and($e->context()['native_status'])->toContain('TELEPORTED');
    }
});

/**
 * isIgnorableStatus — the INITIATED 200-ignore predicate (design §5.4).
 */
it('flags the INITIATED status (any casing) as ignorable', function (string $status): void {
    expect($this->mapper->isIgnorableStatus(['status' => $status]))->toBeTrue();
})->with(['INITIATED', 'initiated', 'InItIaTeD']);

it('does not flag any non-initiated status as ignorable', function (string $status): void {
    expect($this->mapper->isIgnorableStatus(['status' => $status]))->toBeFalse();
})->with(['CAPTURED', 'AUTHORIZED', 'VOID', 'CANCELLED', 'FAILED', 'UNKNOWN', '']);
