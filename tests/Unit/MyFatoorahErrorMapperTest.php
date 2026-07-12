<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahErrorMapper;

beforeEach(function (): void {
    $this->mapper = new MyFatoorahErrorMapper;
});

it('maps 401/403 to GatewayConfigurationException with the country-scope hint', function (int $status): void {
    $mapped = $this->mapper->map($status, ['IsSuccess' => false, 'Message' => '']);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toContain('country-scoped')
        ->and($mapped->context())->toMatchArray(['gateway' => 'myfatoorah', 'http_status' => $status]);
})->with([401, 403]);

it('maps an over-refund to a non-retryable PaymentDeclinedException', function (string $message): void {
    $mapped = $this->mapper->map(422, ['IsSuccess' => false, 'Message' => $message]);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('refund_exceeds_remaining')
        ->and($mapped->context())->toMatchArray(['business_rule' => 'refund_exceeds_remaining']);
})->with([
    'This charge has been totally refunded.',
    'Invoice already refunded.',
    'Amount exceeds the remaining refundable value.',
]);

it('maps a 2xx envelope failure (IsSuccess=false) per its message', function (): void {
    // DESIGN §3.6: the driver routes a 2xx with IsSuccess !== true here, passing
    // the HTTP status (200) as-is — an over-refund message still declines.
    $mapped = $this->mapper->map(200, ['IsSuccess' => false, 'Message' => 'Charge already fully refunded.']);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('refund_exceeds_remaining');
});

it('maps a recognized business decline to PaymentDeclinedException', function (): void {
    $mapped = $this->mapper->map(422, ['IsSuccess' => false, 'Message' => 'The card was declined by the issuer.']);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('business_rule_rejected');
});

it('maps a generic 4xx to GatewayConfigurationException', function (): void {
    $mapped = $this->mapper->map(400, ['IsSuccess' => false, 'Message' => 'Invalid InvoiceValue for the selected currency.']);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class);
});

it('extracts the message from the first ValidationErrors[].Error and records the names', function (): void {
    $mapped = $this->mapper->map(422, [
        'IsSuccess' => false,
        'Message' => null,
        'ValidationErrors' => [
            ['Name' => 'CustomerName', 'Error' => 'CustomerName is required.'],
            ['Name' => 'InvoiceValue', 'Error' => 'InvoiceValue must be greater than 0.'],
        ],
    ]);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toBe('CustomerName is required.')
        ->and($mapped->context())->toMatchArray([
            'myfatoorah_message' => 'CustomerName is required.',
            'myfatoorah_validation' => ['CustomerName', 'InvoiceValue'],
        ]);
});

it('defensively maps a 5xx/429 to a retryable GatewayUnavailableException', function (int $status): void {
    expect($this->mapper->map($status, []))->toBeInstanceOf(GatewayUnavailableException::class);
})->with([500, 502, 429]);

it('accepts extra caller context (e.g. the refund key)', function (): void {
    $mapped = $this->mapper->map(400, ['Message' => 'x'], ['key' => '6424767', 'keytype' => 'InvoiceId']);

    expect($mapped->context())->toMatchArray(['key' => '6424767', 'keytype' => 'InvoiceId']);
});
