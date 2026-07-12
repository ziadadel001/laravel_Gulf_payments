<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Gateways\Tabby\TabbyErrorMapper;

beforeEach(function (): void {
    $this->mapper = new TabbyErrorMapper;
});

it('maps 401/403 to GatewayConfigurationException', function (int $status): void {
    $mapped = $this->mapper->map($status, ['error' => 'invalid api key']);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->context())->toMatchArray(['gateway' => 'tabby', 'http_status' => $status]);
})->with([401, 403]);

it('gives a region-pairing hint when a 401 body carries no message', function (): void {
    $mapped = $this->mapper->map(401, []);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toContain('api.tabby.ai')
        ->and($mapped->getMessage())->toContain('sk_test_');
});

it('maps a 409 to a non-retryable refund_disputed_conflict decline', function (): void {
    $mapped = $this->mapper->map(409, ['error' => 'payment is disputed']);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('refund_disputed_conflict')
        ->and($mapped->context())->toMatchArray(['business_rule' => 'refund_disputed_conflict']);
});

it('lets the 409 status win over a "not closed" message (status-driven)', function (): void {
    // A 409 is always the disputed conflict, even if the body text mentions status.
    $mapped = $this->mapper->map(409, ['error' => 'payment is not closed and disputed']);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('refund_disputed_conflict');
});

it('maps the refund-before-close precondition to refund_not_closed', function (string $message): void {
    $mapped = $this->mapper->map(400, ['error' => $message]);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('refund_not_closed')
        ->and($mapped->context())->toMatchArray(['business_rule' => 'refund_not_closed']);
})->with([
    'You can only refund the payment that has Closed status.',
    'payment is not closed',
    'The payment has not been closed yet.',
]);

it('maps other recognized business rejections to a business_rule_rejected decline', function (string $message): void {
    $mapped = $this->mapper->map(400, ['error' => $message]);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('business_rule_rejected');
})->with([
    'Refund amount exceeds the captured amount.',
    'This payment has already been captured.',
    'The payment is expired.',
]);

it('maps a generic 4xx to GatewayConfigurationException', function (): void {
    $mapped = $this->mapper->map(400, ['error' => 'merchant_code is required']);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class);
});

it('maps a 404 incorrect-id body to GatewayConfigurationException', function (): void {
    $mapped = $this->mapper->map(404, ['error' => 'You are using an incorrect ID']);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toBe('You are using an incorrect ID');
});

it('defensively maps a 5xx/429 to a retryable GatewayUnavailableException', function (int $status): void {
    expect($this->mapper->map($status, []))->toBeInstanceOf(GatewayUnavailableException::class);
})->with([500, 502, 503, 429]);

it('preserves the Tabby message and errorType in the context bag', function (): void {
    $mapped = $this->mapper->map(400, ['error' => 'bad request', 'errorType' => 'invalid_request']);

    expect($mapped->context())->toMatchArray([
        'tabby_message' => 'bad request',
        'tabby_error_type' => 'invalid_request',
    ]);
});

it('exposes errorType as the providerCode on a decline', function (): void {
    $mapped = $this->mapper->map(409, ['error' => 'payment is disputed', 'errorType' => 'refund_conflict']);

    /** @var PaymentDeclinedException $mapped */
    expect($mapped->providerCode())->toBe('refund_conflict');
});

it('extracts a message from the first string leaf when no known key is present', function (): void {
    $mapped = $this->mapper->map(400, ['reason' => 'something specific went wrong']);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toBe('something specific went wrong');
});

it('prefers the error key over the message key for extraction', function (): void {
    $mapped = $this->mapper->map(400, ['error' => 'from-error', 'message' => 'from-message']);

    expect($mapped->getMessage())->toBe('from-error');
});

it('accepts extra caller context (e.g. payment id + operation)', function (): void {
    $mapped = $this->mapper->map(400, ['error' => 'x'], ['payment_id' => 'pay_abc', 'operation' => 'refund']);

    expect($mapped->context())->toMatchArray(['payment_id' => 'pay_abc', 'operation' => 'refund']);
});
