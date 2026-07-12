<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Gateways\Tap\TapErrorMapper;

beforeEach(function (): void {
    $this->mapper = new TapErrorMapper;
});

/**
 * Build Tap's canonical error body shape: {"errors":[{"code","description"}]}.
 *
 * @return array<string, mixed>
 */
function tapErrorBody(string $code, string $description): array
{
    return ['errors' => [['code' => $code, 'description' => $description]]];
}

it('maps 401/403 to GatewayConfigurationException', function (int $status): void {
    $mapped = $this->mapper->map($status, tapErrorBody('401', 'invalid api credentials'));

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->context())->toMatchArray(['gateway' => 'tap', 'http_status' => $status]);
})->with([401, 403]);

it('gives a key-prefix hint when a 401 body carries no message', function (): void {
    $mapped = $this->mapper->map(401, []);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toContain('sk_test_')
        ->and($mapped->getMessage())->toContain('hashstring');
});

it('maps a void against a missing authorize (code 1115) to void_authorize_not_found', function (): void {
    $mapped = $this->mapper->map(400, tapErrorBody('1115', 'Authorize not found'));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('void_authorize_not_found')
        ->and($mapped->providerCode())->toBe('1115')
        ->and($mapped->context())->toMatchArray(['business_rule' => 'void_authorize_not_found']);
});

it('recognizes the authorize-not-found decline from the message when the code differs', function (string $message): void {
    $mapped = $this->mapper->map(404, ['errors' => [['code' => '9999', 'description' => $message]]]);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('void_authorize_not_found');
})->with([
    'The authorization was not found.',
    'authorize does not exist',
    'This authorization cannot be voided.',
]);

it('maps a refund-before-capture precondition to refund_precondition', function (string $message): void {
    $mapped = $this->mapper->map(400, tapErrorBody('2107', $message));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('refund_precondition')
        ->and($mapped->context())->toMatchArray(['business_rule' => 'refund_precondition']);
})->with([
    'The charge is not captured yet.',
    'This charge cannot be refunded in its current state.',
    'The charge is uncaptured and not refundable.',
]);

it('maps other recognized business rejections to a business_rule_rejected decline', function (string $message): void {
    $mapped = $this->mapper->map(400, tapErrorBody('3000', $message));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('business_rule_rejected');
})->with([
    'The refund amount exceeds the captured amount.',
    'This card was declined.',
    'This charge was already refunded.',
]);

it('maps a generic 4xx to GatewayConfigurationException', function (): void {
    $mapped = $this->mapper->map(400, tapErrorBody('1105', 'source id is required'));

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toBe('source id is required');
});

it('maps a 404 unknown-id body to GatewayConfigurationException', function (): void {
    $mapped = $this->mapper->map(404, tapErrorBody('1104', 'No such charge'));

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toBe('No such charge');
});

it('defensively maps a 5xx/429 to a retryable GatewayUnavailableException', function (int $status): void {
    expect($this->mapper->map($status, []))->toBeInstanceOf(GatewayUnavailableException::class);
})->with([500, 502, 503, 429]);

it('preserves the Tap description and code in the context bag', function (): void {
    $mapped = $this->mapper->map(400, tapErrorBody('1105', 'bad request'));

    expect($mapped->context())->toMatchArray([
        'tap_message' => 'bad request',
        'tap_code' => '1105',
    ]);
});

it('exposes the errors[].code as the providerCode on a decline', function (): void {
    $mapped = $this->mapper->map(400, tapErrorBody('1115', 'Authorize not found'));

    /** @var PaymentDeclinedException $mapped */
    expect($mapped->providerCode())->toBe('1115');
});

it('extracts the description from the errors array shape', function (): void {
    $mapped = $this->mapper->map(400, ['errors' => [['code' => '1105', 'description' => 'specific tap error']]]);

    expect($mapped->getMessage())->toBe('specific tap error');
});

it('falls back to a top-level message when errors is absent', function (): void {
    $mapped = $this->mapper->map(400, ['message' => 'flat message shape']);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toBe('flat message shape');
});

it('accepts extra caller context (e.g. charge id + operation)', function (): void {
    $mapped = $this->mapper->map(400, tapErrorBody('1105', 'x'), ['charge_id' => 'chg_abc', 'operation' => 'refund']);

    expect($mapped->context())->toMatchArray(['charge_id' => 'chg_abc', 'operation' => 'refund']);
});
