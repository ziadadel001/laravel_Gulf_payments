<?php

declare(strict_types=1);

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Gateways\PayPal\PayPalStatusMapper;

/**
 * v2.9.0/v2.11.0 (PayPal) — the COMPOSITE fromOrder mapper (design §7): the state key is the
 * whole order object (intent + order.status + nested captures/authorizations/refunds), not a
 * scalar. Distinct const/function names (Pest single-process).
 */
function paypalSmOrder(string $intent, string $status, array $captures = [], array $auths = [], ?array $refunds = null): array
{
    $payments = [];
    if ($captures !== []) {
        $payments['captures'] = $captures;
    }
    if ($auths !== []) {
        $payments['authorizations'] = $auths;
    }
    if ($refunds !== null) {
        $payments['refunds'] = $refunds;
    }

    return ['intent' => $intent, 'status' => $status, 'purchase_units' => [['payments' => $payments]]];
}

function paypalSmCapture(string $status, string $value = '100.00'): array
{
    return ['id' => 'CAP-'.$status, 'status' => $status, 'amount' => ['currency_code' => 'USD', 'value' => $value]];
}

function paypalSmAuth(string $status): array
{
    return ['id' => 'AUTH-'.$status, 'status' => $status];
}

function paypalSmRefund(string $status, string $value = '40.00'): array
{
    return ['id' => 'REF-'.$status, 'status' => $status, 'amount' => ['currency_code' => 'USD', 'value' => $value]];
}

beforeEach(fn () => $this->mapper = new PayPalStatusMapper);

// ── null-ignore initiation states ─────────────────────────────────────────────

it('null-ignores the initiation order statuses (webhook/return channels)', function (string $status): void {
    expect($this->mapper->fromOrder(paypalSmOrder('CAPTURE', $status)))->toBeNull();
})->with(['CREATED', 'SAVED', 'PAYER_ACTION_REQUIRED']);

// ── APPROVED / VOIDED / PENDING at the order level ────────────────────────────

it('maps APPROVED with no landed capture/auth to Processing', function (): void {
    expect($this->mapper->fromOrder(paypalSmOrder('CAPTURE', 'APPROVED')))->toBe(PaymentStatus::Processing);
});

it('maps a capture PENDING (eCheck) to Processing', function (): void {
    expect($this->mapper->fromOrder(paypalSmOrder('CAPTURE', 'COMPLETED', [paypalSmCapture('PENDING')])))
        ->toBe(PaymentStatus::Processing);
});

it('maps a VOIDED order to Canceled', function (): void {
    expect($this->mapper->fromOrder(paypalSmOrder('CAPTURE', 'VOIDED')))->toBe(PaymentStatus::Canceled);
});

// ── capture-derived (CAPTURE intent) ──────────────────────────────────────────

it('maps a COMPLETED capture to Succeeded', function (): void {
    expect($this->mapper->fromOrder(paypalSmOrder('CAPTURE', 'COMPLETED', [paypalSmCapture('COMPLETED')])))
        ->toBe(PaymentStatus::Succeeded);
});

it('maps a PARTIALLY_REFUNDED capture to PartiallyRefunded', function (): void {
    expect($this->mapper->fromOrder(paypalSmOrder('CAPTURE', 'COMPLETED', [paypalSmCapture('PARTIALLY_REFUNDED')])))
        ->toBe(PaymentStatus::PartiallyRefunded);
});

it('maps a lone REFUNDED capture to Refunded, but REFUNDED + a whole COMPLETED to PartiallyRefunded', function (): void {
    expect($this->mapper->fromOrder(paypalSmOrder('CAPTURE', 'COMPLETED', [paypalSmCapture('REFUNDED')])))
        ->toBe(PaymentStatus::Refunded)
        ->and($this->mapper->fromOrder(paypalSmOrder('CAPTURE', 'COMPLETED', [paypalSmCapture('REFUNDED'), paypalSmCapture('COMPLETED')])))
        ->toBe(PaymentStatus::PartiallyRefunded);
});

it('maps a DECLINED/FAILED capture to Failed', function (string $status): void {
    expect($this->mapper->fromOrder(paypalSmOrder('CAPTURE', 'COMPLETED', [paypalSmCapture($status)])))
        ->toBe(PaymentStatus::Failed);
})->with(['DECLINED', 'FAILED']);

// ── AUTHORIZE-intent: the hold dominates until fully captured ──────────────────

