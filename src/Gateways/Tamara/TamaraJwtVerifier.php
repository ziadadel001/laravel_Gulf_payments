<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tamara;

use Gulf\Payments\Exceptions\WebhookSignatureException;

/**
 * Pure, dependency-free HAND-ROLLED HS256 JWT verifier for Tamara webhooks
 * (DESIGN §5, RESEARCH §6). This class occupies the same slot as PaymobHmac /
 * TabbyWebhookVerifier / MyFatoorahHmac — but Tamara authenticates every webhook
 * delivery with a `tamaraToken` JWT (HS256), NOT a flat HMAC header, so this is a
 * self-contained JWT verify. ZERO new Composer dependencies — we deliberately do
 * NOT require firebase/php-jwt; the algorithm is ~35 lines of standard-library
 * base64url + hash_hmac.
 *
 * ── The mechanism (RESEARCH §6) ──────────────────────────────────────────────
 * Tamara signs every webhook with a JWT delivered BOTH as `?tamaraToken=<jwt>`
 * AND as `Authorization: Bearer <jwt>`, signed HS256 with the merchant's own
 * Notification Token (config `notification_token`) as the shared secret. This
 * verifier is HEADER-ONLY: `parseWebhook` receives only (body, headers) — the
 * query string never reaches it (WebhookController.php:95, the frozen signature)
 * — and the header is the recommended source anyway (the query param leaks into
 * logs/proxies). The browser RETURN (GET) channel needs NO JWT: Tamara does not
 * sign redirects, so the return is retrieve-confirmed (§6.3).
 *
 * ── Fail-closed empty-secret guard (the ratified precedent) ──────────────────
 * Adopted verbatim from TabbyWebhookVerifier / MyFatoorahWebhookParser
 * (`missing_webhook_secret`) / PaymobWebhookParser: a configured EMPTY
 * notification_token is rejected BEFORE anything else. `hash_hmac(..., '')` is
 * attacker-computable, so with no secret set an attacker could mint a token that
 * "verifies" — a misconfigured install must NEVER silently accept a forged Tamara
 * webhook (fake order_approved / order_captured / order_refunded confirmations).
 *
 * ── The three hand-rolled-JWT footguns, all closed ───────────────────────────
 *  1. `alg:none` — a token declaring no algorithm must be rejected, NOT trusted.
 *  2. RS→HS confusion — an attacker re-signs with HS256 using the (public) key as
 *     the HMAC secret while declaring `alg:RS256`; we accept ONLY `alg === 'HS256'`
 *     (strict), so any other alg is rejected BEFORE the signature is ever checked.
 *  3. Non-constant-time compare — the signature check is ALWAYS `hash_equals()`
 *     over raw bytes, never `===` (the package-wide timing-safe rule).
 *
 * Every failure throws WebhookSignatureException so the caller (the webhook
 * parser) can treat it as a hard security boundary (ingress → 400, state
 * untouched). On success `verify()` returns the authenticated claims; the driver
 * resolves `order_id` as `claims['order_id'] ?? body['order_id']` and the
 * retrieve (`GET /orders/{id}`) is the truth source regardless (§6.1).
 */
final class TamaraJwtVerifier
{
    /**
     * @param  string  $notificationToken  The merchant's Notification Token (config
     *                                     `notification_token`) — the HS256 shared
     *                                     secret Tamara signs the tamaraToken with.
     */
    public function __construct(
        private readonly string $notificationToken,
    ) {}

    /**
     * Verify an incoming Tamara webhook delivery's `tamaraToken` JWT from the
     * `Authorization: Bearer` header and return its authenticated claims.
     *
     * Order is load-bearing:
     *   1. fail CLOSED on an empty configured secret — `missing_webhook_secret`,
     *      BEFORE touching the header bag (a forged token would otherwise be
     *      attacker-computable against an empty HMAC key);
     *   2. absent/empty Authorization → `missing_signature`;
     *   3. not exactly header.payload.signature → `malformed_token`;
     *   4. header decode + strict `alg === 'HS256'` → else `unexpected_alg`
     *      (blocks alg:none and the RS→HS confusion bypass, BEFORE any HMAC work);
     *   5. recomputed HS256 signature `hash_equals` → mismatch → `signature_mismatch`;
     *   6. claims decode, then enforce `exp` (`token_expired`) / `nbf`
     *      (`token_not_yet_valid`) when present.
     *
     * @param  array<string, mixed>  $headers  Laravel's lower-cased, array-wrapped
     *                                         header bag (Request::headers->all()).
     * @return array<string, mixed> The authenticated JWT claims.
     *
     * @throws WebhookSignatureException
     */
    public function verify(array $headers): array
    {
        // (1) Fail-closed empty-secret guard — a misconfigured install (no
        // notification_token) must reject every delivery rather than verify a
        // token an attacker forged against an empty HMAC key.
        if ($this->notificationToken === '') {
            throw WebhookSignatureException::for('tamara', 'missing_webhook_secret');
        }

        // (2) Authorization: Bearer <jwt> — case-insensitive over the lower-cased
        // array-wrapped bag; a case-insensitive "Bearer " scheme is stripped and a
        // bare token is accepted. Absent/empty → not verifiable.
        $jwt = $this->bearerToken($headers);
        if ($jwt === '') {
            throw WebhookSignatureException::for('tamara', 'missing_signature');
        }

        // (3) A JWS compact serialization is exactly three dot-separated segments.
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw WebhookSignatureException::for('tamara', 'malformed_token');
        }
        [$h64, $p64, $s64] = $parts;

