<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\PayTabs;

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Exceptions\PaymentException;

/**
 * Translates a PayTabs error into the package's exception hierarchy, mirroring
 * TapErrorMapper / TabbyErrorMapper / PaymobErrorMapper (design §3.8). PayTabs
 * ships no SDK and no exception types, so the input is the HTTP status + decoded
 * body. The transport seam (Concerns\SendsHttpRequests) already maps transport
 * failures / 5xx / 429 to a RETRYABLE GatewayUnavailableException, so map() is
 * normally only handed a 4xx — the 5xx/429 branch below is purely defensive.
 *
 * ── PayTabs has TWO error surfaces (design §3.8) ──────────────────────────────
 *  1. A genuine NON-2xx: `{code, message}` (auth failures, malformed requests,
 *     unknown ids). Handled by map(int $status, array $body, ...).
 *  2. The 200-BODY DECLINE trap (the Tabby "never trust the HTTP code alone" rule):
 *     a Direct op (capture/void/refund) can return HTTP 200 whose
 *     `payment_result.response_status` is `E`/`D`. The driver's op methods detect
 *     that and route the body here EXPLICITLY via declineFromResult() — this mapper
 *     never guesses that a 200 is a decline on its own.
 *
 * Split (mirrors the Tap/Tabby/Paymob decline-vs-config contract):
 *  - 5xx / 429 (should be pre-caught)                     → GatewayUnavailableException
 *  - 401 / 403 / an "Authentication failed" message       → GatewayConfigurationException
 *    whose message pins the THREE-way pairing: profile_id + server_key + region
 *    base_url must all belong to the SAME profile (a region mismatch is the #1
 *    cause — RESEARCH §1.2). NOT a customer decline; MUST NOT retry.
 *  - a Direct-op business rejection (capture / void / refund preconditions)
 *                                                         → PaymentDeclinedException
 *    (declineCode capture_unavailable / void_unavailable / refund_exceeds_remaining
 *    / refund_unavailable / business_rule_rejected). MUST NOT retry.
 *  - any other 4xx                                        → GatewayConfigurationException
 *
 * The decoded message + PayTabs code are preserved in the context bag (redact
 * before logging via Support\Redactor).
 */
final class PayTabsErrorMapper
{
    /**
     * Map a NON-2xx PayTabs response to a package exception.
     *
     * @param  array<string, mixed>  $body  The decoded JSON error body.
     * @param  array<string, mixed>  $context  Extra caller context (e.g. tran_ref, operation).
     */
    public function map(int $status, array $body, array $context = []): PaymentException
    {
        $message = $this->message($body);
        $code = $this->code($body);
        $ctx = $this->context($status, $message, $code, $context);

        // Defensive: transport normally pre-catches these (SendsHttpRequests).
        if ($status >= 500 || $status === 429) {
            return GatewayUnavailableException::for(
                'paytabs',
                $status === 429 ? 'rate_limited' : 'server_error',
                $ctx,
            );
        }

        // Auth/config failure — the region/profile/key three-way pairing (RESEARCH §1.2).
        if ($status === 401 || $status === 403 || $this->indicatesAuthFailure($message)) {
            return new GatewayConfigurationException($this->authFailureMessage($message), $ctx);
        }

        // A recognized Direct-op business rejection is a non-retryable decline.
        $declineCode = $this->classifyDecline($message);
        if ($declineCode !== null) {
            return $this->decline($message, $declineCode, $code, $ctx);
        }

        // Anything else 4xx is a config/usage error (unknown id, malformed request, ...).
        return new GatewayConfigurationException(
            $message !== '' ? $message : 'PayTabs rejected the request.',
            $ctx,
        );
    }

