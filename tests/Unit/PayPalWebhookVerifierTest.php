<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\PayPal\PayPalConfig;
use Gulf\Payments\Gateways\PayPal\PayPalTokenProvider;
use Gulf\Payments\Gateways\PayPal\PayPalWebhookVerifier;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Http;

/**
 * v2.11.0 (PayPal) — THE ASYMMETRIC WEBHOOK VERIFY (design §3), the package's FIRST non-HMAC
 * verifier. Locks the make-or-break recipe with a REAL RSA keypair + self-signed cert
 * (pre-generated, embedded below — signing/verifying needs no openssl.cnf, only key
 * GENERATION does): CRC32-of-raw-body → "transmissionId|time|webhookId|crc" → RSA-SHA256, the
 * SSRF host-pin, the fail-closed webhook_id, and the postback fallback. Distinct const/function
 * names (Pest single-process).
 */
const PAYPAL_VER_WEBHOOK_ID = 'WH-TEST-123';

const PAYPAL_VER_CERT_URL = 'https://api.paypal.com/v1/notifications/certs/CERT-test';

/** A test RSA private key (matches PAYPAL_VER_CERT). Signs the transmission message. */
const PAYPAL_VER_KEY = <<<'PEM'
-----BEGIN PRIVATE KEY-----
MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQC1dvy+edbgIweO
a30j0b3URhbw4g8AbzqBMSKEIAf4NZz9o4kdtMnII45hUe1dDVHmRK5nSGpRfU9+
9fGmtB5i2MdWNRkY99WVhOal6kVcTi0B7qcS0MegTrZdlv6S7XquHRu06REfdH24
CeohYejVkcPqbvP3/DRQuc0JlIMByI4gSy/j0Ccj4+aMcbD4UKHGdQVSSajemXiP
+rM/g9GENhMF9s3COPyrNPMUefOjkZJsVOEsVbi4kck7MkXKxNz9qZiLQd1oePZf
ctrTpmOFMgGFX5Pc/t0mjt+GUtZgIJ0qyiWzsS1/dKYaLT8t3JFVei/5IU0xAHXq
a5b3oL2FAgMBAAECggEAAIx2j7pkUGdFlV2gY4PvD+99ArfYeH9YrWuydyEnbxDy
LW1pWG/CDMRqS0BOojPwf6RQbpu1LtiF9CwB/IN4LdIQww3pD0rWcdEeoJ8sVzId
s68ovy3czSx1tBMWUu5EMCnu3ik9JRlCz1xy7cN9AVyrgGxyCbjpcTLqn3FjkoGD
ulwHXDzghhU8+TJoQOofJ8LYkagdCkbcauPwjaIWYgWkhDadUnyJDDS8cIUjlcVY
6gDVaolA7jTYyilR275Xs9niyma2QmmflI0h0sHnMxT9sGX9LxN1ChR3+PSxv2nr
J6012uOFvCDlGXF8u+Y6RC9rNpA81k/CuMZaAYhoaQKBgQD/5WsO0i0Q1zVrZuhC
GV7U7NGVtNyWiI31MAuMSMsfL1R/i2UrAhESlLGE7TMaRXiOewjmsCElwoe92Vam
g0R+EEYSEJo+utx3ub1ah/U1jFoclwfuuYrMY43K/KMuDCL65624Ujm/tW0Fj/PB
cB7QVw+VEwbsRTNqZbtNKhRD/QKBgQC1idZc9ndDmapsxXZViWcF3ofwHuzjQgY1
5J6bQ3Cex1yvmQHiYtxNqk7BX2Fph20OJ+52YEbaQ9kj3APLSYcIS3UyWd/AAcKQ
l0HKihsNvm3oYu/MgbPuUC6NJzrCuuUOpi4qlpE254zzmnfeaiQx5damao9SuKlq
ylSqYTdiKQKBgCD7cewMHPDhvCnmrqLuYDGzgGP6VsA0Q4/JrINdUojncc2qqtR7
RLYPYj4O0JpfP+WlaAVLyEn0o8hNfgSiQK667D0h1K+nKAlqcER955YKTAcJVGVp
lsE3R6xVGbcyq0OJnvN17amO+clQv4s8J0yVHBYLyMWlObZJ/HU6qjgFAoGADU6h
TAc1DtuAxqBi4DpGNwPs6wkZTD9WvTSY+8ChzMHIZYbNwI6Gn5rQUxRuy5GFyPfc
XwkHqJA4poxGKuyk3VLKsHouEKEQZhDwXaxp90PyQoqeEVugmON/xhEOGaAhkkVU
NQL8eg3XIzQ7fS5CoPW8Gk7NWr72jEFwm1ys9qECgYEAs5M2YyD2yIRU0Pgli1Si
6iG03izcLZ4fLRR9pp7/StTdyhJXReceg/bdKiaviWq/B60opdEEw4ZqVBxKvDlw
PsTvbSLB362EbVassFJqI0wCd/oARDSm5H02azCwgNJigNCmwgwR8HG8ebLIDpZY
VLQCAl4duIUbgvJI7DlIncU=
-----END PRIVATE KEY-----
PEM;

