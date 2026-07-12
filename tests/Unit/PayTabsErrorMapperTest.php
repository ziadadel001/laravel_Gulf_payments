<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Gateways\PayTabs\PayTabsErrorMapper;

beforeEach(function (): void {
    $this->mapper = new PayTabsErrorMapper;
});

/**
 * PayTabs' `{code, message}` non-2xx shape.
 *
 * @return array<string, mixed>
 */
function paytabsErrorBody(string $message, string $code = '400'): array
{
    return ['code' => $code, 'message' => $message];
}

/**
 * A Direct-op transaction body whose payment_result is an E/D decline (the 200-body
 * decline trap, design §3.8).
 *
 * @return array<string, mixed>
 */
function paytabsDeclineResult(string $message, string $responseStatus = 'D', string $code = 'G10046'): array
{
    return [
        'tran_ref' => 'TST2231101374414',
        'tran_type' => 'Refund',
        'payment_result' => [
            'response_status' => $responseStatus,
            'response_code' => $code,
            'response_message' => $message,
        ],
    ];
}

it('maps 401/403 to GatewayConfigurationException', function (int $status): void {
    $mapped = $this->mapper->map($status, paytabsErrorBody('nope', (string) $status));

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->context())->toMatchArray(['gateway' => 'paytabs', 'http_status' => $status]);
})->with([401, 403]);

it('pins the region/profile/key three-way pairing when a 401 body carries no message', function (): void {
    $mapped = $this->mapper->map(401, []);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toContain('profile_id')
        ->and($mapped->getMessage())->toContain('server_key')
        ->and($mapped->getMessage())->toContain('base_url')
        ->and($mapped->getMessage())->toContain('https://secure.paytabs.sa');
});

it('recognizes the "Authentication failed" needle on a non-401 status too', function (): void {
    // PayTabs sometimes returns the auth-failed message under a different HTTP code;
    // the needle routes it to a config error either way (RESEARCH §1.2).
    $mapped = $this->mapper->map(400, paytabsErrorBody('(E): Authentication failed. Check profile ID and authentication header'));

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toContain('Authentication failed')
        ->and($mapped->getMessage())->toContain('https://secure-egypt.paytabs.com');
});

it('maps a capture rejection to capture_unavailable', function (): void {
    $mapped = $this->mapper->map(400, paytabsErrorBody('Capture is not available for this transaction.'));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('capture_unavailable')
        ->and($mapped->context())->toMatchArray(['business_rule' => 'capture_unavailable']);
});

it('maps a void rejection to void_unavailable', function (string $message): void {
    $mapped = $this->mapper->map(400, paytabsErrorBody($message));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('void_unavailable');
})->with([
    'Void requests are available for only authorized transactions not fully captured yet.',
    'This transaction cannot be released.',
]);

it('maps a refund-exceeds rejection to refund_exceeds_remaining', function (string $message): void {
    $mapped = $this->mapper->map(400, paytabsErrorBody($message));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('refund_exceeds_remaining');
})->with([
    'The refund amount exceeds the captured amount.',
    'Refund is greater than the remaining balance.',
]);

it('maps a plain refund precondition to refund_unavailable', function (): void {
    $mapped = $this->mapper->map(400, paytabsErrorBody('This transaction cannot be refunded in its current state.'));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('refund_unavailable');
});

it('maps other recognized business rejections to business_rule_rejected', function (string $message): void {
    $mapped = $this->mapper->map(400, paytabsErrorBody($message));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class);
    /** @var PaymentDeclinedException $mapped */
    expect($mapped->declineCode())->toBe('business_rule_rejected');
})->with([
    'This card was declined.',
    'Insufficient funds.',
    'The authorization has expired.',
]);

it('maps a generic 4xx (unknown id / malformed) to GatewayConfigurationException', function (): void {
    $mapped = $this->mapper->map(400, paytabsErrorBody('Invalid cart_id.'));

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toBe('Invalid cart_id.');
});

it('defensively maps a 5xx/429 to a retryable GatewayUnavailableException', function (int $status): void {
    expect($this->mapper->map($status, []))->toBeInstanceOf(GatewayUnavailableException::class);
})->with([500, 502, 503, 429]);

it('preserves the PayTabs message and code in the context bag', function (): void {
    $mapped = $this->mapper->map(400, paytabsErrorBody('Invalid cart_id.', 'G10001'));

    expect($mapped->context())->toMatchArray([
        'paytabs_message' => 'Invalid cart_id.',
        'paytabs_code' => 'G10001',
    ]);
});

it('accepts extra caller context (e.g. tran_ref + operation)', function (): void {
    $mapped = $this->mapper->map(400, paytabsErrorBody('x'), ['tran_ref' => 'TST_abc', 'operation' => 'refund']);

    expect($mapped->context())->toMatchArray(['tran_ref' => 'TST_abc', 'operation' => 'refund']);
});

it('extracts the message from a top-level result field when message is absent', function (): void {
    $mapped = $this->mapper->map(400, ['code' => '400', 'result' => 'result-field message']);

    expect($mapped)->toBeInstanceOf(GatewayConfigurationException::class)
        ->and($mapped->getMessage())->toBe('result-field message');
});

// ── The 200-body decline trap: declineFromResult() (design §3.8) ───────────────

it('turns a 200-body E/D result into a PaymentDeclinedException with a classified code', function (): void {
    $mapped = $this->mapper->declineFromResult(paytabsDeclineResult('The refund amount exceeds the captured amount.'));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class)
        ->and($mapped->declineCode())->toBe('refund_exceeds_remaining')
        // reads the code from payment_result.response_code
        ->and($mapped->providerCode())->toBe('G10046');
});

it('defaults an unrecognized 200-body decline to a plain "declined" (never a config error)', function (): void {
    $mapped = $this->mapper->declineFromResult(paytabsDeclineResult('Transaction not completed.'));

    expect($mapped)->toBeInstanceOf(PaymentDeclinedException::class)
        ->and($mapped->declineCode())->toBe('declined');
});

it('reads the decline message from payment_result.response_message', function (): void {
    $mapped = $this->mapper->declineFromResult(paytabsDeclineResult('This card was declined.'));

    expect($mapped->getMessage())->toBe('This card was declined.')
        ->and($mapped->declineCode())->toBe('business_rule_rejected');
});