it('maps an AUTHORIZE order with an active authorization to RequiresCapture', function (string $authStatus): void {
    // order.status COMPLETED (PayPal reads COMPLETED when merely authorized) — the hold wins.
    expect($this->mapper->fromOrder(paypalSmOrder('AUTHORIZE', 'COMPLETED', [], [paypalSmAuth($authStatus)])))
        ->toBe(PaymentStatus::RequiresCapture);
})->with(['CREATED', 'PENDING', 'PARTIALLY_CAPTURED']);

it('maps an AUTHORIZE authorization VOIDED or EXPIRED to Canceled (§0.9 — no requires_capture→expired edit)', function (string $authStatus): void {
    expect($this->mapper->fromOrder(paypalSmOrder('AUTHORIZE', 'COMPLETED', [], [paypalSmAuth($authStatus)])))
        ->toBe(PaymentStatus::Canceled);
})->with(['VOIDED', 'EXPIRED']);

it('maps an AUTHORIZE authorization DENIED to Failed', function (): void {
    expect($this->mapper->fromOrder(paypalSmOrder('AUTHORIZE', 'COMPLETED', [], [paypalSmAuth('DENIED')])))
        ->toBe(PaymentStatus::Failed);
});

it('defers to the capture-derived Succeeded once an AUTHORIZE hold is CAPTURED', function (): void {
    $order = paypalSmOrder('AUTHORIZE', 'COMPLETED', [paypalSmCapture('COMPLETED')], [paypalSmAuth('CAPTURED')]);
    expect($this->mapper->fromOrder($order))->toBe(PaymentStatus::Succeeded);
});

// ── loud on unknown (never guess) ─────────────────────────────────────────────

it('throws loud (UnmappedGatewayStatus) on an unknown order status / intent / capture / auth status', function (array $order): void {
    expect(fn () => $this->mapper->fromOrder($order))->toThrow(UnmappedGatewayStatus::class);
})->with([
    'unknown order status' => [['intent' => 'CAPTURE', 'status' => 'WEIRD', 'purchase_units' => [[]]]],
    'unknown intent' => [['intent' => 'SUBSCRIBE', 'status' => 'APPROVED', 'purchase_units' => [[]]]],
    'unknown capture status' => [['intent' => 'CAPTURE', 'status' => 'COMPLETED', 'purchase_units' => [['payments' => ['captures' => [['status' => 'MAGIC']]]]]]],
    'unknown auth status' => [['intent' => 'AUTHORIZE', 'status' => 'COMPLETED', 'purchase_units' => [['payments' => ['authorizations' => [['status' => 'MAGIC']]]]]]],
]);

it('carries the loud-failure context', function (): void {
    try {
        $this->mapper->fromOrder(['intent' => 'CAPTURE', 'status' => 'WEIRD', 'purchase_units' => [[]]], ['order_id' => 'X']);
        expect(false)->toBeTrue();
    } catch (UnmappedGatewayStatus $e) {
        expect($e->context())->toMatchArray(['order_id' => 'X']);
    }
});

// ── cumulative money helpers (the overlay bookkeeping) ────────────────────────

it('sums the cumulative captured minor over COMPLETED / REFUNDED / PARTIALLY_REFUNDED captures', function (): void {
    $order = paypalSmOrder('CAPTURE', 'COMPLETED', [
        paypalSmCapture('COMPLETED', '60.00'),
        paypalSmCapture('PARTIALLY_REFUNDED', '40.00'),
        paypalSmCapture('PENDING', '99.00'),   // NOT counted (not a landed capture)
    ]);

    expect($this->mapper->cumulativeCapturedMinor($order))->toBe(10000); // 60.00 + 40.00
});

it('returns null cumulative refunded when the order GET does NOT expose refunds[] (the Tap-F1 fallback)', function (): void {
    // No 'refunds' key → null (status-confirm only; amountRefunded stays null).
    expect($this->mapper->cumulativeRefundedMinor(paypalSmOrder('CAPTURE', 'COMPLETED', [paypalSmCapture('PARTIALLY_REFUNDED')])))
        ->toBeNull();
});

it('sums the cumulative refunded minor over COMPLETED refunds when refunds[] is exposed', function (): void {
    $order = paypalSmOrder('CAPTURE', 'COMPLETED', [paypalSmCapture('PARTIALLY_REFUNDED')], [], [
        paypalSmRefund('COMPLETED', '30.00'),
        paypalSmRefund('PENDING', '10.00'),   // PENDING does NOT move the ledger
    ]);

    expect($this->mapper->cumulativeRefundedMinor($order))->toBe(3000); // only the COMPLETED 30.00
});