/** The self-signed cert (CN=api.paypal.com, valid 2026–2126) for the pre-generated key. */
const PAYPAL_VER_CERT = <<<'PEM'
-----BEGIN CERTIFICATE-----
MIIDFTCCAf2gAwIBAgIUH3NQR/sT+hvG6kuPhh41SAscW00wDQYJKoZIhvcNAQEL
BQAwGTEXMBUGA1UEAwwOYXBpLnBheXBhbC5jb20wIBcNMjYwNzEzMDAxMTMxWhgP
MjEyNjA2MTkwMDExMzFaMBkxFzAVBgNVBAMMDmFwaS5wYXlwYWwuY29tMIIBIjAN
BgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAtXb8vnnW4CMHjmt9I9G91EYW8OIP
AG86gTEihCAH+DWc/aOJHbTJyCOOYVHtXQ1R5kSuZ0hqUX1PfvXxprQeYtjHVjUZ
GPfVlYTmpepFXE4tAe6nEtDHoE62XZb+ku16rh0btOkRH3R9uAnqIWHo1ZHD6m7z
9/w0ULnNCZSDAciOIEsv49AnI+PmjHGw+FChxnUFUkmo3pl4j/qzP4PRhDYTBfbN
wjj8qzTzFHnzo5GSbFThLFW4uJHJOzJFysTc/amYi0HdaHj2X3La06ZjhTIBhV+T
3P7dJo7fhlLWYCCdKsols7Etf3SmGi0/LdyRVXov+SFNMQB16muW96C9hQIDAQAB
o1MwUTAdBgNVHQ4EFgQUgYfXG63/beFMP3HcfHtpJDzJj2gwHwYDVR0jBBgwFoAU
gYfXG63/beFMP3HcfHtpJDzJj2gwDwYDVR0TAQH/BAUwAwEB/zANBgkqhkiG9w0B
AQsFAAOCAQEAoSln1vf0NRyJiVDHeZiPmWLJdz7KCkvKvUcrSjB3Y/sUoS0z//bP
woIoV/Tqd3mLHhwoc0TeGwJh0tM+YgDJiXTVKxvXRbvQUF+Fe5rTkmy64JYJbzOX
CetM/8LVAwgeTzp8rIoS/diKGcUi/peULiDbcCxGjbET+5oqEFuI+8T/tykphT8Y
XxZginAQnDRKcrMqLA04YzKIvG7CCxzjcKtk1qQFJ7KPTDfT0gXxxRiRru9VeCD7
nAU3KpmIJ94gc8YX46eFWPqpmP49QvxaE0UOmyW5bPkZSNAUoHp+GfSmkiz2hDrA
Y6Wy5uGbaD9fNQixIRsmm0JSbMs0ZQBSEA==
-----END CERTIFICATE-----
PEM;

