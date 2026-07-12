<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\Tamara\TamaraJwtVerifier;

const TAMARA_NOTIFICATION_TOKEN = 'a-long-random-merchant-notification-token-secret';

/**
 * Padding-less base64url encode — the JWS §2 canonical form. Used only to hand-craft
 * malicious / malformed tokens the verifier's own sign() helper (fixed HS256 header)
 * cannot produce (alg:none, alg:RS256, non-JSON payloads).
 */
function tamaraB64Url(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/**
 * Mint a token with an arbitrary header + an arbitrary already-encoded payload
 * segment, HS256-signed with $secret so the SIGNATURE is valid — isolating the
 * property under test (the alg / payload) from the signature check.
 *
 * @param  array<string, mixed>  $header
 */
function tamaraMintToken(string $secret, array $header, string $payloadSegment): string
{
    $h64 = tamaraB64Url((string) json_encode($header));
    $s64 = tamaraB64Url(hash_hmac('sha256', $h64.'.'.$payloadSegment, $secret, true));

    return $h64.'.'.$payloadSegment.'.'.$s64;
}

/**
 * Laravel's Request::headers->all() lower-cases every key and wraps each value in
 * an array. The verifier resolves the Authorization header over exactly that shape.
 *
 * @return array<string, list<string>>
 */
function tamaraAuthBag(string $bearer): array
{
    return [
        'content-type' => ['application/json'],
        'authorization' => [$bearer],
    ];
}

beforeEach(function (): void {
    $this->verifier = new TamaraJwtVerifier(TAMARA_NOTIFICATION_TOKEN);
});

it('round-trips a genuinely-valid token via sign() and returns its claims', function (): void {
    $claims = ['order_id' => 'ord_123', 'event_type' => 'order_approved', 'exp' => time() + 3600];

    $token = $this->verifier->sign($claims);

    expect($this->verifier->verify(tamaraAuthBag('Bearer '.$token)))
        ->toMatchArray(['order_id' => 'ord_123', 'event_type' => 'order_approved']);
});

it('accepts a bare token with no "Bearer " scheme', function (): void {
    $token = $this->verifier->sign(['order_id' => 'ord_bare']);

    expect($this->verifier->verify(['authorization' => [$token]]))
        ->toMatchArray(['order_id' => 'ord_bare']);
});

it('strips the "Bearer " scheme case-insensitively and resolves the header key case-insensitively', function (): void {
    $token = $this->verifier->sign(['order_id' => 'ord_ci']);

    // Mixed-case header KEY (non-array value) + lower-case "bearer" scheme.
    expect($this->verifier->verify(['Authorization' => 'bearer '.$token]))
        ->toMatchArray(['order_id' => 'ord_ci']);
});

it('fails CLOSED when the configured notification token is empty (missing_webhook_secret)', function (): void {
    $verifier = new TamaraJwtVerifier('');

    // Even a token that "looks" signed must be rejected — an empty HMAC key is
    // attacker-computable, so a forged token would otherwise verify.
    $token = (new TamaraJwtVerifier(''))->sign(['order_id' => 'forged']);

    expect(fn () => $verifier->verify(tamaraAuthBag('Bearer '.$token)))
        ->toThrow(WebhookSignatureException::class, 'missing_webhook_secret');
});

it('fires the empty-secret guard BEFORE reading the header bag (ordering)', function (): void {
    $verifier = new TamaraJwtVerifier('');

    // A present, well-formed-looking header must NOT downgrade the failure — the
    // misconfiguration guard wins.
    expect(fn () => $verifier->verify(tamaraAuthBag('Bearer whatever.an.attacker.sends')))
        ->toThrow(WebhookSignatureException::class, 'missing_webhook_secret');
});

it('rejects a delivery with no Authorization header (missing_signature)', function (): void {
    expect(fn () => $this->verifier->verify(['content-type' => ['application/json']]))
        ->toThrow(WebhookSignatureException::class, 'missing_signature');
});

it('rejects an empty / scheme-only Authorization header (missing_signature)', function (string $value): void {
    expect(fn () => $this->verifier->verify(tamaraAuthBag($value)))
        ->toThrow(WebhookSignatureException::class, 'missing_signature');
})->with([
    'empty' => '',
    'bearer only' => 'Bearer ',
    'whitespace' => '   ',
]);

it('rejects a token that is not three segments (malformed_token)', function (string $jwt): void {
    expect(fn () => $this->verifier->verify(tamaraAuthBag('Bearer '.$jwt)))
        ->toThrow(WebhookSignatureException::class, 'malformed_token');
})->with([
    'one segment' => 'onlyonesegment',
    'two segments' => 'header.payload',
    'four segments' => 'a.b.c.d',
]);

it('rejects the alg:none bypass (unexpected_alg)', function (): void {
    // Classic "none" attack — header declares no algorithm, empty signature.
    $h64 = tamaraB64Url((string) json_encode(['alg' => 'none', 'typ' => 'JWT']));
    $p64 = tamaraB64Url((string) json_encode(['order_id' => 'forged']));
    $token = $h64.'.'.$p64.'.';

    expect(fn () => $this->verifier->verify(tamaraAuthBag('Bearer '.$token)))
        ->toThrow(WebhookSignatureException::class, 'unexpected_alg');
});

it('rejects the RS256→HS256 key-confusion bypass (unexpected_alg), before any signature work', function (): void {
    // The attacker declares RS256 but HMAC-signs with the notification token as the
    // key. A genuinely-valid HMAC signature must NOT save it — alg is checked first.
    $token = tamaraMintToken(
        TAMARA_NOTIFICATION_TOKEN,
        ['alg' => 'RS256', 'typ' => 'JWT'],
        tamaraB64Url((string) json_encode(['order_id' => 'forged'])),
    );

    expect(fn () => $this->verifier->verify(tamaraAuthBag('Bearer '.$token)))
        ->toThrow(WebhookSignatureException::class, 'unexpected_alg');
});

it('rejects a token signed with a different secret (signature_mismatch)', function (): void {
    $foreign = (new TamaraJwtVerifier('a-totally-different-secret'))->sign(['order_id' => 'ord_x']);

    expect(fn () => $this->verifier->verify(tamaraAuthBag('Bearer '.$foreign)))
        ->toThrow(WebhookSignatureException::class, 'signature_mismatch');
});

it('rejects a token whose payload was tampered after signing (signature_mismatch)', function (): void {
    $token = $this->verifier->sign(['order_id' => 'ord_real', 'exp' => time() + 3600]);
    [$h64, , $s64] = explode('.', $token);

    // Swap in a forged payload while keeping the original signature.
    $forgedPayload = tamaraB64Url((string) json_encode(['order_id' => 'ord_forged']));
    $tampered = $h64.'.'.$forgedPayload.'.'.$s64;

    expect(fn () => $this->verifier->verify(tamaraAuthBag('Bearer '.$tampered)))
        ->toThrow(WebhookSignatureException::class, 'signature_mismatch');
});

it('rejects an expired token (token_expired)', function (): void {
    $token = $this->verifier->sign(['order_id' => 'ord_old', 'exp' => time() - 3600]);

    expect(fn () => $this->verifier->verify(tamaraAuthBag('Bearer '.$token)))
        ->toThrow(WebhookSignatureException::class, 'token_expired');
});

it('rejects a not-yet-valid token (token_not_yet_valid)', function (): void {
    $token = $this->verifier->sign(['order_id' => 'ord_future', 'nbf' => time() + 3600]);

    expect(fn () => $this->verifier->verify(tamaraAuthBag('Bearer '.$token)))
        ->toThrow(WebhookSignatureException::class, 'token_not_yet_valid');
});

it('accepts a token with valid exp/nbf windows', function (): void {
    $token = $this->verifier->sign([
        'order_id' => 'ord_ok',
        'nbf' => time() - 60,
        'exp' => time() + 3600,
    ]);

    expect($this->verifier->verify(tamaraAuthBag('Bearer '.$token)))
        ->toMatchArray(['order_id' => 'ord_ok']);
});

it('accepts a token that carries no temporal claims at all', function (): void {
    $token = $this->verifier->sign(['order_id' => 'ord_noexp']);

    expect($this->verifier->verify(tamaraAuthBag('Bearer '.$token)))
        ->toMatchArray(['order_id' => 'ord_noexp']);
});

it('rejects a validly-signed token whose payload is not decodable JSON (malformed_token)', function (): void {
    // Payload segment is valid base64url but decodes to non-JSON; the signature is
    // genuinely valid, so this exercises the step-6 claims guard specifically.
    $token = tamaraMintToken(
        TAMARA_NOTIFICATION_TOKEN,
        ['alg' => 'HS256', 'typ' => 'JWT'],
        tamaraB64Url('this-is-not-json{'),
    );

    expect(fn () => $this->verifier->verify(tamaraAuthBag('Bearer '.$token)))
        ->toThrow(WebhookSignatureException::class, 'malformed_token');
});

it('carries the gateway name in the exception context', function (): void {
    try {
        $this->verifier->verify(['content-type' => ['application/json']]);
        $this->fail('expected a WebhookSignatureException');
    } catch (WebhookSignatureException $e) {
        expect($e->context())->toMatchArray(['gateway' => 'tamara']);
    }
});
