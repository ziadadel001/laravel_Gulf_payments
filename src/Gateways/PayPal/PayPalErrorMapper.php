<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\PayPal;

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Exceptions\PaymentException;

/**
 * Translates a PayPal error into the package's exception hierarchy, mirroring
 * ApsErrorMapper / FawryErrorMapper / TapErrorMapper / PaymobErrorMapper (design §8).
 * The input is the HTTP status + the decoded PayPal error body
 * ({ name, message, details:[{ issue, description, ... }], debug_id }). The transport seam
 * (Concerns\SendsHttpRequests) already maps transport failures / 5xx / 429 to a RETRYABLE
 * GatewayUnavailableException, so map() is normally only handed a real 4xx failure body —
 * the 5xx/429 branch below is purely defensive.
 *
 * ── Classification axis: details[0].issue first, then name (design §8) ─────────
 * PayPal's machine-readable failure lives in `details[].issue` (e.g. INSTRUMENT_DECLINED,
 * ORDER_ALREADY_CAPTURED); the top-level `name` (e.g. UNPROCESSABLE_ENTITY) is the
 * fallback axis. The opaque `message`/`description` are diagnostic text, never parsed for a
 * state decision.
 *
 * ── debug_id in EVERY context (the one field PayPal support asks for, §8) ──────
 * Whatever the outcome, the PayPal `debug_id` is threaded into the thrown exception's
 * context bag so a merchant can hand it straight to PayPal support.
 *
 *  - 401 → GatewayConfigurationException (credentials rejected after the refresh-retry).
 *  - genuine declines (INSTRUMENT_DECLINED / PAYER_CANNOT_PAY / TRANSACTION_REFUSED /
 *    PAYEE_BLOCKED_TRANSACTION) → PaymentDeclinedException.
 *  - benign-final states (ORDER_NOT_APPROVED / ORDER_ALREADY_CAPTURED /
 *    AUTHORIZATION_ALREADY_CAPTURED / ORDER_EXPIRED) → PaymentDeclinedException with the
 *    specific reason — the class authorizeOrder()'s caller treats as no-retry (§5.2).
 *  - preconditions (AUTHORIZATION_VOIDED / MAX_CAPTURE_COUNT_EXCEEDED /
 *    CAPTURE_FULLY_REFUNDED / REFUND_AMOUNT_EXCEEDED) → PaymentDeclinedException, distinct
 *    reasons.
 *  - config-class (CURRENCY_NOT_SUPPORTED / INVALID_CURRENCY_CODE / DECIMALS_NOT_SUPPORTED /
 *    INVALID_RESOURCE_ID / PERMISSION_DENIED / NOT_AUTHORIZED / WEBHOOK_ID_INVALID) →
 *    GatewayConfigurationException.
 *  - DUPLICATE_INVOICE_ID → PaymentDeclinedException (an idempotency echo, benign).
 *  - any other 4xx → PaymentDeclinedException for the 402/422-class, else
 *    GatewayConfigurationException — always with name/issue/debug_id in context.
 */
final class PayPalErrorMapper
{
    /** issue → normalized decline code (a non-retryable PaymentDeclinedException). */
    private const DECLINE_ISSUES = [
        'INSTRUMENT_DECLINED' => 'instrument_declined',
        'PAYER_CANNOT_PAY' => 'payer_cannot_pay',
        'TRANSACTION_REFUSED' => 'transaction_refused',
        'PAYEE_BLOCKED_TRANSACTION' => 'payee_blocked_transaction',
        'ORDER_NOT_APPROVED' => 'order_not_approved',
        'ORDER_ALREADY_CAPTURED' => 'order_already_captured',
        'AUTHORIZATION_ALREADY_CAPTURED' => 'authorization_already_captured',
        'ORDER_EXPIRED' => 'order_expired',
        'AUTHORIZATION_VOIDED' => 'authorization_already_voided',
        'MAX_CAPTURE_COUNT_EXCEEDED' => 'max_capture_count_exceeded',
        'CAPTURE_FULLY_REFUNDED' => 'capture_fully_refunded',
        'REFUND_AMOUNT_EXCEEDED' => 'refund_exceeds_capture',
        'DUPLICATE_INVOICE_ID' => 'duplicate_invoice_id',
    ];

    /** issue → a GatewayConfigurationException (a merchant/config problem, not a decline). */
    private const CONFIG_ISSUES = [
        'CURRENCY_NOT_SUPPORTED',
        'INVALID_CURRENCY_CODE',
        'DECIMALS_NOT_SUPPORTED',
        'INVALID_RESOURCE_ID',
        'PERMISSION_DENIED',
        'NOT_AUTHORIZED',
        'WEBHOOK_ID_INVALID',
    ];