function paypalVerifier(string $webhookId = PAYPAL_VER_WEBHOOK_ID): PayPalWebhookVerifier
{
    $config = PayPalConfig::fromArray([
        'client_id' => 'id', 'client_secret' => 'sec',
        'webhook_id' => $webhookId, 'base_url' => 'https://api-m.sandbox.paypal.com',
    ]);
    $cache = app(CacheRepository::class);

    return new PayPalWebhookVerifier($config, $cache, new PayPalTokenProvider($config, $cache));
}

/** The genuinely-signed 5-header set for a payload (Laravel lower-cased, array-wrapped bag). */
function paypalVerHeaders(string $payload, array $overrides = []): array
{
    $transmissionId = 'txn-1';
    $transmissionTime = '2026-07-13T10:00:00Z';
    $crc = sprintf('%u', crc32($payload));
    $message = $transmissionId.'|'.$transmissionTime.'|'.PAYPAL_VER_WEBHOOK_ID.'|'.$crc;
    openssl_sign($message, $signature, PAYPAL_VER_KEY, OPENSSL_ALGO_SHA256);

    return array_merge([
        'paypal-transmission-id' => [$transmissionId],
        'paypal-transmission-time' => [$transmissionTime],
        'paypal-transmission-sig' => [base64_encode($signature)],
        'paypal-cert-url' => [PAYPAL_VER_CERT_URL],
        'paypal-auth-algo' => ['SHA256withRSA'],
    ], $overrides);
}

function paypalFakeCert(string $certResponse = PAYPAL_VER_CERT, int $certStatus = 200, string $verificationStatus = 'SUCCESS'): void
{
    Http::fake([
        'api.paypal.com/v1/notifications/certs/*' => Http::response($certResponse, $certStatus),
        '*/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => $verificationStatus], 200),
        '*/v1/oauth2/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600], 200),
    ]);
}

// ── The offline PRIMARY path (the hot path) ───────────────────────────────────

it('VERIFIES a genuine webhook offline (CRC32 + RSA-SHA256) with NO fallback call', function (): void {
    paypalFakeCert();
    $payload = '{"id":"WH-abc","event_type":"CHECKOUT.ORDER.APPROVED"}';

    paypalVerifier()->verify($payload, paypalVerHeaders($payload));   // no throw

    // The cert was fetched (once); the authenticated fallback was NEVER called.
    Http::assertSent(fn ($r): bool => str_contains($r->url(), '/notifications/certs/'));
    Http::assertNotSent(fn ($r): bool => str_contains($r->url(), 'verify-webhook-signature'));
});

it('pins the CRC32 unsigned-decimal needle', function (): void {
    // The exact value the message string embeds — a byte-compat guard for the recipe.
    expect(sprintf('%u', crc32('{"hello":"world"}')))->toBe('3624485329');
});

it('caches the signing cert per-URL — a second verify does NOT re-fetch', function (): void {
    paypalFakeCert();
    $payload = '{"id":"WH-abc","event_type":"CHECKOUT.ORDER.COMPLETED"}';
    $verifier = paypalVerifier();

    $verifier->verify($payload, paypalVerHeaders($payload));
    $verifier->verify($payload, paypalVerHeaders($payload));

    // Both offline-verified with zero fallback → exactly ONE outbound (the cold cert fetch).
    Http::assertSentCount(1);
});

// ── Fail-closed boundaries (in-process, no fallback) ──────────────────────────

it('fails CLOSED on an empty webhook_id FIRST — before any header read or fetch', function (): void {
    paypalFakeCert();
    $payload = '{"id":"WH-abc"}';

    expect(fn () => paypalVerifier(webhookId: '')->verify($payload, paypalVerHeaders($payload)))
        ->toThrow(WebhookSignatureException::class, 'missing_webhook_secret');

    Http::assertNothingSent();
});

