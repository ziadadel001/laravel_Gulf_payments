<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tabby;

use Gulf\Payments\Exceptions\WebhookSignatureException;

/**
 * Pure, dependency-free STATIC SHARED-SECRET HEADER verifier for Tabby webhooks
 * (DESIGN §5, RESEARCH §5.3). This class occupies the same slot as
 * PaymobHmac / MyFatoorahHmac — but Tabby does NOT sign its webhooks, so there
 * is NO algorithm to replicate and this is emphatically NOT an HMAC verifier.
 *
 * ── The mechanism (RESEARCH §5.3) ────────────────────────────────────────────
 * At webhook-registration time the merchant chooses BOTH an arbitrary header
 * name (`header.title`, e.g. "X-Tabby-Webhook-Secret") AND a random secret value
 * (`header.value`); Tabby echoes that exact header verbatim on every delivery.
 * Verification is therefore a flat, constant-time equality check of the
 * configured value against the received header — nothing is hashed. The pair is
 * stored in the driver's own config (webhook_secret_header / webhook_secret),
 * never fetched from Tabby per-request. Building an HMAC-SHA256 verifier here
 * "to be safe" would be wrong: there is no signing scheme to reproduce.
 *
 * ── Fail-closed empty-secret guard (the ratified precedent) ──────────────────
 * Adopted verbatim from MyFatoorahWebhookParser (`missing_webhook_secret`) /
 * PaymobWebhookParser (`requireHmacSecret`): a configured EMPTY expected value is
 * even more dangerous here than an empty HMAC key. hash_equals('', '') is TRUE,
 * so with no secret set a forged request carrying an empty (or absent, coerced
 * to '') header would "match". We therefore reject EVERY delivery before reading
 * the header bag when `webhook_secret` is unset — a misconfigured install must
 * never silently accept attacker-forged Tabby webhooks (fake Succeeded/Refunded
 * confirmations). This guard lives on the webhook channel only; the retrieve-
 * based return channel confirms via a TLS GET and needs no secret (the
 * MyFatoorah split).
 *
 * Comparison is ALWAYS hash_equals() (never ===) — a timing-safe check, the
 * package-wide rule (PaymobHmac / MyFatoorahHmac).
 */
final class TabbyWebhookVerifier
{
    /**
     * @param  string  $headerTitle  The merchant-chosen header NAME registered with
     *                               Tabby (config `webhook_secret_header`, default
     *                               "X-Tabby-Webhook-Secret").
     * @param  string  $headerValue  The merchant-chosen random secret VALUE registered
     *                               with Tabby (config `webhook_secret`).
     */
    public function __construct(
        private readonly string $headerTitle,
        private readonly string $headerValue,
    ) {}

    /**
     * Verify an incoming Tabby webhook delivery by comparing the configured
     * shared-secret header against the received one. Returns nothing on success;
     * throws on every failure so the caller (TabbyWebhookParser::fromWebhook) can
     * treat it as a hard security boundary (ingress → 400, state untouched).
     *
     * Order is load-bearing:
     *   1. fail CLOSED on an empty configured secret (misconfiguration) —
     *      `missing_webhook_secret`, BEFORE touching the header bag;
     *   2. absent/empty received header → `missing_signature`;
     *   3. value mismatch → `signature_mismatch`.
     *
     * @param  array<string, mixed>  $headers  Laravel's lower-cased, array-wrapped
     *                                         header bag (Request::headers->all()).
     *
     * @throws WebhookSignatureException
     */
    public function verify(array $headers): void
    {
        // (1) Fail-closed empty-secret guard — a misconfigured install (no
        // webhook_secret) must reject every delivery rather than "match" an empty
        // or absent header via hash_equals('', '') === true.
        if ($this->headerValue === '') {
            throw WebhookSignatureException::for('tabby', 'missing_webhook_secret');
        }

        // (2) Read the merchant-chosen header title CASE-INSENSITIVELY over the
        // lower-cased, array-wrapped header bag. Absent/empty → not verifiable.
        $received = $this->headerValue($headers, $this->headerTitle);
        if ($received === '') {
            throw WebhookSignatureException::for('tabby', 'missing_signature');
        }

        // (3) Constant-time equality — ALWAYS hash_equals(), never ===.
        if (! hash_equals($this->headerValue, $received)) {
            throw WebhookSignatureException::for('tabby', 'signature_mismatch');
        }
    }

    /**
     * Case-insensitively read a single header value from Laravel's lower-cased,
     * array-wrapped header bag. Reused verbatim from MyFatoorahWebhookParser so
     * both drivers resolve headers identically. Returns '' when absent or
     * non-scalar.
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
}
