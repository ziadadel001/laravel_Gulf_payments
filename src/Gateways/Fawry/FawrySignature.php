<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Fawry;

use Gulf\Payments\Data\Money;
use Gulf\Payments\Exceptions\GatewayConfigurationException;

/**
 * Pure, dependency-free signer/verifier for Fawry / FawryPay — the single source of
 * truth for Fawry message integrity and the fixture signer for the test suite (design
 * §5). No framework, no HTTP, no config object — just the `secureKey` and the documented
 * ordered field concatenation. This occupies the PaymobHmac / TapHashstring / ApsSignature
 * slot, and it is the MAKE-OR-BREAK axis of the whole driver.
 *
 * ── THE ALGORITHM — PLAIN secret-SUFFIXED SHA-256, NOT HMAC (design §5.1) ──────
 * Fawry concatenates the secret INTO the hashed string; it does NOT key the hash:
 *
 *     hash('sha256', implode('', $segments) . $secureKey)     ← CORRECT
 *     hash_hmac('sha256', $preimageSansSecret, $secureKey)    ← WRONG (different digest)
 *
 * Reaching for `hash_hmac` (the reflex from Tap/Paymob/PayTabs) produces a DIFFERENT
 * digest for every message and rejects/mis-signs EVERY real webhook. This is the #1 trap
 * — FawrySignatureTest pins it with a NEGATIVE assertion (the hmac twin `!==` the plain
 * digest). This is the 7th distinct verify family among the shipped/ratified drivers
 * (not Tap's HMAC-SHA256 hashstring, not Paymob's HMAC-SHA512, not APS's wrap-both-ends
 * phrase digest — Fawry SUFFIXES the secret only, over bare unlabelled field values).
 *
 * ── The concatenation (design §5.1, §5.2) ─────────────────────────────────────
 * Bare field VALUES concatenated IN ORDER with NO separators, NO labels
 * (`implode('', …)` — the Paymob discipline). An absent optional field contributes an
 * EMPTY segment (`''`) — the segment is KEPT, never dropped and never placeholder'd (the
 * `paymentRefrenceNumber` order-creation case, and the full-capture empty `captureAmount`
 * case, §5.2). `sign()` is generic over an ordered segment list so the integration agent
 * can build ALL of design §5.2's per-endpoint field orders by calling `sign([...])`.
 *
 * ── The 2dp amount formatter (design §5.1, §6) ────────────────────────────────
 * ONE formatter (amount2dp) feeds BOTH the request/webhook body AND the signature — this
 * kills the classic mismatch bug. It renders EGP major-unit values as "10.00" / "20.00"
 * / "580.55", never "10" / "10.0" / a piaster integer. brick-first (Data\Money — EGP is
 * ISO-4217 2-decimal), with a defensive number_format fallback for raw scalars brick
 * rejects (the TapHashstring::formatAmount template). It is a DECIMAL formatter, not a
 * minor-unit converter: amount2dp(2000) === "2000.00", never "20.00".
 *
 * ── Fail-closed placement (design §5.1, §5.3) ─────────────────────────────────
 * sign() guards an empty secureKey FIRST (every request signature needs it → throws
 * GatewayConfigurationException). The webhook parser additionally fails closed on an
 * empty secret before touching the body; the retrieve channel needs no signature at all
 * (TLS + the server-side query is its integrity signal).
 */
final class FawrySignature
{
    public function __construct(
        private readonly string $secureKey,
    ) {}

    /**
     * Sign an ordered list of bare field VALUES: plain SHA-256 hex over
     * implode('', $segments) . secureKey (design §5.1). Generic over the segment list so
     * a caller builds any of the §5.2 per-endpoint field orders. Absent optional fields
     * MUST be passed as '' (the segment stays, empty). FAILS CLOSED on an empty secureKey
     * FIRST — a plain SHA over a known-empty suffix would be attacker-computable.
     *
     * @param  list<string>  $segments  The endpoint's ordered field values.
     *
     * @throws GatewayConfigurationException When the secureKey is empty.
     */
    public function sign(array $segments): string
    {
        if ($this->secureKey === '') {
            throw new GatewayConfigurationException(
                'Fawry secure_key is missing — every request signature and the webhook '
                .'messageSignature is a plain SHA-256 with the secure_key SUFFIXED; without it the '
                .'driver cannot sign or verify anything. Set FAWRY_SECURE_KEY (the merchant secure '
                .'hash key from your Fawry onboarding).',
                ['gateway' => 'fawry', 'reason' => 'missing_secure_key'],
            );
        }

        return hash('sha256', implode('', $segments).$this->secureKey);
    }

