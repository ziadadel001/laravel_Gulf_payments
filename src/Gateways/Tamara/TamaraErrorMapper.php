<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tamara;

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Exceptions\PaymentException;

/**
 * Translates a NON-2xx Tamara API response into the package's exception
 * hierarchy, mirroring TabbyErrorMapper / PaymobErrorMapper / MyFatoorahErrorMapper
 * (DESIGN §10). Tamara ships no SDK and no exception types, so the input is the
 * HTTP status + decoded body (+ an optional caller `operation` hint). The transport
 * seam (Concerns\SendsHttpRequests) already maps transport failures / 5xx / 429 to
 * a RETRYABLE GatewayUnavailableException, so this mapper is only ever handed a
 * genuine non-2xx the driver must interpret — a Tamara ORDER-STATE conflict
 * (non-retryable decline) vs a config/usage error. It NEVER guesses a decline.
 *
 * ── Critical scope boundary ──────────────────────────────────────────────────
 * Customer eligibility/KYC decline is NEVER a sync error and NEVER reaches this
 * mapper: it surfaces asynchronously as order status `declined` (webhook/GET) and
 * flows to a clean `Failed` through TamaraStatusMapper (DESIGN §10 / RESEARCH §2).
 * The mapper only ever sees a genuine non-2xx from an order/payment call.
 *
 * ── Mapping (status-code-first, operation + message-needle secondary) ─────────
 * The driver passes `context['operation']` (checkout/authorise/capture/void/
 * refund) so a same-status conflict resolves to the RIGHT non-retryable decline
 * with minimal message-needle blast radius; the needles are the fallback when no
 * operation is supplied:
 *  - 5xx / 429 (defensive; pre-caught)               → GatewayUnavailableException
 *  - 401 / 403 (bad API token / wrong host pairing)  → GatewayConfigurationException
 *  - CANCEL while still `approved` (void before authorise; Tamara 409 "cannot
 *    cancel orders in approved state")               → PaymentDeclinedException
 *    (declineCode `cancel_not_authorised`, MUST NOT retry — authorise first, §7.3)
 *  - AUTHORISE on a non-authorisable order (already authorised / advanced past
 *    `approved`)                                      → PaymentDeclinedException
 *    (declineCode `order_not_authorisable`, MUST NOT retry — the reactor treats
 *    this decline-class as BENIGN-FINAL, §3.2)
 *  - CAPTURE before authorise (capture at `approved`) → PaymentDeclinedException
 *    (declineCode `capture_not_authorised`, §7.2)
 *  - REFUND before capture (post-capture-only)        → PaymentDeclinedException
 *    (declineCode `refund_not_captured`, the Tabby `refund_not_closed` analogue, §7.4)
 *  - 400 Unsupported Country/Currency (mostly pre-empted by the currencies
 *    fast-fail) and any other 4xx                     → GatewayConfigurationException
 *
 * The decoded body's message + Tamara code are preserved in the context bag
 * (redact before logging via Support\Redactor).
 */
