<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Gateways\PayPal\PayPalErrorMapper;

/**
 * v2.11.0 (PayPal) — the {name, details[].issue, debug_id} → package-exception mapper
 * (design §8). Classification axis = details[0].issue first, then name; debug_id in EVERY
 * context. Distinct const/function names (Pest single-process).
 */
function paypalEmBody(string $issue, ?string $name = null, string $debugId = 'debug-abc-123', string $description = 'A problem occurred'): array
{
    $body = ['debug_id' => $debugId, 'message' => 'Top-level message'];
    if ($name !== null) {
        $body['name'] = $name;
    }
    if ($issue !== '') {
        $body['details'] = [['issue' => $issue, 'description' => $description]];
    }

    return $body;
}

beforeEach(fn () => $this->mapper = new PayPalErrorMapper);

it('maps a 401 to a credentials GatewayConfigurationException with debug_id in context', function (): void {
    $mapped = $this->mapper->map(401, paypalEmBody('', null, 'dbg-401'));

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->context())->toMatchArray(['debug_id' => 'dbg-401', 'http_status' => 401]);
});

it('maps genuine decline issues to a PaymentDeclinedException', function (string $issue, string $declineCode): void {
    $mapped = $this->mapper->map(422, paypalEmBody($issue));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe($declineCode)
        ->and($mapped->providerCode())->toBe($issue)
        ->and($mapped->context())->toMatchArray(['debug_id' => 'debug-abc-123', 'paypal_issue' => $issue]);
})->with([
    ['INSTRUMENT_DECLINED', 'instrument_declined'],
    ['PAYER_CANNOT_PAY', 'payer_cannot_pay'],
    ['TRANSACTION_REFUSED', 'transaction_refused'],
    ['PAYEE_BLOCKED_TRANSACTION', 'payee_blocked_transaction'],
]);

it('maps the benign-final authorizeOrder states to a specific-reason decline (no-retry)', function (string $issue, string $declineCode): void {
    $mapped = $this->mapper->map(422, paypalEmBody($issue));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe($declineCode);
})->with([
    ['ORDER_NOT_APPROVED', 'order_not_approved'],
    ['ORDER_ALREADY_CAPTURED', 'order_already_captured'],
    ['AUTHORIZATION_ALREADY_CAPTURED', 'authorization_already_captured'],
    ['ORDER_EXPIRED', 'order_expired'],
]);

it('maps the precondition issues to distinct-reason declines', function (string $issue, string $declineCode): void {
    $mapped = $this->mapper->map(422, paypalEmBody($issue));

    /** @var PaymentDeclinedException $mapped */
    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class)
        ->and($mapped->declineCode())->toBe($declineCode);
})->with([
    ['AUTHORIZATION_VOIDED', 'authorization_already_voided'],
    ['MAX_CAPTURE_COUNT_EXCEEDED', 'max_capture_count_exceeded'],
    ['CAPTURE_FULLY_REFUNDED', 'capture_fully_refunded'],
    ['REFUND_AMOUNT_EXCEEDED', 'refund_exceeds_capture'],
]);

it('maps DUPLICATE_INVOICE_ID to a benign duplicate_invoice_id decline (idempotency echo)', function (): void {
    $mapped = $this->mapper->map(422, paypalEmBody('DUPLICATE_INVOICE_ID'));

    /** @var PaymentDeclinedException $mapped */
    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class)
        ->and($mapped->declineCode())->toBe('duplicate_invoice_id');
});

it('maps config-class issues to a GatewayConfigurationException', function (string $issue): void {
    $mapped = $this->mapper->map(422, paypalEmBody($issue));

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->context())->toMatchArray(['paypal_issue' => $issue]);
})->with([
    'CURRENCY_NOT_SUPPORTED',
    'INVALID_CURRENCY_CODE',
    'DECIMALS_NOT_SUPPORTED',
    'INVALID_RESOURCE_ID',
    'PERMISSION_DENIED',
    'NOT_AUTHORIZED',
    'WEBHOOK_ID_INVALID',
]);

it('falls back to the top-level name when there is no details[].issue', function (): void {
    // name-axis: INSTRUMENT_DECLINED as the name (no details) → still a decline.
    $mapped = $this->mapper->map(422, ['name' => 'INSTRUMENT_DECLINED', 'debug_id' => 'dbg', 'message' => 'x']);

    /** @var PaymentDeclinedException $mapped */
    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class)
        ->and($mapped->declineCode())->toBe('instrument_declined');
});

it('classifies an unrecognized 422 as a decline and an unrecognized 400 as a config error', function (): void {
    expect($this->mapper->map(422, paypalEmBody('SOMETHING_NEW')))->toBeInstanceOf(PaymentDeclinedException::class)
        ->and($this->mapper->map(400, paypalEmBody('SOMETHING_NEW')))->toBeInstanceOf(GatewayConfigurationException::class);
});

it('defensively maps a 5xx/429 to a retryable GatewayUnavailableException', function (int $status): void {
    expect($this->mapper->map($status, paypalEmBody('')))->toBeInstanceOf(GatewayUnavailableException::class);
})->with([500, 502, 503, 429]);

it('threads the PayPal debug_id and issue into every mapped exception context', function (): void {
    $mapped = $this->mapper->map(422, paypalEmBody('INSTRUMENT_DECLINED', null, 'dbg-xyz-999'));

    expect($mapped->context())->toMatchArray([
        'gateway' => 'paypal',
        'debug_id' => 'dbg-xyz-999',
        'paypal_issue' => 'INSTRUMENT_DECLINED',
    ]);
});
