<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tap;

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Exceptions\PaymentException;

/**
 * Translates a NON-2xx Tap API response into the package's exception hierarchy,
 * mirroring TabbyErrorMapper / PaymobErrorMapper (design §4, §8). Tap ships no SDK
 * and no exception types, so the input is the HTTP status + decoded body. The
 * transport seam (Concerns\SendsHttpRequests) already maps transport failures /
 * 5xx / 429 to a RETRYABLE GatewayUnavailableException, so this mapper is only
 * ever handed a 4xx the driver must interpret — the 5xx/429 branch below is purely
 * defensive.
 *
 * ── Tap's error shape ─────────────────────────────────────────────────────────
 * Tap returns request-level errors as `{"errors":[{"code":"...","description":
 * "..."}]}`. A CARD DECLINE is NOT a 4xx — it is an HTTP 200 charge with
 * `status: DECLINED/FAILED`, handled as a clean decline by TapStatusMapper. This
 * mapper only ever sees a genuine non-2xx (bad key, unknown id, a business-rule
 * precondition).
 *
 * Split (mirrors the Stripe/Tabby/Paymob decline-vs-config contract):
 *  - 5xx / 429 (should be pre-caught)                → GatewayUnavailableException
 *  - 401 / 403 (bad secret key)                      → GatewayConfigurationException
 *  - void against a missing/unvoidable authorize     → PaymentDeclinedException
 *    (declineCode void_authorize_not_found — Tap code 1115, design §4.3). MUST NOT
 *    retry: the authorize is gone or already resolved.
 *  - refund against a non-captured charge            → PaymentDeclinedException
 *    (declineCode refund_precondition — a refund is only valid once the charge is
 *    captured, design §4.4).
 *  - other recognized business rejection needles     → PaymentDeclinedException
 *    (declineCode business_rule_rejected).
 *  - any other 4xx                                   → GatewayConfigurationException
 *
 * The decoded body's description + Tap code are preserved in the context bag
 * (redact before logging via Support\Redactor).
 */
final class TapErrorMapper
{
    /**
     * @param  array<string, mixed>  $body  The decoded JSON error body.
     * @param  array<string, mixed>  $context  Extra caller context (e.g. charge id, operation).
     */
    public function map(int $status, array $body, array $context = []): PaymentException
    {
        $message = $this->message($body);
        $code = $this->code($body);

        $ctx = $context + array_filter([
            'gateway' => 'tap',
            'http_status' => $status,
            'tap_message' => $message,
            'tap_code' => $code,
        ], static fn ($v): bool => $v !== null && $v !== '');

        // Defensive: transport normally pre-catches these (SendsHttpRequests).
        if ($status >= 500 || $status === 429) {
            return GatewayUnavailableException::for(
                'tap',
                $status === 429 ? 'rate_limited' : 'server_error',
                $ctx,
            );
        }

        if ($status === 401 || $status === 403) {
            return new GatewayConfigurationException(
                $message !== ''
                    ? $message
                    : 'Tap rejected the secret key — check the sk_test_/sk_live_ prefix (the same key authenticates Bearer and signs the webhook hashstring).',
                $ctx,
            );
        }

        // VOID against a missing/already-resolved authorize (Tap code 1115). Terminal
        // for THIS call — the hold is gone or already voided/captured (design §4.3).
        if ($this->indicatesAuthorizeNotFound($code, $message)) {
            return new PaymentDeclinedException(
                message: $message !== '' ? $message : 'Tap rejected the void: the authorization was not found or is no longer voidable.',
                declineCode: 'void_authorize_not_found',
                providerCode: $code,
                context: $ctx + ['business_rule' => 'void_authorize_not_found'],
            );
        }

        // REFUND PRECONDITION: a refund is only valid once the charge is captured
        // (design §4.4). In this design a refund is issued against a Succeeded /
        // captured row, so this is the belt-and-suspenders surfacing of Tap's 4xx.
        if ($this->indicatesRefundPrecondition($message)) {
            return new PaymentDeclinedException(
                message: $message !== '' ? $message : 'Tap rejected the refund: the charge is not in a refundable (captured) state.',
                declineCode: 'refund_precondition',
                providerCode: $code,
                context: $ctx + ['business_rule' => 'refund_precondition'],
            );
        }

        // Other recognized non-retryable business-rule rejections.
        if ($this->indicatesBusinessDecline($message)) {
            return new PaymentDeclinedException(
                message: $message !== '' ? $message : 'Tap rejected the payment operation.',
                declineCode: 'business_rule_rejected',
                providerCode: $code,
                context: $ctx,
            );
        }

        // Anything else 4xx is a config/usage error (unknown id, malformed request,
        // currency not enabled server-side, ...).
        return new GatewayConfigurationException(
            $message !== '' ? $message : 'Tap rejected the request.',
            $ctx,
        );
    }