it('rejects a header-less POST as missing_signature with NO fallback fetch', function (string $drop): void {
    paypalFakeCert();
    $payload = '{"id":"WH-abc"}';
    $headers = paypalVerHeaders($payload);
    unset($headers[$drop]);

    expect(fn () => paypalVerifier()->verify($payload, $headers))
        ->toThrow(WebhookSignatureException::class, 'missing_signature');

    Http::assertNothingSent();   // unverifiable in-process, period
})->with([
    'paypal-transmission-id',
    'paypal-transmission-time',
    'paypal-transmission-sig',
    'paypal-cert-url',
    'paypal-auth-algo',
]);

// ── The SSRF gate ─────────────────────────────────────────────────────────────

it('NEVER fetches an unpinned (attacker-controlled) cert URL — it goes straight to the fallback', function (string $certUrl): void {
    paypalFakeCert();
    $payload = '{"id":"WH-abc"}';

    // Fallback SUCCESS → verify passes, but the offline path must not have fetched the URL.
    paypalVerifier()->verify($payload, paypalVerHeaders($payload, ['paypal-cert-url' => [$certUrl]]));

    Http::assertNotSent(fn ($r): bool => str_contains($r->url(), 'evil'));
    Http::assertSent(fn ($r): bool => str_contains($r->url(), 'verify-webhook-signature')); // deferred to PayPal
})->with([
    'wrong suffix' => ['https://paypal.com.evil.com/cert.pem'],
    'lookalike host' => ['https://evil-paypal.com/cert.pem'],
    'http scheme' => ['http://evil.com/cert.pem'],
    'bare evil host' => ['https://evil.com/cert.pem'],
]);

// ── The postback FALLBACK (fail-closed) ───────────────────────────────────────

it('falls back to PayPal and ACCEPTS when the offline path cannot verify but PayPal says SUCCESS', function (): void {
    paypalFakeCert(verificationStatus: 'SUCCESS');
    $payload = '{"id":"WH-abc"}';
    // Tamper the body AFTER signing → offline mismatch → fallback adjudicates.
    $headers = paypalVerHeaders($payload);

    paypalVerifier()->verify($payload.'TAMPERED', $headers);   // no throw — PayPal vouched

    Http::assertSent(fn ($r): bool => str_contains($r->url(), 'verify-webhook-signature'));
});

it('falls back and REJECTS (400) when PayPal returns anything but SUCCESS', function (): void {
    paypalFakeCert(verificationStatus: 'FAILURE');
    $payload = '{"id":"WH-abc"}';
    $headers = paypalVerHeaders($payload);

    expect(fn () => paypalVerifier()->verify($payload.'TAMPERED', $headers))
        ->toThrow(WebhookSignatureException::class, 'signature_mismatch');
});

it('falls back when the cert fetch is a non-2xx (cert_unavailable)', function (): void {
    paypalFakeCert(certResponse: '', certStatus: 404, verificationStatus: 'SUCCESS');
    $payload = '{"id":"WH-abc"}';

    paypalVerifier()->verify($payload, paypalVerHeaders($payload));   // no throw (fallback SUCCESS)

    Http::assertSent(fn ($r): bool => str_contains($r->url(), 'verify-webhook-signature'));
});

it('defers an unsupported auth algo to the fallback (never guesses a local mapping)', function (): void {
    paypalFakeCert(verificationStatus: 'SUCCESS');
    $payload = '{"id":"WH-abc"}';

    paypalVerifier()->verify($payload, paypalVerHeaders($payload, ['paypal-auth-algo' => ['SHA512withECDSA']]));

    // The offline path bailed on the algo → the fallback adjudicated (and the cert was not fetched).
    Http::assertNotSent(fn ($r): bool => str_contains($r->url(), '/notifications/certs/'));
    Http::assertSent(fn ($r): bool => str_contains($r->url(), 'verify-webhook-signature'));
});
