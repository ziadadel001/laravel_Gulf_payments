<?php

declare(strict_types=1);

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Gateways\Tabby\TabbyStatusMapper;

beforeEach(function (): void {
    $this->mapper = new TabbyStatusMapper;
});

/**
 * The case-folded table (design §3.8), NON-closed arms. Columns: raw status
 * (deliberately mixing webhook lowercase and REST UPPERCASE) → PaymentStatus.
 */
dataset('payment_statuses', [
    'authorized (webhook lowercase) → requires capture' => ['authorized', PaymentStatus::RequiresCapture],
    'AUTHORIZED (REST uppercase) → requires capture' => ['AUTHORIZED', PaymentStatus::RequiresCapture],
    'AuThOrIzEd (mixed) → requires capture' => ['AuThOrIzEd', PaymentStatus::RequiresCapture],
    'rejected (lowercase) → failed' => ['rejected', PaymentStatus::Failed],
    'REJECTED (uppercase) → failed' => ['REJECTED', PaymentStatus::Failed],
    'expired (lowercase) → expired' => ['expired', PaymentStatus::Expired],
    'EXPIRED (uppercase) → expired' => ['EXPIRED', PaymentStatus::Expired],
]);

it('maps every non-closed payment status, case-folded', function (string $status, PaymentStatus $expected): void {
    expect($this->mapper->fromPayment(['status' => $status]))->toBe($expected);
})->with('payment_statuses');

it('maps the two casings of authorized identically', function (): void {
    expect($this->mapper->fromPayment(['status' => 'authorized']))
        ->toBe($this->mapper->fromPayment(['status' => 'AUTHORIZED']))
        ->toBe(PaymentStatus::RequiresCapture);
});

/**
 * The CLOSED disambiguation matrix (design §3.8). CLOSED is overloaded across
 * three outcomes; the mapper consults captures[]/refunds[] sums.
 */
it('disambiguates a CLOSED zero-capture void to Canceled', function (string $status): void {
    // No captures, no refunds — the close was a void; currency is never touched.
    expect($this->mapper->fromPayment(['status' => $status, 'currency' => 'SAR']))
        ->toBe(PaymentStatus::Canceled)
        // Even with the arrays present but empty.
        ->and($this->mapper->fromPayment(['status' => $status, 'captures' => [], 'refunds' => []]))
        ->toBe(PaymentStatus::Canceled);
})->with(['closed', 'CLOSED']);

it('disambiguates a CLOSED full/partial capture (no refunds) to Succeeded', function (string $status): void {
    $payment = [
        'status' => $status,
        'currency' => 'SAR',
        'captures' => [['amount' => '300.00']],
        'refunds' => [],
    ];

    expect($this->mapper->fromPayment($payment))->toBe(PaymentStatus::Succeeded);
})->with(['closed', 'CLOSED']);

it('sums multiple partial captures and still resolves CLOSED to Succeeded', function (): void {
    $payment = [
        'status' => 'CLOSED',
        'currency' => 'SAR',
        'captures' => [['amount' => '100.00'], ['amount' => '200.00']],
    ];

    expect($this->mapper->fromPayment($payment))->toBe(PaymentStatus::Succeeded);
});

it('disambiguates a CLOSED with refunds to Refunded regardless of capture total', function (): void {
    $payment = [
        'status' => 'closed',
        'currency' => 'SAR',
        'captures' => [['amount' => '300.00']],
        'refunds' => [['amount' => '100.00']],
    ];

    expect($this->mapper->fromPayment($payment))->toBe(PaymentStatus::Refunded);
});

it('sums multiple refunds and still resolves CLOSED to Refunded', function (): void {
    $payment = [
        'status' => 'CLOSED',
        'currency' => 'KWD',
        'captures' => [['amount' => '12.500']],
        'refunds' => [['amount' => '2.500'], ['amount' => '4.000']],
    ];

    expect($this->mapper->fromPayment($payment))->toBe(PaymentStatus::Refunded);
});

it('honors KWD 3-decimal precision when summing CLOSED capture ledgers', function (): void {
    $payment = [
        'status' => 'CLOSED',
        'currency' => 'KWD',
        'captures' => [['amount' => '12.500']],
    ];

    expect($this->mapper->fromPayment($payment))->toBe(PaymentStatus::Succeeded);
});

it('throws on an unknown payment status', function (): void {
    $this->mapper->fromPayment(['status' => 'TOTALLY_BOGUS']);
})->throws(UnmappedGatewayStatus::class);

it('throws on an empty/missing payment status', function (): void {
    $this->mapper->fromPayment([]);
})->throws(UnmappedGatewayStatus::class);

it('throws on the CREATED payment status (the parser must 200-ignore it first)', function (): void {
    $this->mapper->fromPayment(['status' => 'created']);
})->throws(UnmappedGatewayStatus::class);

it('carries the gateway and native status in the unmapped exception context', function (): void {
    try {
        $this->mapper->fromPayment(['status' => 'weird'], ['gateway_reference' => 'pay_123']);
        $this->fail('expected UnmappedGatewayStatus');
    } catch (UnmappedGatewayStatus $e) {
        expect($e->context())->toMatchArray([
            'gateway' => 'tabby',
            'gateway_reference' => 'pay_123',
        ])->and($e->context()['native_status'])->toContain('WEIRD');
    }
});

/**
 * isIgnorableStatus — the `created` 200-ignore predicate (design §3.8/§3.9).
 */
it('flags the created status (either casing) as ignorable', function (string $status): void {
    expect($this->mapper->isIgnorableStatus(['status' => $status]))->toBeTrue();
})->with(['created', 'CREATED', 'CrEaTeD']);

it('does not flag any non-created status as ignorable', function (string $status): void {
    expect($this->mapper->isIgnorableStatus(['status' => $status]))->toBeFalse();
})->with(['authorized', 'CLOSED', 'rejected', 'expired', '']);

/**
 * fromCreateSession — the checkout-session eligibility axis (design §3.1/§3.8).
 */
dataset('create_session_statuses', [
    'created → Created' => ['created', PaymentStatus::Created],
    'rejected → Failed (clean 200-decline)' => ['rejected', PaymentStatus::Failed],
]);

it('maps the eligible/rejected create-session statuses', function (string $status, PaymentStatus $expected): void {
    expect($this->mapper->fromCreateSession($status))->toBe($expected);
})->with('create_session_statuses');

it('throws loud on the tokenized-only create-session statuses', function (string $status): void {
    $this->mapper->fromCreateSession($status);
})->with(['expired', 'approved'])->throws(UnmappedGatewayStatus::class);

it('throws on an unknown create-session status', function (): void {
    $this->mapper->fromCreateSession('teleported');
})->throws(UnmappedGatewayStatus::class);

it('carries the native session status in the create-session unmapped context', function (): void {
    try {
        $this->mapper->fromCreateSession('approved', ['gateway_reference' => 'sess_9']);
        $this->fail('expected UnmappedGatewayStatus');
    } catch (UnmappedGatewayStatus $e) {
        expect($e->context())->toMatchArray([
            'gateway' => 'tabby',
            'gateway_reference' => 'sess_9',
        ])->and($e->context()['native_status'])->toContain('approved');
    }
});