    /**
     * Timing-safe verification of an ordered segment list against a received digest. An
     * empty expected digest is rejected outright (never verifies), and the comparison is
     * ALWAYS hash_equals() — constant-time, never === (the package-wide rule, design §5.1).
     *
     * @param  list<string>  $segments
     *
     * @throws GatewayConfigurationException When the secureKey is empty (via sign()).
     */
    public function verify(array $segments, string $expected): bool
    {
        return $expected !== '' && hash_equals($this->sign($segments), $expected);
    }

    /**
     * Format an EGP amount to the load-bearing 2-decimal string ("10.00"), used
     * IDENTICALLY in the body and inside the signature (design §5.1, §6). brick-first via
     * Data\Money (EGP is ISO-4217 2-decimal, so Money::of('20','EGP')->amount() === '20.00');
     * over-precision throws → the defensive number_format fallback fires for the rare raw
     * scalar brick rejects. A DECIMAL formatter, NOT a minor-unit converter — amount2dp(2000)
     * is "2000.00", never "20.00".
     */
    public function amount2dp(mixed $value): string
    {
        try {
            return Money::of((string) $value, 'EGP')->amount();
        } catch (\Throwable) {
            return number_format((float) $value, 2, '.', '');
        }
    }

    /**
     * Build the ordered Notification V2 verify pre-image segments from a decoded webhook
     * body (design §5.3 — THE make-or-break order, verbatim from the portal):
     *
     *   fawryRefNumber
     *     . merchantRefNumber
     *     . paymentAmount        (2dp)
     *     . orderAmount          (2dp)
     *     . orderStatus
     *     . paymentMethod
     *     . paymentRefrenceNumber   ('' for the order-creation notification — Fawry's own
     *                                misspelling of the JSON field; the empty segment is KEPT)
     *
     * The two amounts run through amount2dp (the SAME formatter as the body). Mirrors
     * TapHashstring::concatenate — the pre-image order lives in the signature class, not
     * the parser. Feed to sign()/verify() (or use signNotification()/verifyNotification()).
     *
     * @param  array<string, mixed>  $body  The decoded Notification V2 body.
     * @return list<string>
     */
    public function notificationSegments(array $body): array
    {
        return [
            $this->stringify($body['fawryRefNumber'] ?? null),
            $this->stringify($body['merchantRefNumber'] ?? null),
            $this->amount2dp($body['paymentAmount'] ?? null),
            $this->amount2dp($body['orderAmount'] ?? null),
            $this->stringify($body['orderStatus'] ?? null),
            $this->stringify($body['paymentMethod'] ?? null),
            $this->stringify($body['paymentRefrenceNumber'] ?? null),
        ];
    }

    /**
     * Sign a Notification V2 body → the hex `messageSignature` Fawry would send (design
     * §5.3). Used to mint genuinely-valid fixtures in tests and as the parser's
     * convenience signer.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws GatewayConfigurationException When the secureKey is empty.
     */
    public function signNotification(array $body): string
    {
        return $this->sign($this->notificationSegments($body));
    }

    /**
     * Verify a Notification V2 body against its received `messageSignature` (design §5.3)
     * — the parser convenience. hash_equals() ALWAYS; an empty expected digest is rejected.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws GatewayConfigurationException When the secureKey is empty.
     */
    public function verifyNotification(array $body, string $expected): bool
    {
        return $this->verify($this->notificationSegments($body), $expected);
    }

    /**
     * Render a single field value into a segment: null → '' (the kept-empty segment),
     * everything else cast to string exactly as received (numbers stay unquoted, matching
     * Fawry's raw JSON). Non-scalar values collapse to '' defensively.
     */
    private function stringify(mixed $value): string
    {
        if ($value === null || is_array($value)) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }
}