        // (4) Decode + validate the header. Accept ONLY HS256 (strict) — this
        // rejects `alg:none` AND the RS256→HS256 key-confusion attack BEFORE the
        // signature is computed, the #1 hand-rolled-JWT footgun.
        $headerJson = $this->base64UrlDecode($h64);
        if ($headerJson === null) {
            throw WebhookSignatureException::for('tamara', 'malformed_token');
        }
        $header = json_decode($headerJson, true);
        if (! is_array($header) || ($header['alg'] ?? null) !== 'HS256') {
            throw WebhookSignatureException::for('tamara', 'unexpected_alg');
        }

        // (5) Recompute the HS256 signature over "h64.p64" and compare raw bytes
        // in constant time — ALWAYS hash_equals(), never ===.
        $signature = $this->base64UrlDecode($s64);
        if ($signature === null) {
            throw WebhookSignatureException::for('tamara', 'malformed_token');
        }
        $expected = hash_hmac('sha256', $h64.'.'.$p64, $this->notificationToken, true);
        if (! hash_equals($expected, $signature)) {
            throw WebhookSignatureException::for('tamara', 'signature_mismatch');
        }

        // (6) Decode the claims and enforce the temporal claims when present.
        $claimsJson = $this->base64UrlDecode($p64);
        if ($claimsJson === null) {
            throw WebhookSignatureException::for('tamara', 'malformed_token');
        }
        $claims = json_decode($claimsJson, true);
        if (! is_array($claims)) {
            throw WebhookSignatureException::for('tamara', 'malformed_token');
        }

        $now = time();
        if (isset($claims['exp']) && is_numeric($claims['exp']) && $now >= (int) $claims['exp']) {
            throw WebhookSignatureException::for('tamara', 'token_expired');
        }
        if (isset($claims['nbf']) && is_numeric($claims['nbf']) && $now < (int) $claims['nbf']) {
            throw WebhookSignatureException::for('tamara', 'token_not_yet_valid');
        }

        return $claims;
    }

    /**
     * Mint a genuinely-valid HS256 tamaraToken — TEST HELPER ONLY (Tamara signs
     * the real tokens in production). Lets the suite build tokens that pass
     * `verify()` end-to-end. The header is the fixed `{"alg":"HS256","typ":"JWT"}`.
     *
     * @param  array<string, mixed>  $claims
     */
    public function sign(array $claims): string
    {
        $h64 = $this->base64UrlEncode((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $p64 = $this->base64UrlEncode((string) json_encode($claims));
        $s64 = $this->base64UrlEncode(hash_hmac('sha256', $h64.'.'.$p64, $this->notificationToken, true));

        return $h64.'.'.$p64.'.'.$s64;
    }

    /**
     * Read the `Authorization` header case-insensitively, strip a case-insensitive
     * "Bearer " scheme (a bare token is accepted), and return the trimmed token.
     *
     * @param  array<string, mixed>  $headers
     */
    private function bearerToken(array $headers): string
    {
        $raw = $this->headerValue($headers, 'authorization');
        if (preg_match('/^\s*bearer\s+/i', $raw) === 1) {
            $raw = (string) preg_replace('/^\s*bearer\s+/i', '', $raw);
        }

        return trim($raw);
    }

    /**
     * Case-insensitively read a single header value from Laravel's lower-cased,
     * array-wrapped header bag (reused verbatim from TabbyWebhookVerifier). Returns
     * '' when absent or non-scalar.
     *
     * @param  array<string, mixed>  $headers
     */
    private function headerValue(array $headers, string $name): string
    {
        $name = strtolower($name);
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) !== $name) {
                continue;
            }

            if (is_array($value)) {
                $value = $value[0] ?? null;
            }

            return is_scalar($value) ? (string) $value : '';
        }

        return '';
    }

    /**
     * Strict, padding-less base64url DECODE. Rejects any character outside the
     * base64url alphabet (A-Z a-z 0-9 - _) — no padding, no standard-base64 `+/=`
     * — so a mangled or non-canonical segment fails LOUD (null) rather than
     * silently decoding to garbage. Returns null on any invalid input.
     */
    private function base64UrlDecode(string $segment): ?string
    {
        if ($segment === '' || preg_match('/[^A-Za-z0-9_-]/', $segment) === 1) {
            return null;
        }

        $remainder = strlen($segment) % 4;
        if ($remainder !== 0) {
            $segment .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($segment, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }

    /**
     * Padding-less base64url ENCODE (the JWS §2 canonical form).
     */
    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
