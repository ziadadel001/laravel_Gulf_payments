<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Paymob;

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Exceptions\PaymentException;

/**
 * Translates a NON-2xx Paymob API response into the package's exception
 * hierarchy, mirroring StripeErrorMapper's role (DESIGN §3). Paymob ships no SDK
 * and no exception types, so the natural input is the HTTP status + decoded body:
 * the transport seam (Concerns\SendsHttpRequests) already maps transport
 * failures / 5xx / 429 to a RETRYABLE GatewayUnavailableException, so this mapper
 * only ever sees a 4xx the driver must interpret (a business-rule decline vs a
 * config/usage error) — it NEVER guesses a decline.
 *
 * Split (mirrors the Stripe decline-vs-transport contract):
 *  - 401 / 403 (bad secret/key, no access)          → GatewayConfigurationException
 *  - a recognized business-rule rejection            → PaymentDeclinedException
 *    (MUST NOT retry), notably the SAME-DAY VOID rule: a void after settlement is
 *    rejected by Paymob and the merchant must refund instead (RESEARCH §5 / §2).
 *  - refund-exceeds-amount / capture-on-non-auth     → PaymentDeclinedException
 *  - any other 4xx                                   → GatewayConfigurationException
 *  - defensive 5xx/429 (should be pre-caught)        → GatewayUnavailableException
 *
 * The decoded body's message + Paymob code are preserved in the context bag
 * (redact before logging).
 */
final class PaymobErrorMapper
{
    /**
     * @param  array<string, mixed>  $body  The decoded JSON error body.
     * @param  array<string, mixed>  $context  Extra caller context (e.g. transaction_id).
     */
    public function map(int $status, array $body, array $context = []): PaymentException
    {
        $message = $this->message($body);
        $code = $this->code($body);

        $ctx = $context + array_filter([
            'gateway' => 'paymob',
            'http_status' => $status,
            'paymob_message' => $message,
            'paymob_code' => $code,
        ], static fn ($v) => $v !== null);

        // Defensive: transport normally pre-catches these (SendsHttpRequests).
        if ($status >= 500 || $status === 429) {
            return GatewayUnavailableException::for(
                'paymob',
                $status === 429 ? 'rate_limited' : 'server_error',
                $ctx,
            );
        }

        if ($status === 401 || $status === 403) {
            return new GatewayConfigurationException(
                $message !== '' ? $message : 'Paymob rejected the credentials.',
                $ctx,
            );
        }

        // SAME-DAY VOID business rule: a void past the settlement window is
        // terminal for this call — the merchant must refund instead.
        if ($this->indicatesVoidWindowElapsed($message)) {
            return new PaymentDeclinedException(
                message: $message !== '' ? $message : 'Void window elapsed; refund the transaction instead (same-day void only).',
                declineCode: 'void_window_elapsed',
                providerCode: $code,
                context: $ctx + ['business_rule' => 'same_day_void_only'],
            );
        }

        // Other recognized non-retryable business-rule rejections.
        if ($this->indicatesBusinessDecline($message)) {
            return new PaymentDeclinedException(
                message: $message !== '' ? $message : 'Paymob rejected the payment operation.',
                declineCode: 'business_rule_rejected',
                providerCode: $code,
                context: $ctx,
            );
        }

        // Anything else 4xx is a config/usage error (bad integration id, currency
        // mismatch, malformed request, unknown transaction id, ...).
        return new GatewayConfigurationException(
            $message !== '' ? $message : 'Paymob rejected the request.',
            $ctx,
        );
    }

    private function indicatesVoidWindowElapsed(string $message): bool
    {
        if ($message === '') {
            return false;
        }

        $m = strtolower($message);

        // A void rejected because the transaction is already settled / past the
        // same-day window (Paymob's phrasing varies across regions).
        $mentionsVoid = str_contains($m, 'void') || str_contains($m, 'settl');

        return $mentionsVoid && (
            str_contains($m, 'settl')          // "already settled" / "settlement"
            || str_contains($m, 'same day')
            || str_contains($m, 'same-day')
            || str_contains($m, 'refund instead')
            || str_contains($m, 'cannot be voided')
            || str_contains($m, 'window')
        );
    }

    private function indicatesBusinessDecline(string $message): bool
    {
        if ($message === '') {
            return false;
        }

        $m = strtolower($message);

        foreach ([
            'exceed',           // refund amount exceeds the transaction
            'declined',
            'not an auth',      // capture on a non-auth transaction
            'not authorized',
            'already refunded',
            'insufficient',
        ] as $needle) {
            if (str_contains($m, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function message(array $body): string
    {
        foreach (['message', 'detail', 'error', 'error_description'] as $key) {
            $value = $body[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        // Paymob validation errors sometimes come as {"field": ["msg", ...]}.
        foreach ($body as $value) {
            if (is_string($value) && $value !== '') {
                return $value;
            }
            if (is_array($value) && isset($value[0]) && is_string($value[0]) && $value[0] !== '') {
                return $value[0];
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function code(array $body): ?string
    {
        foreach (['code', 'error_code', 'transaction_processed_callback_responses'] as $key) {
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
}
