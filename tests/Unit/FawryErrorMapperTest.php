<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Gateways\Fawry\FawryErrorMapper;

beforeEach(function (): void {
    $this->mapper = new FawryErrorMapper;
});

/**
 * A Fawry failure body. Fawry embeds `statusCode` (a JSON number) + `statusDescription`
 * in BOTH real HTTP errors AND HTTP-200 bodies (the 200-with-error-body trap, design §3.7).
 *
 * @return array<string, mixed>
 */
function fawryErrorBody(int|string $statusCode, string $description = 'Failure', ?string $failureErrorCode = null): array
{
    $body = [
        'statusCode' => $statusCode,
        'statusDescription' => $description,
    ];

    if ($failureErrorCode !== null) {
        $body['failureErrorCode'] = $failureErrorCode;
    }

    return $body;
}

// ── The config/credential status codes → GatewayConfigurationException (design §3.7) ──

it('maps 9901 (invalid merchant code) to a GatewayConfigurationException', function (): void {
    $mapped = $this->mapper->map(200, fawryErrorBody(9901, 'Invalid merchant code'));

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toContain('9901')
        ->and($mapped->context())->toMatchArray([
            'gateway' => 'fawry',
            'fawry_status_code' => '9901',
        ]);
});

it('maps 9946 (invalid signature) to a GatewayConfigurationException pinning the two traps', function (): void {
    $mapped = $this->mapper->map(200, fawryErrorBody(9946, 'Invalid signature'));

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        // the marquee diagnosis pins the per-endpoint FIELD ORDER + the 2dp amount format:
        ->and($mapped->getMessage())->toContain('FIELD ORDER')
        ->and($mapped->getMessage())->toContain('2dp')
        ->and($mapped->getMessage())->toContain('NOT HMAC')
        ->and($mapped->context()['fawry_status_code'])->toBe('9946');
});

it('maps 9938 (order not found) to a GatewayConfigurationException (bad reference)', function (): void {
    $mapped = $this->mapper->map(200, fawryErrorBody(9938, 'Order not found'));

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toContain('9938');
});

// ── Refund business preconditions → PaymentDeclinedException (design §3.7) ───────

it('maps 9935 (refund exceeds paid) to a refund_exceeds_paid decline', function (): void {
    $mapped = $this->mapper->map(200, fawryErrorBody(9935, 'Refund amount exceeds the paid amount'));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('refund_exceeds_paid')
        ->and($mapped->providerCode())->toBe('9935')
        ->and($mapped->context())->toMatchArray(['business_rule' => 'refund_exceeds_paid']);
});

it('maps 9954 (order not yet paid) to a refund_precondition decline', function (): void {
    $mapped = $this->mapper->map(200, fawryErrorBody(9954, 'Order not paid yet'));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('refund_precondition')
        ->and($mapped->providerCode())->toBe('9954');
});

// ── Card/auth declines — the failureErrorCode family (design §3.7) ──────────────

it('maps a card/auth decline (failureErrorCode present) to a declined decline, preserving the native code', function (): void {
    $mapped = $this->mapper->map(200, fawryErrorBody('9999', 'Card declined by issuer', '10005'));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('declined')
        // the NATIVE card failure code is preserved as the provider code:
        ->and($mapped->providerCode())->toBe('10005')
        ->and($mapped->getMessage())->toBe('Card declined by issuer')
        ->and($mapped->context())->toMatchArray(['fawry_failure_error_code' => '10005']);
});

// ── Transport / defensive 5xx / 429 → GatewayUnavailableException ───────────────

it('defensively maps a 5xx/429 to a retryable GatewayUnavailableException', function (int $status): void {
    expect($this->mapper->map($status, []))->toBeInstanceOf(GatewayUnavailableException::class);
})->with([500, 502, 503, 429]);

it('prefers the transport branch even when a status code is present in a 5xx body', function (): void {
    // A 5xx is a transport-class failure regardless of body — retryable.
    expect($this->mapper->map(503, fawryErrorBody(9946, 'Invalid signature')))
        ->toBeInstanceOf(GatewayUnavailableException::class);
});

// ── Fallthrough — never a silent success (design §3.7) ──────────────────────────

it('maps an unknown status code (no failureErrorCode) to a plain GatewayConfigurationException with the description', function (): void {
    $mapped = $this->mapper->map(400, fawryErrorBody(9902, 'Some unlisted error'));

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toBe('Some unlisted error');
});

it('falls back to a generic message when the body carries no description', function (): void {
    $mapped = $this->mapper->map(400, ['statusCode' => 9902]);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toBe('Fawry rejected the request.');
});

// ── Coercion + context (design §3.7) ────────────────────────────────────────────

it('reads a string statusCode identically to an integer one', function (): void {
    $mapped = $this->mapper->map(200, fawryErrorBody('9935', 'Refund exceeds paid'));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('refund_exceeds_paid');
});

it('preserves the Fawry statusCode, statusDescription, and failureErrorCode in the context bag', function (): void {
    $mapped = $this->mapper->map(200, fawryErrorBody(9999, 'Card declined', '10005'), ['operation' => 'charge']);

    expect($mapped->context())->toMatchArray([
        'gateway' => 'fawry',
        'http_status' => 200,
        'fawry_status_code' => '9999',
        'fawry_status_description' => 'Card declined',
        'fawry_failure_error_code' => '10005',
        'operation' => 'charge',
    ]);
});

it('accepts extra caller context (e.g. merchantRefNum + operation)', function (): void {
    $mapped = $this->mapper->map(200, fawryErrorBody(9938, 'Order not found'), [
        'merchant_ref_num' => 'gp-1f2e3d4c',
        'operation' => 'refund',
    ]);

    expect($mapped->context())->toMatchArray([
        'merchant_ref_num' => 'gp-1f2e3d4c',
        'operation' => 'refund',
    ]);
});
