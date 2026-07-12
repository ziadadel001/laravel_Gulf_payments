<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tap;

use Gulf\Payments\Data\Money;

/**
 * Pure, dependency-free HMAC-SHA256 calculator for Tap's webhook `hashstring`
 * (design §5, RESEARCH §5). No framework, no HTTP, no config object — just the
 * Secret API Key and the documented ordered, `x_<name>`-labelled concatenation.
 * This is the single source of truth for Tap signature integrity, and it also
 * SIGNS fixtures for the test suite (so a test can mint a genuinely-valid
 * webhook). It is the direct analogue of PaymobHmac — the make-or-break axis.
 *
 * ── The ordered, label-prefixed, separator-less concatenation (design §5.1) ────
 * Each field is prefixed by its literal `x_<name>` label and concatenated with NO
 * separator (the Paymob `implode('', …)` discipline). The order is VERBATIM and
 * NEVER re-sorted at runtime:
 *
 *   "x_id"                . id
 *   "x_amount"            . <amount, CURRENCY-DECIMAL-FORMATTED>   ← the trap (§5.2)
 *   "x_currency"          . currency
 *   "x_gateway_reference" . gateway_reference   ← '' if absent, the LABEL STAYS
 *   "x_payment_reference" . payment_reference
 *   "x_status"            . status
 *   "x_created"           . created             ← transaction.created VERBATIM
 *
 * Field sources off the charge/authorize/refund object (design §5.1):
 *   id                → object top-level `id`
 *   amount            → `amount`, formatted to the currency's ISO-4217 scale
 *   currency          → `currency`
 *   gateway_reference → `reference.gateway` (empty string if unavailable)
 *   payment_reference → `reference.payment`
 *   status            → `status`
 *   created           → `transaction.created` (Unix-ms string, reused UNCHANGED)
 *
 * ── THE amount-formatting trap (design §5.2) ──────────────────────────────────
 * The `amount` MUST be decimal-formatted to the currency's precision BEFORE
 * hashing: a KWD 3 charge hashes `x_amount3.000` (3dp: KWD/BHD/OMR/JOD), a SAR 2
 * charge hashes `x_amount2.00` (2dp: AED/QAR/SAR/USD/EUR/GBP/EGP). This is the
 * ISO-4217 canonical scale, so the formatting is done FLOAT-FREE via brick
 * (Data\Money) — never a hand-rolled decimal table, never a binary float. A naive
 * verifier that hashes the raw JSON amount (`x_amount3`), or drops the empty
 * `gateway_reference` label, rejects EVERY real webhook.
 *
 * ── The HMAC + comparison (design §5.3) ───────────────────────────────────────
 * HMAC-SHA256, HEX digest (no 4th `true`/binary argument). The signing secret is
 * the Secret API Key (`config->secretKey`) — the SAME key as Bearer auth (§1).
 * Comparison is ALWAYS hash_equals() (never ===) — a timing-safe, constant-time
 * check that does not leak the digest byte-by-byte.
 */
final class TapHashstring
{
    /**
     * 3-decimal currencies (design §5.2). Used ONLY by the defensive fallback if
     * brick ever rejects a raw value; brick's ISO-4217 data is the real source of
     * truth for the scale.
     *
     * @var list<string>
     */
    private const THREE_DECIMAL_CURRENCIES = ['KWD', 'BHD', 'OMR', 'JOD'];

    public function __construct(
        private readonly string $secretKey,
    ) {}

    /**
     * Build the ordered, `x_<name>`-labelled concatenation from a charge /
     * authorize / refund object (the decoded webhook body OR a REST retrieve — same
     * shape). The amount is currency-decimal-formatted; every label is emitted even
     * when its value is empty (notably `x_gateway_reference`).
     *
     * @param  array<string, mixed>  $object
     */
    public function concatenate(array $object): string
    {
        $currency = (string) ($object['currency'] ?? '');
        $reference = is_array($object['reference'] ?? null) ? $object['reference'] : [];
        $transaction = is_array($object['transaction'] ?? null) ? $object['transaction'] : [];

        return 'x_id'.$this->stringify($object['id'] ?? null)
            .'x_amount'.$this->formatAmount($object['amount'] ?? null, $currency)
            .'x_currency'.$currency
            .'x_gateway_reference'.$this->stringify($reference['gateway'] ?? null)
            .'x_payment_reference'.$this->stringify($reference['payment'] ?? null)
            .'x_status'.$this->stringify($object['status'] ?? null)
            .'x_created'.$this->stringify($transaction['created'] ?? null);
    }

    /**
     * HMAC-SHA256 HEX digest of a prepared concatenation string. NO 4th argument —
     * a hex digest, never binary (design §5.3).
     */
    public function compute(string $concatenation): string
    {
        return hash_hmac('sha256', $concatenation, $this->secretKey);
    }

    /**
     * Timing-safe comparison of a computed digest against a received `hashstring`.
     * ALWAYS hash_equals(), never === (constant-time — the package-wide rule).
     */
    public function verify(string $concatenation, string $expected): bool
    {
        return hash_equals($this->compute($concatenation), $expected);
    }

    /**
     * Sign an object → the hex `hashstring` Tap would send. Used to build valid
     * fixtures in tests and as the parser's convenience signer.
     *
     * @param  array<string, mixed>  $object
     */
    public function sign(array $object): string
    {
        return $this->compute($this->concatenate($object));
    }

    /**
     * Verify an object against a received `hashstring` (convenience for the parser).
     *
     * @param  array<string, mixed>  $object
     */
    public function verifyObject(array $object, string $expected): bool
    {
        return $this->verify($this->concatenate($object), $expected);
    }

    /**
     * Format the amount to the currency's ISO-4217 decimal scale via brick — the
     * exact-scale decimal STRING ("3.000" KWD, "2.00" SAR), never a float, never a
     * hand-rolled table (design §5.2). Data\Money::of throws on over-precision
     * (RoundingMode::UNNECESSARY — a loud guard); the defensive fallback only fires
     * if brick rejects a raw value, which should never happen for Tap's own scale.
     */
    private function formatAmount(mixed $amount, string $currency): string
    {
        try {
            return Money::of((string) $amount, $currency)->amount(); // "3.000" / "2.00"
        } catch (\Throwable) {
            $decimals = in_array(strtoupper($currency), self::THREE_DECIMAL_CURRENCIES, true) ? 3 : 2;

            return number_format((float) $amount, $decimals, '.', '');
        }
    }

    /**
     * Render a single field value: null → '', everything else cast to string
     * exactly as received (numbers stay unquoted, matching Tap's raw JSON).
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
