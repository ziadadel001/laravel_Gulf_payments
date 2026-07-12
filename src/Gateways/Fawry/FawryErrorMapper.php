<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Fawry;

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Exceptions\PaymentException;

/**
 * Translates a Fawry error into the package's exception hierarchy, mirroring
 * ApsErrorMapper / PayTabsErrorMapper / TapErrorMapper / PaymobErrorMapper (design §3.7).
 * Fawry ships no SDK and no exception types, so the input is the HTTP status + decoded
 * body. The transport seam (Concerns\SendsHttpRequests) already maps transport
 * failures / 5xx / 429 to a RETRYABLE GatewayUnavailableException, so map() is normally
 * only handed a real failure body — the 5xx/429 branch below is purely defensive.
 *
 * ── The 200-with-error-body trap (design §3.7) ────────────────────────────────
 * Fawry reports failures BOTH as HTTP errors AND as `statusCode != 200` INSIDE an HTTP
 * 200 body (the charge/refund responses embed `statusCode` / `statusDescription`), so the
 * op methods route body-level failures here EXPLICITLY — map(200, $body, $context). This
 * mapper never guesses that a 200 is a failure on its own; the caller decides by
 * inspecting the Fawry `statusCode`.
 *
 * ── Classification keys off the Fawry `statusCode`, never human strings (§3.7) ─
 *  - 9901 invalid merchant code   → GatewayConfigurationException
 *  - 9946 invalid signature       → GatewayConfigurationException whose message pins the
 *                                    TWO traps: the per-endpoint FIELD ORDER and the 2dp
 *                                    amount formatting (§5) — the marquee diagnosis.
 *  - 9938 order not found         → GatewayConfigurationException (a bad reference)
 *  - 9935 refund exceeds paid     → PaymentDeclinedException (refund_exceeds_paid)
 *  - 9954 order not yet paid      → PaymentDeclinedException (refund_precondition)
 *  - card/auth declines (a `failureErrorCode` is present) → PaymentDeclinedException with
 *                                    the native failure code + description preserved.
 *  - 5xx / 429 / transport        → GatewayUnavailableException (defensive; retryable).
 *  - unknown 4xx / unknown code   → GatewayConfigurationException base with the redacted
 *                                    body — NEVER a silent success.
 *
 * The Fawry statusCode + statusDescription (+ any failureErrorCode) are preserved in the
 * context bag (redact before logging via Support\Redactor). The description is opaque
 * diagnostic text — never parsed for a state decision.
 */
final class FawryErrorMapper
{
    /** Fawry status code: invalid merchant code (a credential/config error). */
    private const CODE_INVALID_MERCHANT = '9901';

    /** Fawry status code: invalid signature (the crossed field-order / 2dp-format symptom). */
    private const CODE_INVALID_SIGNATURE = '9946';

    /** Fawry status code: order not found (a bad reference). */
    private const CODE_ORDER_NOT_FOUND = '9938';

    /** Fawry status code: refund amount exceeds the paid amount (a business decline). */
    private const CODE_REFUND_EXCEEDS_PAID = '9935';

    /** Fawry status code: order not yet paid — a refund precondition failure (a decline). */
    private const CODE_REFUND_PRECONDITION = '9954';

    /**
     * Map a Fawry failure to a package exception. Handed either a genuine non-2xx OR a
     * 200-body failure the op method detected (design §3.7).
     *
     * @param  array<string, mixed>  $body  The decoded Fawry response body.
     * @param  array<string, mixed>  $context  Extra caller context (e.g. merchantRefNum, operation).
     */
    public function map(int $httpStatus, array $body, array $context = []): PaymentException
    {
        $statusCode = $this->statusCode($body);
        $description = $this->description($body);
        $failureCode = $this->failureErrorCode($body);
        $ctx = $this->context($httpStatus, $statusCode, $description, $failureCode, $context);

        // Defensive: transport normally pre-catches these (SendsHttpRequests).
        if ($httpStatus >= 500 || $httpStatus === 429) {
            return GatewayUnavailableException::for(
                'fawry',
                $httpStatus === 429 ? 'rate_limited' : 'server_error',
                $ctx,
            );
        }

        return match ($statusCode) {
            self::CODE_INVALID_MERCHANT => new GatewayConfigurationException($this->merchantMessage($description), $ctx),
            self::CODE_INVALID_SIGNATURE => new GatewayConfigurationException($this->signatureMessage($description), $ctx),
            self::CODE_ORDER_NOT_FOUND => new GatewayConfigurationException($this->orderNotFoundMessage($description), $ctx),
            self::CODE_REFUND_EXCEEDS_PAID => $this->decline($description, 'refund_exceeds_paid', $statusCode, $ctx),
            self::CODE_REFUND_PRECONDITION => $this->decline($description, 'refund_precondition', $statusCode, $ctx),
            default => $this->classifyOther($failureCode, $description, $ctx),
        };
    }

