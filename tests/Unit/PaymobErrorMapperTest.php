<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Gateways\Paymob\PaymobErrorMapper;

beforeEach(function (): void {
    $this->mapper = new PaymobErrorMapper;
});

it('maps 401/403 to GatewayConfigurationException', function (int $status): void {
    $mapped = $this->mapper->map($status, ['message' => 'Invalid token']);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->context())->toMatchArray(['gateway' => 'paymob', 'http_status' => $status]);
})->with([401, 403]);

it('maps the same-day void business rule to a non-retryable PaymentDeclinedException', function (): void {
    $mapped = $this->mapper->map(400, ['message' => 'Transaction has already been settled and cannot be voided.']);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('void_window_elapsed')
        ->and($mapped->context())->toMatchArray(['business_rule' => 'same_day_void_only']);
});

it('maps a refund-exceeds business rule to PaymentDeclinedException', function (): void {
    $mapped = $this->mapper->map(400, ['message' => 'Refund amount exceeds the transaction amount.']);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('business_rule_rejected');
});

it('maps a generic 4xx to GatewayConfigurationException', function (): void {
    $mapped = $this->mapper->map(400, ['message' => 'Invalid integration_id for the selected currency.']);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class);
});

it('preserves the Paymob message and code in the context bag', function (): void {
    $mapped = $this->mapper->map(400, ['message' => 'Bad request', 'code' => 4020]);

    expect($mapped->context())->toMatchArray([
        'paymob_message' => 'Bad request',
        'paymob_code' => '4020',
    ]);
});

it('extracts a message from a Paymob field-validation body shape', function (): void {
    $mapped = $this->mapper->map(422, ['amount_cents' => ['This field is required.']]);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toBe('This field is required.');
});

it('defensively maps a 5xx/429 to a retryable GatewayUnavailableException', function (int $status): void {
    expect($this->mapper->map($status, []))->toBeInstanceOf(GatewayUnavailableException::class);
})->with([500, 502, 429]);

it('accepts extra caller context (e.g. transaction id)', function (): void {
    $mapped = $this->mapper->map(400, ['message' => 'x'], ['transaction_id' => '574588']);

    expect($mapped->context())->toMatchArray(['transaction_id' => '574588']);
});