final class TamaraErrorMapper
{
    /**
     * @param  array<string, mixed>  $body  The decoded JSON error body.
     * @param  array<string, mixed>  $context  Extra caller context; `operation` (one of
     *                                         checkout/authorise/capture/void/refund) disambiguates
     *                                         a same-status order-state conflict.
     */
    public function map(int $status, array $body, array $context = []): PaymentException
    {
        $message = $this->message($body);
        $code = $this->code($body);
        $operation = strtolower((string) ($context['operation'] ?? ''));

        $ctx = $context + array_filter([
            'gateway' => 'tamara',
            'http_status' => $status,
            'tamara_message' => $message,
            'tamara_code' => $code,
        ], static fn ($v): bool => $v !== null && $v !== '');

        // Defensive: transport normally pre-catches these (SendsHttpRequests).
        if ($status >= 500 || $status === 429) {
            return GatewayUnavailableException::for(
                'tamara',
                $status === 429 ? 'rate_limited' : 'server_error',
                $ctx,
            );
        }

        // Auth/permission — a bad API token or a token used against the wrong
        // (sandbox vs production) host.
        if ($status === 401 || $status === 403) {
            return new GatewayConfigurationException(
                $message !== ''
                    ? $message
                    : 'Tamara rejected the API token — check the token and the sandbox-vs-production host pairing (api-sandbox.tamara.co vs api.tamara.co).',
                $ctx,
            );
        }

        // From here down every branch is a genuine 4xx (5xx/429/401/403 handled).

        // (1) CANCEL while still `approved` — void() before the order is
        // authorised (§7.3). Tamara 409s ("Cannot cancel orders in approved
        // state"). The order is NOT dead: authorise first (or let the
        // auto-authorise reactor land it), then void. Non-retryable as-is.
        if ($this->isCancelInApproved($status, $operation, $message)) {
            return new PaymentDeclinedException(
                message: $message !== ''
                    ? $message
                    : 'Tamara rejected the cancel: the order is still in "approved" state — authorise it first (or wait for the auto-authorise reactor), then void.',
                declineCode: 'cancel_not_authorised',
                providerCode: $code,
                context: $ctx + ['business_rule' => 'cancel_not_authorised'],
            );
        }

        // (2) AUTHORISE on a non-authorisable order — already authorised or
        // advanced past `approved` (§3.2). The reactor treats this decline-class
        // as BENIGN-FINAL (report + no retry): the order moved on some other way.
        if ($this->isNotAuthorisable($operation, $message)) {
            return new PaymentDeclinedException(
                message: $message !== ''
                    ? $message
                    : 'Tamara rejected the authorise: the order is no longer in an authorisable ("approved") state.',
                declineCode: 'order_not_authorisable',
                providerCode: $code,
                context: $ctx + ['business_rule' => 'order_not_authorisable'],
            );
        }

        // (3) CAPTURE before authorise — capture attempted at `approved` (§7.2).
        // The state machine doesn't pre-block processing→succeeded, so Tamara is
        // the gate; surface a specific non-retryable decline.
        if ($this->isCaptureNotAuthorised($status, $operation, $message)) {
            return new PaymentDeclinedException(
                message: $message !== ''
                    ? $message
                    : 'Tamara rejected the capture: the order is not authorised yet.',
                declineCode: 'capture_not_authorised',
                providerCode: $code,
                context: $ctx + ['business_rule' => 'capture_not_authorised'],
            );
        }

        // (4) REFUND before capture — post-capture-only (§7.4), the Tabby
        // `refund_not_closed` analogue. Double-gated (machine + gateway).
        if ($this->isRefundNotCaptured($operation, $message)) {
            return new PaymentDeclinedException(
                message: $message !== ''
                    ? $message
                    : 'Tamara rejected the refund: the order has not been captured yet.',
                declineCode: 'refund_not_captured',
                providerCode: $code,
                context: $ctx + ['business_rule' => 'refund_not_captured'],
            );
        }

        // (5) 400 Unsupported Country/Currency (mostly pre-empted by the
        // currencies fast-fail) and any other 4xx (malformed body, unknown order
        // id, ...) — a config/usage error.
        return new GatewayConfigurationException(
            $message !== '' ? $message : 'Tamara rejected the request.',
            $ctx,
        );
    }

    /**
     * CANCEL (void) attempted while the order is still `approved`. When the caller
     * names the operation the hint is AUTHORITATIVE (status-first: a 409 on cancel
     * is ALWAYS the approved-state conflict); the message needle only runs as a
     * fallback when NO operation hint is supplied — so an explicit `capture` /
     * `refund` / `authorise` call is never hijacked by a cancel needle.
     */
    private function isCancelInApproved(int $status, string $operation, string $message): bool
    {
        if ($operation === 'cancel' || $operation === 'void') {
            return $status === 409 || $this->mentionsCancelInApproved($message);
        }

        return $operation === '' && $this->mentionsCancelInApproved($message);
    }

    /**
     * AUTHORISE attempted on an order no longer in `approved`. The authorise
     * endpoint takes no body, so ANY residual 4xx on it (401/403/5xx already
     * handled) is a state conflict — non-retryable and benign. The message needle
     * only runs as a fallback when NO operation hint is supplied.
     */
    private function isNotAuthorisable(string $operation, string $message): bool
    {
        if ($operation === 'authorise' || $operation === 'authorize') {
            return true;
        }

        return $operation === '' && $this->mentionsNotAuthorisable($message);
    }