    /**
     * A card/auth decline carries a `failureErrorCode` (the failure family) — a
     * non-retryable decline with the native code + description preserved. Anything else is
     * an unknown 4xx / unknown body code: a config/usage error surfaced loud, never a
     * silent success.
     *
     * @param  array<string, mixed>  $ctx
     */
    private function classifyOther(string $failureCode, string $description, array $ctx): PaymentException
    {
        if ($failureCode !== '') {
            return $this->decline($description, 'declined', $failureCode, $ctx);
        }

        return new GatewayConfigurationException(
            $description !== '' ? $description : 'Fawry rejected the request.',
            $ctx,
        );
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    private function decline(string $message, string $declineCode, ?string $providerCode, array $ctx): PaymentDeclinedException
    {
        return new PaymentDeclinedException(
            message: $message !== '' ? $message : 'Fawry declined the payment operation.',
            declineCode: $declineCode,
            providerCode: $providerCode !== '' ? $providerCode : null,
            context: $ctx + ['business_rule' => $declineCode],
        );
    }

    /**
     * The invalid-signature diagnosis (Fawry 9946): the two things that break every real
     * message — the per-endpoint FIELD ORDER and the 2dp amount formatting (design §5, §3.7).
     */
    private function signatureMessage(string $message): string
    {
        $hint = 'Fawry rejected the signature (status code 9946). Check the per-endpoint FIELD ORDER '
            .'and the 2dp amount formatting (§5): the signature is a PLAIN secret-suffixed SHA-256 '
            .'(NOT HMAC) over bare field values concatenated in the endpoint\'s exact order, with EGP '
            .'amounts formatted "10.00" — the SAME 2dp string used in the body.';

        return $message !== '' ? $message.' — '.$hint : $hint;
    }

    private function merchantMessage(string $message): string
    {
        $hint = 'Fawry rejected the merchant code (status code 9901). Confirm FAWRY_MERCHANT_CODE and '
            .'that it belongs to the same environment as the base URL (staging credentials only work '
            .'on the staging host). NOT a customer decline; do not retry.';

        return $message !== '' ? $message.' — '.$hint : $hint;
    }

    private function orderNotFoundMessage(string $message): string
    {
        $hint = 'Fawry could not find the order (status code 9938) — the merchantRefNumber / '
            .'referenceNumber does not match a known order.';

        return $message !== '' ? $message.' — '.$hint : $hint;
    }

    /**
     * The Fawry `statusCode`, normalized to a string ('' when absent). Fawry sends it as a
     * JSON number (e.g. 200, 9901); accept int or string.
     *
     * @param  array<string, mixed>  $body
     */
    private function statusCode(array $body): string
    {
        return $this->scalarString($body['statusCode'] ?? null);
    }

    /**
     * The human-readable Fawry `statusDescription` (then a top-level `message`). Diagnostic
     * text only — never parsed for state.
     *
     * @param  array<string, mixed>  $body
     */
    private function description(array $body): string
    {
        foreach (['statusDescription', 'message', 'error'] as $key) {
            $value = $body[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * The native card/auth `failureErrorCode`, normalized to a string ('' when absent) —
     * its presence marks the decline family (design §3.7).
     *
     * @param  array<string, mixed>  $body
     */
    private function failureErrorCode(array $body): string
    {
        return $this->scalarString($body['failureErrorCode'] ?? null);
    }

    /**
     * Coerce a scalar (Fawry sends codes as numbers or strings) to a clean string; '' for
     * null / non-scalar.
     */
    private function scalarString(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function context(int $httpStatus, string $statusCode, string $description, string $failureCode, array $context): array
    {
        return $context + array_filter([
            'gateway' => 'fawry',
            'http_status' => $httpStatus,
            'fawry_status_code' => $statusCode,
            'fawry_status_description' => $description,
            'fawry_failure_error_code' => $failureCode,
        ], static fn ($v): bool => $v !== '');
    }
}
