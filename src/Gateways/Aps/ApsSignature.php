<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Aps;

/**
 * Pure, dependency-free SHA signer/verifier for Amazon Payment Services (ex-PayFort)
 * — the single source of truth for APS message integrity and the fixture signer for
 * the test suite (design §5). No framework, no HTTP, no config object — just the two
 * phrases and the documented pre-image builder. This is the direct structural analogue
 * of PaymobHmac / PayTabsSignature, and it is the make-or-break axis of the whole driver.
 *
 * ── ONE algorithm, TWO secrets (the exact INVERSE of PayTabs) ──────────────────
 * PayTabs was one secret, two algorithms. APS is ONE algorithm, TWO secrets: the SHA
 * REQUEST phrase signs everything the driver SENDS; the SHA RESPONSE phrase verifies
 * everything APS sends BACK. The algorithm, verbatim from the APS In-Common signature
 * page (RESEARCH §4), is:
 *
 *   1. Take all params EXCEPT `signature`; DROP null/'' values (strict — the string '0'
 *      is KEPT; the deliberate inverse of PayTabs' PHP-falsy drop, because APS's rule is
 *      worded "null or empty", not "PHP-falsy"). Non-scalar values are excluded too.
 *   2. Sort ASCENDING by param NAME (ksort SORT_STRING — all APS field names are
 *      lowercase snake_case ASCII, so byte order IS alphabetical order).
 *   3. Concatenate each as `name=value` with NO separator between pairs.
 *   4. PREPEND AND APPEND the phrase — PHRASE . concat . PHRASE (the both-ends wrap is
 *      the #1 miss).
 *   5. Plain hash($shaType, …) — NOT hash_hmac; the phrase is WRAPPED, not keyed. Hex.
 *
 * ── Two phrases, routed STRUCTURALLY (design §5.4 — the classic bug, made hard) ──
 * There is deliberately NO generic sign(array, string $phrase) public method — the
 * phrase choice is BAKED INTO the method name, so crossing them cannot be expressed at
 * a call site:
 *   - signRequest()    → the REQUEST phrase (outbound: redirect fields + maintenance bodies)
 *   - verifyResponse() → the RESPONSE phrase (inbound: return + notification)
 *   - signResponse()   → the RESPONSE phrase, for FIXTURES ONLY (minting valid feedback in tests)
 *
 * ── Hex case (design §5.3) ────────────────────────────────────────────────────
 * APS's docs render the digest UPPERCASE while its own PHP sample emits lowercase (and
 * PHP hash() emits lowercase). We EMIT lowercase and COMPARE case-insensitively —
 * strtolower() both sides BEFORE hash_equals(), which stays constant-time.
 *
 * ── Fail-closed lives OUTSIDE this class (by design) ──────────────────────────
 * A plain SHA over a KNOWN-EMPTY phrase is attacker-computable, so an unset phrase must
 * be rejected at the channel boundary (the parser / parseReturn / assertConfigured) —
 * NOT here. This class stays pure, exactly like PayTabsSignature / PaymobHmac.
 */
final class ApsSignature
{
    public function __construct(
        private readonly string $requestPhrase,
        private readonly string $responsePhrase,
        private readonly string $shaType = 'sha256',
    ) {}

    /**
     * Sign an OUTBOUND message with the REQUEST phrase — the Redirection field set
     * (PURCHASE / AUTHORIZATION) and every maintenance body (CAPTURE, VOID_AUTHORIZATION,
     * REFUND, CHECK_STATUS). Returns the lowercase hex digest to place in `signature`.
     *
     * @param  array<string, mixed>  $fields
     */
    public function signRequest(array $fields): string
    {
        return $this->digest($this->concatenate($fields), $this->requestPhrase);
    }

    /**
     * Verify an INBOUND message with the RESPONSE phrase — the return feedback
     * (parseReturn) and the server notification (parseWebhook). Recomputes over the
     * received params (minus `signature`, minus empties) and hash_equals() against the
     * received digest, case-insensitively (design §5.3). hash_equals() ALWAYS.
     *
     * @param  array<string, mixed>  $fields
     */
    public function verifyResponse(array $fields, string $received): bool
    {
        return hash_equals(
            $this->digest($this->concatenate($fields), $this->responsePhrase),
            strtolower(trim($received)),
        );
    }

    /**
     * Sign a feedback field set with the RESPONSE phrase → the hex digest APS would
     * append. FIXTURES ONLY — lets a test mint a genuinely-valid return/notification.
     *
     * @param  array<string, mixed>  $fields
     */
    public function signResponse(array $fields): string
    {
        return $this->digest($this->concatenate($fields), $this->responsePhrase);
    }

    /**
     * Build the phrase-less pre-image core (design §5.1 steps 1-3): drop `signature`,
     * drop null/'' (KEEP '0') and non-scalars, ksort SORT_STRING, join `name=value`
     * with no separator. Public so tests can lock the exact pre-image string.
     *
     * @param  array<string, mixed>  $fields
     */
    public function concatenate(array $fields): string
    {
        unset($fields['signature']);
        $fields = array_filter(
            $fields,
            static fn ($v): bool => $v !== null && $v !== '' && is_scalar($v),
        );
        ksort($fields, SORT_STRING);

        $out = '';
        foreach ($fields as $name => $value) {
            $out .= $name.'='.$this->stringify($value);
        }

        return $out;
    }

    /**
     * The ONE hash: plain hash() (NOT hmac) of PHRASE . concat . PHRASE, lower-cased.
     */
    private function digest(string $concatenation, string $phrase): string
    {
        return strtolower(hash($this->shaType, $phrase.$concatenation.$phrase));
    }

    /**
     * Render a scalar into the pre-image: booleans as 'true'/'false' defensively (APS
     * fields are strings in practice, so this branch is near-unreachable), everything
     * else cast to string exactly as given.
     */
    private function stringify(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }
}
