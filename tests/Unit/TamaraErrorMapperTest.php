<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Gateways\Tamara\TamaraErrorMapper;

beforeEach(function (): void {
    $this->mapper = new TamaraErrorMapper;
});

it('maps 401/403 to GatewayConfigurationException', function (int $status): void {
    $mapped = $this->mapper->map($status, ['message' => 'Unauthorized']);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->context())->toMatchArray(['gateway' => 'tamara', 'http_status' => $status]);
})->with([401, 403]);

it('gives a token/host-pairing hint when a 401 body carries no message', function (): void {
    $mapped = $this->mapper->map(401, []);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toContain('api-sandbox.tamara.co')
        ->and($mapped->getMessage())->toContain('api.tamara.co');
});

it('maps a 409 on cancel to a non-retryable cancel_not_authorised decline (status-first)', function (): void {
    $mapped = $this->mapper->map(409, ['message' => 'Cannot cancel orders in approved state'], ['operation' => 'cancel']);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('cancel_not_authorised')
        ->and($mapped->context())->toMatchArray(['business_rule' => 'cancel_not_authorised']);
});

it('maps the cancel-in-approved decline from the message alone when no operation is given', function (): void {
    $mapped = $this->mapper->map(400, ['message' => 'Cannot cancel orders in approved state']);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('cancel_not_authorised');
});

it('maps any 4xx on authorise to a benign non-retryable order_not_authorisable decline', function (int $status): void {
    $mapped = $this->mapper->map($status, ['message' => 'Order already authorised'], ['operation' => 'authorise']);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('order_not_authorisable')
        ->and($mapped->context())->toMatchArray(['business_rule' => 'order_not_authorisable']);
})->with([409, 400, 404, 422]);

it('maps an authorise conflict from the message alone when no operation is given', function (string $message): void {
    $mapped = $this->mapper->map(409, ['message' => $message]);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('order_not_authorisable');
})->with([
    'The order is already authorised.',
    'Order is not authorisable in its current state.',
]);

it('maps a capture-before-authorise 4xx to a capture_not_authorised decline', function (string $message): void {
    $mapped = $this->mapper->map(422, ['message' => $message], ['operation' => 'capture']);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('capture_not_authorised')
        ->and($mapped->context())->toMatchArray(['business_rule' => 'capture_not_authorised']);
})->with([
    'The order is not in authorised state.',
    'Order must be authorised before capture.',
    'The order is still in approved state.',
]);

it('does not let a capture state-message be mislabelled as an authorise conflict', function (): void {
    // Regression: "not in authorised state" contains the authorise needle, but the
    // explicit capture operation must resolve to capture_not_authorised.
    $mapped = $this->mapper->map(422, ['message' => 'The order is not in authorised state.'], ['operation' => 'capture']);

    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('capture_not_authorised');
});

it('maps a refund-before-capture 4xx to a refund_not_captured decline', function (string $message): void {
    $mapped = $this->mapper->map(400, ['message' => $message], ['operation' => 'refund']);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('refund_not_captured')
        ->and($mapped->context())->toMatchArray(['business_rule' => 'refund_not_captured']);
})->with([
    'The order has not been captured yet.',
    'Refund is only allowed after capture; the order is not captured.',
    'Amount must be captured before it can be refunded.',
]);

it('maps a 400 Unsupported Country/Currency to GatewayConfigurationException', function (): void {
    $mapped = $this->mapper->map(400, ['message' => 'Unsupported Country/Currency'], ['operation' => 'checkout']);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toBe('Unsupported Country/Currency');
});

it('maps a generic 4xx to GatewayConfigurationException', function (): void {
    $mapped = $this->mapper->map(400, ['message' => 'order_reference_id is required'], ['operation' => 'checkout']);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class);
});

it('does not invent a decline for a non-precondition refund 4xx (falls through to config error)', function (): void {
    // Tamara's design enumerates only refund_not_captured for refund; an unrelated
    // refund 4xx is a config/usage error, not a fabricated decline.
    $mapped = $this->mapper->map(400, ['message' => 'merchant_refund_id is malformed'], ['operation' => 'refund']);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class);
});

it('defensively maps a 5xx/429 to a retryable GatewayUnavailableException', function (int $status): void {
    expect($this->mapper->map($status, []))->toBeInstanceOf(GatewayUnavailableException::class);
})->with([500, 502, 503, 429]);

it('preserves the Tamara message and code in the context bag', function (): void {
    $mapped = $this->mapper->map(400, ['message' => 'Bad request', 'code' => 'invalid_request'], ['operation' => 'checkout']);

    expect($mapped->context())->toMatchArray([
        'tamara_message' => 'Bad request',
        'tamara_code' => 'invalid_request',
    ]);
});

it('extracts the code from an errors[] validation shape and exposes it as providerCode on a decline', function (): void {
    $mapped = $this->mapper->map(409, [
        'message' => 'Cannot cancel orders in approved state',
        'errors' => [['error_code' => 'order_not_cancellable']],
    ], ['operation' => 'cancel']);

    /** @var PaymentDeclinedException $mapped */
    expect($mapped->providerCode())->toBe('order_not_cancellable');
});

it('extracts a message from the first string leaf when no known key is present', function (): void {
    $mapped = $this->mapper->map(400, ['reason' => 'something specific went wrong'], ['operation' => 'checkout']);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toBe('something specific went wrong');
});

it('accepts and preserves extra caller context (operation + order id)', function (): void {
    $mapped = $this->mapper->map(400, ['message' => 'x'], ['operation' => 'refund', 'order_id' => 'ord_abc']);

    expect($mapped->context())->toMatchArray(['operation' => 'refund', 'order_id' => 'ord_abc']);
});
