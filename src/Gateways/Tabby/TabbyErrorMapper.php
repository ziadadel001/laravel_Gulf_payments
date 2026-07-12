<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tabby;

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Exceptions\PaymentException;

/**
 * Translates a NON-2xx Tabby API response into the package's exception hierarchy,
 * mirroring PaymobErrorMapper / MyFatoorahErrorMapper (DESIGN §3.6). Tabby ships
 * no SDK and no exception types, so the input is the HTTP status + decoded body.
 * The transport seam (Concerns\SendsHttpRequests) already maps transport failures
 * / 5xx / 429 to a RETRYABLE GatewayUnavailableException, so this mapper is only
 * ever handed a 4xx the driver must interpret (a business-rule decline vs a
 * config/usage error) — the 5xx/429 branch below is purely defensive.
 *
 * ── Critical scope boundary ──────────────────────────────────────────────────
 * The Tabby ELIGIBILITY REJECTION is NOT an error and NEVER reaches this mapper:
 * it is an HTTP 200 with `status:"rejected"` and is handled as a clean decline
 * inside TabbyGateway::createCheckoutSession() (DESIGN §3.1). The mapper only ever
 * sees a genuine non-2xx.
 *
 * Split (mirrors the Stripe/Paymob/MyFatoorah decline-vs-config contract):
 *  - 5xx / 429 (should be pre-caught)                → GatewayUnavailableException
 *  - 401 / 403 (bad secret / wrong region host)      → GatewayConfigurationException
 *  - 409 (refund DISPUTED conflict)                  → PaymentDeclinedException
 *    (declineCode refund_disputed_conflict) — MUST NOT retry (the Paymob
 *    void_window_elapsed analogue: a disputed payment cannot be refunded again).
 *  - refund-before-CLOSED precondition               → PaymentDeclinedException
 *    (declineCode refund_not_closed) — Tabby only allows a refund once the
 *    payment is CLOSED (RESEARCH §4.2); an early attempt 4xx's with a
 *    "not closed" / "Closed status" message.
 *  - other recognized business rejection needles     → PaymentDeclinedException
 *    ("captured", "exceed", "expired" — DESIGN §3.6).
 *  - any other 4xx                                   → GatewayConfigurationException
 *
 * The decoded body's message + errorType are preserved in the context bag (redact
 * before logging via Support\Redactor).
 */
final class TabbyErrorMapper
{
    /**
     * @param  array<string, mixed>  $body  The decoded JSON error body.
     * @param  array<string, mixed>  $context  Extra caller context (e.g. payment.id, operation).
     */
    public function map(int $status, array $body, array $context = []): PaymentException
    {
        $message = $this->message($body);
        $code = $this->code($body);

        $ctx = $context + array_filter([
            'gateway' => 'tabby',
            'http_status' => $status,
            'tabby_message' => $message,
            'tabby_error_type' => $code,
        ], static fn ($v): bool => $v !== null && $v !== '');

        // Defensive: transport normally pre-catches these (SendsHttpRequests).
        if ($status >= 500 || $status === 429) {
            return GatewayUnavailableException::for(
                'tabby',
                $status === 429 ? 'rate_limited' : 'server_error',
                $ctx,
            );
        }

        if ($status === 401 || $status === 403) {
            return new GatewayConfigurationException(
                $message !== ''
                    ? $message
                    : 'Tabby rejected the secret key — check the sk_test_/sk_live_ prefix and the base_url region pairing (api.tabby.ai vs api.tabby.sa).',
                $ctx,
            );
        }

        // 409 = a disputed payment cannot be refunded again — terminal for THIS
        // call, MUST NOT retry (RESEARCH §4.2, the Paymob void_window_elapsed
        // analogue). Status-driven, so it wins over any message needle.
        if ($status === 409) {
            return new PaymentDeclinedException(
                message: $message !== '' ? $message : 'Tabby rejected the refund: the payment is disputed.',
                declineCode: 'refund_disputed_conflict',
                providerCode: $code,
                context: $ctx + ['business_rule' => 'refund_disputed_conflict'],
            );
        }

        // REFUND-BEFORE-CLOSE precondition: Tabby only allows a refund once the
        // payment reaches CLOSED. In this design a refund is issued against a
        // Succeeded (== CLOSED) row, so this is the belt-and-suspenders surfacing
        // of Tabby's own 4xx (DESIGN §3.4).
        if ($this->indicatesRefundNotClosed($message)) {
            return new PaymentDeclinedException(
                message: $message !== '' ? $message : 'Tabby rejected the refund: the payment has not been closed yet.',
                declineCode: 'refund_not_closed',
                providerCode: $code,
                context: $ctx + ['business_rule' => 'refund_not_closed'],
            );
        }

        // Other recognized non-retryable business-rule rejections.
        if ($this->indicatesBusinessDecline($message)) {
            return new PaymentDeclinedException(
                message: $message !== '' ? $message : 'Tabby rejected the payment operation.',
                declineCode: 'business_rule_rejected',
                providerCode: $code,
                context: $ctx,
            );
        }

        // Anything else 4xx is a config/usage error (bad merchant_code, unknown
        // payment id, malformed request, currency not enabled server-side, ...).
        return new GatewayConfigurationException(
            $message !== '' ? $message : 'Tabby rejected the request.',
            $ctx,
        );
    }

    /**
     * Tabby only allows refunds on a CLOSED payment (RESEARCH §4.2). An early
     * refund 4xx's with a message naming the closed-status precondition.
     */
    private function indicatesRefundNotClosed(string $message): bool
    {
        if ($message === '') {
            return false;
        }

        $m = strtolower($message);

        foreach ([
            'not closed',
            'not been closed',
            'must be closed',
            'closed status',
            'is not closed',
        ] as $needle) {
            if (str_contains($m, $needle)) {
                return true;
            }
        }

        // Belt-and-suspenders: any refund message that names the closed/status
        // precondition (Tabby's phrasing varies, e.g. "You can only refund the
        // payment that has Closed status.").
        return str_contains($m, 'refund')
            && (str_contains($m, 'closed') || str_contains($m, 'status'));
    }

    private function indicatesBusinessDecline(string $message): bool
    {
        if ($message === '') {
            return false;
        }

        $m = strtolower($message);

        foreach ([
            'exceed',            // capture/refund amount exceeds the remaining balance
            'captured',          // e.g. "already captured" / capture on a closed payment
            'expired',           // acting on an expired payment
            'already refunded',
            'declined',
        ] as $needle) {
            if (str_contains($m, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extraction order (DESIGN §3.6): `error`, then `message`, then the first
     * non-empty string leaf.
     *
     * @param  array<string, mixed>  $body
     */
    private function message(array $body): string
    {
        foreach (['error', 'message', 'detail'] as $key) {
            $value = $body[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return $this->firstStringLeaf($body);
    }

    /**
     * Tabby's machine-readable error discriminator, when present (`errorType` /
     * `code`), preserved as the providerCode + in the context bag.
     *
     * @param  array<string, mixed>  $body
     */
    private function code(array $body): ?string
    {
        foreach (['errorType', 'error_type', 'code'] as $key) {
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
