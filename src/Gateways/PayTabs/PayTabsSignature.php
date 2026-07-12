<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\PayTabs;

/**
 * Pure, dependency-free HMAC-SHA256 verifier for PayTabs — the single source of
 * truth for PayTabs signature integrity and the fixture signer for the test suite
 * (design §5). No framework, no HTTP, no config object — just the profile Server
 * Key and the TWO documented pre-image builders. This is the direct structural
 * analogue of PaymobHmac ("two key maps, ONE algorithm"), and it is the
 * make-or-break axis of the whole driver.
 *
 * ── ONE algorithm, TWO channel-routed pre-images ──────────────────────────────
 * ONE algorithm everywhere: hash_hmac('sha256', $preImage, $serverKey) → a HEX
 * digest (no 4th binary arg), compared with hash_equals() ALWAYS (never ===) — a
 * timing-safe check, exactly as PayTabs' own published PHP does. What differs is
 * the PRE-IMAGE, routed by channel — and using the wrong pre-image on the wrong
 * channel rejects (or worse, accepts) every real event:
 *
 *  1. CALLBACK / IPN (server-to-server, JSON): the pre-image IS the ENTIRE RAW
 *     request body string AS RECEIVED — never a json_decode + re-encode round-trip
 *     (key order, unicode escaping, and whitespace all change the digest). Verified
 *     against the custom `Signature` HTTP header. → computeRawBody / verifyRawBody.
 *
 *  2. RETURN URL (browser redirect, form POST): the pre-image is a REBUILT query
 *     string — take the fields, drop `signature`, array_filter() the empties,
 *     ksort() by key, http_build_query() — verified against the `signature` form
 *     field. → concatenateReturn / computeReturnFields / verifyReturnFields.
 *
 * Both schemes are reproduced VERBATIM from PayTabs' own published verification PHP
 * (RESEARCH §4.1/§4.2), which is the compatibility contract: reproduce it exactly,
 * quirks included (see concatenateReturn()). The empty-Server-Key fail-closed guard
 * deliberately lives OUTSIDE this class (in PayTabsWebhookParser::fromWebhook and
 * PayTabsGateway::parseReturn) so this class stays pure — hash_hmac(…, '') is
 * attacker-computable, so an unset key must be rejected at the channel boundary,
 * not here.
 */
final class PayTabsSignature
{
    public function __construct(
        private readonly string $serverKey,
    ) {}

    // ── Scheme 1: Callback / IPN — hash the ENTIRE RAW BODY (design §5.1) ──────

    /**
     * HMAC-SHA256 (hex) of the raw callback/IPN body string AS RECEIVED. The
     * pre-image IS the raw bytes — the caller MUST pass the untouched request body
     * (the frozen parseWebhook() signature hands exactly this string), never a
     * decode/re-encode round-trip.
     */
    public function computeRawBody(string $rawBody): string
    {
        return $this->hmac($rawBody);
    }

    /**
     * Timing-safe verification of a raw callback/IPN body against the `Signature`
     * header value. hash_equals() ALWAYS.
     */
    public function verifyRawBody(string $rawBody, string $expected): bool
    {
        return hash_equals($this->computeRawBody($rawBody), $expected);
    }

    /**
     * Sign a raw body → the hex digest PayTabs would send in the `Signature`
     * header. Used to mint genuinely-valid IPN fixtures in tests.
     */
    public function signRawBody(string $rawBody): string
    {
        return $this->computeRawBody($rawBody);
    }

    // ── Scheme 2: Return URL — hash the REBUILT, SORTED QUERY STRING (§5.2) ────

    /**
     * Build the return-channel pre-image, reproducing PayTabs' own published
     * verification VERBATIM — quirks included:
     *   1. drop the `signature` field;
     *   2. array_filter() with PHP's DEFAULT falsy callback: '', null, false, 0,
     *      0.0 AND the STRING '0' are ALL dropped (bug-compatible by design —
     *      PayTabs' sample IS the contract; a verifier that keeps empties, or one
     *      that "fixes" the '0'-drop, fails every real return);
     *   3. ksort() by KEY, ascending (PHP default string sort);
     *   4. http_build_query() with PHP DEFAULTS — RFC1738 ('#' → '%23', '@' → '%40',
     *      space → '+'), '&' separator.
     *
     * The pre-image is built from the KEY/VALUE PAIRS, not the transport bytes —
     * which is exactly why the app-side POST→GET forwarding stub (design §3.6/§8.3)
     * is lossless for verification.
     *
     * @param  array<string, mixed>  $fields  the return's key/value pairs (form POST or forwarded query)
     */
    public function concatenateReturn(array $fields): string
    {
        unset($fields['signature']);
        $fields = array_filter($fields);
        ksort($fields);

        return http_build_query($fields);
    }

    /**
     * HMAC-SHA256 (hex) of the rebuilt return pre-image.
     *
     * @param  array<string, mixed>  $fields
     */
    public function computeReturnFields(array $fields): string
    {
        return $this->hmac($this->concatenateReturn($fields));
    }

    /**
     * Timing-safe verification of a return field set against its `signature` form
     * field value. hash_equals() ALWAYS.
     *
     * @param  array<string, mixed>  $fields
     */
    public function verifyReturnFields(array $fields, string $expected): bool
    {
        return hash_equals($this->computeReturnFields($fields), $expected);
    }

    /**
     * Sign a return field set → the hex digest PayTabs would place in the
     * `signature` form field. Used to mint genuinely-valid return fixtures in tests.
     *
     * @param  array<string, mixed>  $fields
     */
    public function signReturnFields(array $fields): string
    {
        return $this->computeReturnFields($fields);
    }

    /**
     * The ONE algorithm: HMAC-SHA256 hex digest of a prepared pre-image string.
     */
    private function hmac(string $preImage): string
    {
        return hash_hmac('sha256', $preImage, $this->serverKey);
    }
}
