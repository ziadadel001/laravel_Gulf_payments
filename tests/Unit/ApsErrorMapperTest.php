<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Gateways\Aps\ApsErrorMapper;

beforeEach(function (): void {
    $this->mapper = new ApsErrorMapper;
});

/**
 * An APS failure body: `response_code` (5 digits = status(2) + message(3)),
 * `response_message`, `status`.
 *
 * @return array<string, mixed>
 */
function apsErrorBody(string $responseCode, string $message = 'Failure', ?string $status = null): array
{
    return [
        'response_code' => $responseCode,
        'response_message' => $message,
        'status' => $status ?? substr($responseCode, 0, 2),
    ];
}

// ── The crossed-phrase signature mismatch — the marquee diagnosis (§5.4, §8) ────

it('maps message code 008 (signature mismatch) to a crossed-phrase GatewayConfigurationException', function (): void {
    $mapped = $this->mapper->map(200, apsErrorBody('00008', 'Signature mismatch'));

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toContain('SHA REQUEST phrase')
        ->and($mapped->getMessage())->toContain('SHA RESPONSE phrase')
        ->and($mapped->getMessage())->toContain('SHA Type')
        ->and($mapped->context())->toMatchArray([
            'gateway' => 'aps',
            'aps_message_code' => '008',
            'aps_response_code' => '00008',
        ]);
});

it('detects the 008 crossed-phrase symptom regardless of the 2-digit status prefix', function (string $responseCode): void {
    // 008 is the last-3 message part; it can ride any operation status.
    $mapped = $this->mapper->map(200, apsErrorBody($responseCode, 'Signature mismatch'));

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toContain('crossing them');
})->with(['00008', '03008', '14008']);

// ── Missing / invalid parameter (message code 001) ─────────────────────────────

it('maps message code 001 (missing parameter) to a request-shape GatewayConfigurationException', function (): void {
    $mapped = $this->mapper->map(200, apsErrorBody('00001', 'Missing parameter'));

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toContain('001')
        ->and($mapped->context()['aps_message_code'])->toBe('001');
});

// ── Maintenance business rejections — the odd failure-status pairs (§8) ─────────

it('maps a capture-failed status (05) to a capture_unavailable decline', function (): void {
    $mapped = $this->mapper->map(200, apsErrorBody('05123', 'Capture not allowed'), ['operation' => 'capture']);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('capture_unavailable')
        ->and($mapped->providerCode())->toBe('05123')
        ->and($mapped->context())->toMatchArray(['business_rule' => 'capture_unavailable']);
});

it('maps a void-failed status (09) to a void_unavailable decline', function (): void {
    $mapped = $this->mapper->map(200, apsErrorBody('09456', 'Void not allowed'));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('void_unavailable');
});

it('maps a refund-failed status (07) to refund_exceeds_remaining when the message says so', function (string $message): void {
    $mapped = $this->mapper->map(200, apsErrorBody('07789', $message));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('refund_exceeds_remaining');
})->with([
    'The refund amount exceeds the captured amount.',
    'Refund is greater than the remaining balance.',
    'Amount is more than the available amount.',
]);

it('maps a plain refund-failed status (07) to refund_unavailable', function (): void {
    $mapped = $this->mapper->map(200, apsErrorBody('07789', 'This transaction cannot be refunded.'));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('refund_unavailable');
});

it('maps an auth/purchase-failed status (03/15) to a declined decline', function (string $responseCode): void {
    $mapped = $this->mapper->map(200, apsErrorBody($responseCode, 'Declined by acquirer'));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('declined');
})->with(['03000', '15000']);

// ── Credential rejection — pins the access_code + merchant_identifier + host pairing ──

it('maps an access/merchant credential rejection to a pinned GatewayConfigurationException', function (string $message): void {
    $mapped = $this->mapper->map(200, apsErrorBody('00013', $message));

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toContain('access_code')
        ->and($mapped->getMessage())->toContain('merchant_identifier')
        ->and($mapped->getMessage())->toContain('test_mode');
})->with([
    'Invalid access code',
    'Invalid merchant identifier',
    'Authentication failed',
]);

// ── Fallthrough + transport ────────────────────────────────────────────────────

it('maps an unrecognized failure body to a plain GatewayConfigurationException', function (): void {
    $mapped = $this->mapper->map(200, apsErrorBody('00002', 'Invalid transaction reference'));

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toBe('Invalid transaction reference');
});

it('defensively maps a 5xx/429 to a retryable GatewayUnavailableException', function (int $status): void {
    expect($this->mapper->map($status, []))->toBeInstanceOf(GatewayUnavailableException::class);
})->with([500, 502, 503, 429]);

it('preserves the APS response_code, message code, and message in the context bag', function (): void {
    $mapped = $this->mapper->map(200, apsErrorBody('07789', 'Refund exceeds captured amount.'));

    expect($mapped->context())->toMatchArray([
        'gateway' => 'aps',
        'aps_status' => '07',
        'aps_message_code' => '789',
        'aps_response_code' => '07789',
        'aps_message' => 'Refund exceeds captured amount.',
    ]);
});

it('accepts extra caller context (e.g. fort_id + operation)', function (): void {
    $mapped = $this->mapper->map(200, apsErrorBody('05123', 'x'), ['fort_id' => '149295435400084008', 'operation' => 'capture']);

    expect($mapped->context())->toMatchArray([
        'fort_id' => '149295435400084008',
        'operation' => 'capture',
    ]);
});

it('reads the 2-digit status from the status field when response_code is not a clean 5-digit code', function (): void {
    // No usable response_code prefix → fall back to the status field for the decline class.
    $mapped = $this->mapper->map(200, ['status' => '05', 'response_message' => 'Capture failed']);

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('capture_unavailable');
});