    /**
     * A void 4xx'd because the authorize id is unknown or already resolved: Tap
     * surfaces this as code 1115 or an "authorize ... not found" message (design §4.3).
     */
    private function indicatesAuthorizeNotFound(?string $code, string $message): bool
    {
        if ($code === '1115') {
            return true;
        }

        if ($message === '') {
            return false;
        }

        $m = strtolower($message);

        return (str_contains($m, 'authorize') || str_contains($m, 'authorization'))
            && (str_contains($m, 'not found')
                || str_contains($m, 'does not exist')
                || str_contains($m, 'no longer')
                || str_contains($m, 'cannot be voided'));
    }

    /**
     * A refund 4xx'd because the charge is not in a refundable (captured) state
     * (design §4.4). Tap's phrasing varies, so match the precondition needles.
     */
    private function indicatesRefundPrecondition(string $message): bool
    {
        if ($message === '') {
            return false;
        }

        $m = strtolower($message);

        // Explicit precondition needles ONLY — deliberately NOT a fuzzy
        // "refund + captured" match, which would mis-catch an amount-exceeds
        // decline ("refund exceeds the captured amount", an `exceed` business
        // rejection).
        foreach ([
            'not captured',
            'uncaptured',
            'must be captured',
            'not refundable',
            'not in a refundable',
            'cannot be refunded',
            'not settled',
        ] as $needle) {
            if (str_contains($m, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function indicatesBusinessDecline(string $message): bool
    {
        if ($message === '') {
            return false;
        }

        $m = strtolower($message);

        foreach ([
            'declined',
            'insufficient',
            'exceed',             // refund/capture amount exceeds the remaining balance
            'expired',
            'already refunded',
            'already captured',
            'already voided',
        ] as $needle) {
            if (str_contains($m, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extract a human-readable message. Tap's canonical shape is
     * `{"errors":[{"code","description"}]}`; the first non-empty `description`
     * wins, then top-level message/error/detail, then the first string leaf.
     *
     * @param  array<string, mixed>  $body
     */
    private function message(array $body): string
    {
        $errors = $body['errors'] ?? null;
        if (is_array($errors)) {
            foreach ($errors as $error) {
                if (is_array($error)) {
                    $desc = $error['description'] ?? null;
                    if (is_string($desc) && $desc !== '') {
                        return $desc;
                    }
                }
            }
        }

        foreach (['message', 'error', 'detail'] as $key) {
            $value = $body[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return $this->firstStringLeaf($body);
    }

    /**
     * Tap's machine-readable error discriminator (`errors[].code`, then a top-level
     * `code`/`error_code`), preserved as the providerCode + in the context bag.
     *
     * @param  array<string, mixed>  $body
     */
    private function code(array $body): ?string
    {
        $errors = $body['errors'] ?? null;
        if (is_array($errors)) {
            foreach ($errors as $error) {
                if (is_array($error)) {
                    $value = $error['code'] ?? null;
                    if (is_string($value) && $value !== '') {
                        return $value;
                    }
                    if (is_int($value)) {
                        return (string) $value;
                    }
                }
            }
        }

        foreach (['code', 'error_code'] as $key) {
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
