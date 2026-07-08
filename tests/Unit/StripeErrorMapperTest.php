<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\IdempotencyConflictException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Gateways\Stripe\StripeErrorMapper;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\CardException;
use Stripe\Exception\IdempotencyException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\PermissionException;
use Stripe\Exception\RateLimitException;
use Stripe\Exception\UnknownApiErrorException;

beforeEach(function () {
    $this->mapper = new StripeErrorMapper;
});

it('maps a CardException/decline to PaymentDeclinedException carrying codes', function () {
    $e = CardException::factory(
        'Your card was declined.',
        402,
        null,
        null,
        ['Request-Id' => 'req_decline_1'],
        'card_declined',
        'insufficient_funds',
    );

    $mapped = $this->mapper->map($e);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('insufficient_funds')
        ->and($mapped->providerCode())->toBe('card_declined')
        ->and($mapped->getPrevious())->toBe($e)
        ->and($mapped->context())->toMatchArray(['request_id' => 'req_decline_1']);
});

it('maps an ApiConnectionException to a retryable GatewayUnavailableException', function () {
    $e = ApiConnectionException::factory('Could not connect to Stripe.');

    $mapped = $this->mapper->map($e);

    expect($mapped)->toBeInstanceOf(GatewayUnavailableException::class)
        ->and($mapped->getPrevious())->toBe($e);
});

it('maps a RateLimitException to GatewayUnavailableException (before InvalidRequest)', function () {
    $e = RateLimitException::factory('Too many requests.', 429);

    expect($this->mapper->map($e))->toBeInstanceOf(GatewayUnavailableException::class);
});

it('maps an IdempotencyException to IdempotencyConflictException', function () {
    $e = IdempotencyException::factory(
        'Keys for idempotent requests can only be used with the same parameters.',
        400,
        null,
        null,
        ['Request-Id' => 'req_idem_1', 'Idempotency-Key' => 'order-42'],
    );

    $mapped = $this->mapper->map($e);

    expect($mapped)->toBeInstanceOf(IdempotencyConflictException::class)
        ->and($mapped->context())->toMatchArray(['idempotency_key' => 'order-42']);
});

it('maps an AuthenticationException to GatewayConfigurationException', function () {
    $e = AuthenticationException::factory('Invalid API Key provided.', 401);

    expect($this->mapper->map($e))->toBeInstanceOf(GatewayConfigurationException::class);
});

it('maps a PermissionException to GatewayConfigurationException', function () {
    $e = PermissionException::factory('The provided key does not have access.', 403);

    expect($this->mapper->map($e))->toBeInstanceOf(GatewayConfigurationException::class);
});

it('maps a 4xx InvalidRequestException to GatewayConfigurationException', function () {
    $e = InvalidRequestException::factory('No such payment_intent.', 404);

    expect($this->mapper->map($e))->toBeInstanceOf(GatewayConfigurationException::class);
});

it('maps a 5xx InvalidRequestException to a retryable GatewayUnavailableException', function () {
    $e = InvalidRequestException::factory('Server error.', 500);

    expect($this->mapper->map($e))->toBeInstanceOf(GatewayUnavailableException::class);
});

it('maps a generic 5xx ApiError to GatewayUnavailableException', function () {
    $e = UnknownApiErrorException::factory('Bad gateway.', 502);

    expect($this->mapper->map($e))->toBeInstanceOf(GatewayUnavailableException::class);
});

it('maps a generic non-5xx ApiError to GatewayConfigurationException', function () {
    $e = UnknownApiErrorException::factory('Unexpected.', 400);

    expect($this->mapper->map($e))->toBeInstanceOf(GatewayConfigurationException::class);
});

it('preserves the request id in the mapped context', function () {
    $e = ApiConnectionException::factory('down', null, null, null, ['Request-Id' => 'req_ctx_9']);

    expect($this->mapper->map($e)->context())->toMatchArray(['request_id' => 'req_ctx_9']);
});