    /**
     * The 200-BODY DECLINE trap (design §3.8): a Direct op returned HTTP 200 whose
     * `payment_result.response_status` is `E`/`D`. The driver routes the body here
     * EXPLICITLY. Always a PaymentDeclinedException (the body already says E/D);
     * classified by needle, defaulting to a plain `declined` when the phrasing is
     * unrecognized (still a decline, never a config error).
     *
     * @param  array<string, mixed>  $tx  The transaction object with the E/D payment_result.
     * @param  array<string, mixed>  $context  Extra caller context.
     */
    public function declineFromResult(array $tx, array $context = []): PaymentDeclinedException
    {
        $message = $this->message($tx);
        $code = $this->code($tx);
        $ctx = $this->context(200, $message, $code, $context);

        return $this->decline($message, $this->classifyDecline($message) ?? 'declined', $code, $ctx);
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    private function decline(string $message, string $declineCode, ?string $code, array $ctx): PaymentDeclinedException
    {
        return new PaymentDeclinedException(
            message: $message !== '' ? $message : 'PayTabs declined the payment operation.',
            declineCode: $declineCode,
            providerCode: $code,
            context: $ctx + ['business_rule' => $declineCode],
        );
    }

    /**
     * PayTabs surfaces a credential/region mismatch as "(E): Authentication failed.
     * Check profile ID and authentication header" (RESEARCH §1.2).
     */
    private function indicatesAuthFailure(string $message): bool
    {
        if ($message === '') {
            return false;
        }

        $m = strtolower($message);

        return str_contains($m, 'authentication failed')
            || (str_contains($m, 'profile id') && str_contains($m, 'authentication'));
    }

    private function authFailureMessage(string $message): string
    {
        $hint = 'PayTabs rejected the credentials — the profile_id, the server_key, and the region '
            .'base_url must ALL belong to the same profile (a region mismatch is the usual cause). '
            .'Region hosts: '.implode(' | ', PayTabsConfig::REGION_HOSTS).'.';

        return $message !== '' ? $message.' — '.$hint : $hint;
    }

    /**
     * Classify a Direct-op business rejection to a decline code, or null when the
     * message is not a recognized business decline. Refund is checked FIRST because
     * a refund rejection often names the "captured" amount (which would otherwise
     * mis-catch as a capture rejection).
     */
    private function classifyDecline(string $message): ?string
    {
        if ($message === '') {
            return null;
        }

        $m = strtolower($message);

        if (str_contains($m, 'refund')) {
            return $this->containsAny($m, ['exceed', 'greater than', 'more than', 'remaining', 'available amount'])
                ? 'refund_exceeds_remaining'
                : 'refund_unavailable';
        }

        if (str_contains($m, 'void') || str_contains($m, 'release')) {
            return 'void_unavailable';
        }

        if (str_contains($m, 'capture')) {
            return 'capture_unavailable';
        }

        if ($this->containsAny($m, [
            'declined',
            'decline',
            'insufficient',
            'expired',
            'exceed',
            'not available',
            'not allowed',
            'invalid amount',
        ])) {
            return 'business_rule_rejected';
        }

        return null;
    }

    /**
     * @param  list<string>  $needles
     */
    private function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function context(int $status, string $message, ?string $code, array $context): array
    {
        return $context + array_filter([
            'gateway' => 'paytabs',
            'http_status' => $status,
            'paytabs_message' => $message,
            'paytabs_code' => $code,
        ], static fn ($v): bool => $v !== null && $v !== '');
    }

    /**
     * Extract a human-readable message. PayTabs surfaces it at
     * `payment_result.response_message` (the 200-body decline), then a top-level
     * `message`/`result`, then the first string leaf.
     *
     * @param  array<string, mixed>  $body
     */
    private function message(array $body): string
    {
        $result = $body['payment_result'] ?? null;
        if (is_array($result)) {
            $rm = $result['response_message'] ?? null;
            if (is_string($rm) && $rm !== '') {
                return $rm;
            }
        }

        foreach (['message', 'result', 'error', 'detail'] as $key) {
            $value = $body[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return $this->firstStringLeaf($body);
    }

    /**
     * PayTabs' machine-readable code: `payment_result.response_code` (the 200-body
     * decline), then a top-level `code`/`response_code`. Preserved as the
     * providerCode + in the context bag.
     *
     * @param  array<string, mixed>  $body
     */
    private function code(array $body): ?string
    {
        $result = $body['payment_result'] ?? null;
        if (is_array($result)) {
            $rc = $result['response_code'] ?? null;
            if (is_string($rc) && $rc !== '') {
                return $rc;
            }
            if (is_int($rc)) {
                return (string) $rc;
            }
        }

        foreach (['code', 'response_code', 'error_code'] as $key) {
            $value = $body[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
            if (is_int($value)) {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * The first non-empty string anywhere in the body (one level deep), a last
     * resort so a malformed error still surfaces something human-readable.
     *
     * @param  array<string, mixed>  $body
     */
    private function firstStringLeaf(array $body): string
    {
        foreach ($body as $value) {
            if (is_string($value) && $value !== '') {
                return $value;
            }
            if (is_array($value)) {
                foreach ($value as $leaf) {
                    if (is_string($leaf) && $leaf !== '') {
                        return $leaf;
                    }
                }
            }
        }

        return '';
    }
}