    /**
     * CAPTURE attempted before authorise. Scoped to the capture operation — its
     * state/authorise needles are too broad to run operation-less; a 409 on
     * capture is treated as the state conflict directly.
     */
    private function isCaptureNotAuthorised(int $status, string $operation, string $message): bool
    {
        if ($operation !== 'capture') {
            return false;
        }

        return $status === 409 || $this->mentionsCaptureNotAuthorised($message);
    }

    /**
     * REFUND attempted before the order is captured. Fires for the refund
     * operation and, as a fallback, when no operation hint is supplied (the
     * not-captured needle is specific enough to run operation-less, §7.4).
     */
    private function isRefundNotCaptured(string $operation, string $message): bool
    {
        if ($operation !== 'refund' && $operation !== '') {
            return false;
        }

        return $this->mentionsRefundNotCaptured($message);
    }

    private function mentionsCancelInApproved(string $message): bool
    {
        if ($message === '') {
            return false;
        }

        $m = strtolower($message);

        // Tamara: "Cannot cancel orders in approved state".
        if (str_contains($m, 'cannot cancel')) {
            return true;
        }

        return str_contains($m, 'cancel') && str_contains($m, 'approved');
    }

    private function mentionsNotAuthorisable(string $message): bool
    {
        if ($message === '') {
            return false;
        }

        $m = strtolower($message);

        if (str_contains($m, 'already authoris') || str_contains($m, 'already authoriz')) {
            return true;
        }

        if (str_contains($m, 'not authorisable') || str_contains($m, 'not authorizable')) {
            return true;
        }

        // A generic authorise-state conflict phrasing.
        return (str_contains($m, 'authoris') || str_contains($m, 'authoriz'))
            && (str_contains($m, 'cannot') || str_contains($m, 'not in') || str_contains($m, 'already'));
    }

    private function mentionsCaptureNotAuthorised(string $message): bool
    {
        if ($message === '') {
            return false;
        }

        $m = strtolower($message);

        // Capture attempted before authorise: the order isn't in the authorised
        // state (Tamara's phrasing varies).
        return str_contains($m, 'authoris')
            || str_contains($m, 'authoriz')
            || str_contains($m, 'not in')
            || str_contains($m, 'approved')
            || str_contains($m, 'state');
    }

    private function mentionsRefundNotCaptured(string $message): bool
    {
        if ($message === '') {
            return false;
        }

        $m = strtolower($message);

        foreach ([
            'not captured',
            'not been captured',
            'must be captured',
            'before capture',
            'post-capture',
            'post capture',
        ] as $needle) {
            if (str_contains($m, $needle)) {
                return true;
            }
        }

        // Belt-and-suspenders: a refund message naming the capture precondition.
        return str_contains($m, 'captur')
            && (str_contains($m, 'not') || str_contains($m, 'before') || str_contains($m, 'require'));
    }

    /**
     * Extraction order (DESIGN §10): `message`, then `error`, then `detail`, then
     * the first non-empty string leaf.
     *
     * @param  array<string, mixed>  $body
     */
    private function message(array $body): string
    {
        foreach (['message', 'error', 'detail', 'error_description'] as $key) {
            $value = $body[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return $this->firstStringLeaf($body);
    }

    /**
     * Tamara's machine-readable error discriminator, when present, preserved as
     * the providerCode + in the context bag.
     *
     * @param  array<string, mixed>  $body
     */
    private function code(array $body): ?string
    {
        foreach (['error_code', 'errorCode', 'code'] as $key) {
            $value = $body[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
            if (is_int($value)) {
                return (string) $value;
            }
        }

        // Tamara validation errors sometimes carry an `errors[0].error_code`.
        $errors = $body['errors'] ?? null;
        if (is_array($errors) && isset($errors[0]) && is_array($errors[0])) {
            $leaf = $errors[0]['error_code'] ?? ($errors[0]['code'] ?? null);
            if (is_string($leaf) && $leaf !== '') {
                return $leaf;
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