    /**
     * Map a PayPal failure to a package exception (design §8).
     *
     * @param  array<string, mixed>  $body  The decoded PayPal error body.
     * @param  array<string, mixed>  $context  Extra caller context (e.g. order_id, operation).
     */
    public function map(int $httpStatus, array $body, array $context = []): PaymentException
    {
        $issue = $this->firstIssue($body);
        $name = $this->errorName($body);
        $debugId = $this->debugId($body);
        $message = $this->message($body);
        $ctx = $this->context($httpStatus, $issue, $name, $debugId, $message, $context);

        // Defensive: transport normally pre-catches these (SendsHttpRequests).
        if ($httpStatus >= 500 || $httpStatus === 429) {
            return GatewayUnavailableException::for(
                'paypal',
                $httpStatus === 429 ? 'rate_limited' : 'server_error',
                $ctx,
            );
        }

        // Credentials rejected even after the §1.3 refresh-retry.
        if ($httpStatus === 401) {
            return new GatewayConfigurationException($this->credentialMessage($message), $ctx);
        }

        // Classification axis: details[0].issue first, then the top-level name.
        $axis = $issue !== '' ? $issue : $name;

        if (isset(self::DECLINE_ISSUES[$axis])) {
            return $this->decline($message, self::DECLINE_ISSUES[$axis], $axis, $ctx);
        }

        if (in_array($axis, self::CONFIG_ISSUES, true)) {
            return new GatewayConfigurationException(
                $message !== '' ? $message : 'PayPal rejected the request as a configuration error ('.$axis.').',
                $ctx,
            );
        }

        return $this->classifyOther($httpStatus, $axis, $message, $ctx);
    }

    /**
     * An unrecognized 4xx: a 402/422-class body is a decline (the payment could not be
     * processed), a 400/403-class body is a config/usage error. Never a silent success.
     *
     * @param  array<string, mixed>  $ctx
     */
    private function classifyOther(int $httpStatus, string $axis, string $message, array $ctx): PaymentException
    {
        if ($httpStatus === 402 || $httpStatus === 422) {
            return $this->decline($message, 'declined', $axis !== '' ? $axis : null, $ctx);
        }

        return new GatewayConfigurationException(
            $message !== '' ? $message : 'PayPal rejected the request.',
            $ctx,
        );
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    private function decline(string $message, string $declineCode, ?string $providerCode, array $ctx): PaymentDeclinedException
    {
        return new PaymentDeclinedException(
            message: $message !== '' ? $message : 'PayPal declined the payment operation.',
            declineCode: $declineCode,
            providerCode: $providerCode !== '' ? $providerCode : null,
            context: $ctx + ['business_rule' => $declineCode],
        );
    }

    private function credentialMessage(string $message): string
    {
        $hint = 'PayPal rejected the credentials (HTTP 401). Confirm PAYPAL_CLIENT_ID / '
            .'PAYPAL_CLIENT_SECRET and that they belong to the same environment as '
            .'PAYPAL_BASE_URL (sandbox credentials only work on the sandbox host). NOT a '
            .'customer decline; do not retry.';

        return $message !== '' ? $message.' — '.$hint : $hint;
    }

    /**
     * The first `details[].issue`, UPPERCASE ('' when absent).
     *
     * @param  array<string, mixed>  $body
     */
    private function firstIssue(array $body): string
    {
        $details = $body['details'] ?? null;
        if (! is_array($details)) {
            return '';
        }

        foreach ($details as $detail) {
            if (is_array($detail) && isset($detail['issue']) && is_scalar($detail['issue'])) {
                $issue = strtoupper(trim((string) $detail['issue']));
                if ($issue !== '') {
                    return $issue;
                }
            }
        }

        return '';
    }

    /**
     * The top-level `name`, UPPERCASE ('' when absent).
     *
     * @param  array<string, mixed>  $body
     */
    private function errorName(array $body): string
    {
        $name = $body['name'] ?? null;

        return is_scalar($name) ? strtoupper(trim((string) $name)) : '';
    }

    /**
     * The PayPal support handle `debug_id` ('' when absent).
     *
     * @param  array<string, mixed>  $body
     */
    private function debugId(array $body): string
    {
        $debugId = $body['debug_id'] ?? null;

        return is_scalar($debugId) ? trim((string) $debugId) : '';
    }

    /**
     * The human-readable message: the first `details[].description`, then top-level
     * `message`. Diagnostic text only — never parsed for state.
     *
     * @param  array<string, mixed>  $body
     */
    private function message(array $body): string
    {
        $details = $body['details'] ?? null;
        if (is_array($details)) {
            foreach ($details as $detail) {
                if (is_array($detail) && isset($detail['description']) && is_string($detail['description']) && $detail['description'] !== '') {
                    return $detail['description'];
                }
            }
        }

        $message = $body['message'] ?? null;

        return is_string($message) ? $message : '';
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function context(int $httpStatus, string $issue, string $name, string $debugId, string $message, array $context): array
    {
        return $context + array_filter([
            'gateway' => 'paypal',
            'http_status' => $httpStatus,
            'paypal_issue' => $issue,
            'paypal_name' => $name,
            'debug_id' => $debugId,
            'paypal_message' => $message,
        ], static fn ($v): bool => $v !== '');
    }
}
