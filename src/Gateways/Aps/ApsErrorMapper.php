<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Aps;

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Exceptions\PaymentException;

/**
 * Translates an APS error into the package's exception hierarchy, mirroring
 * PayTabsErrorMapper / TapErrorMapper / TabbyErrorMapper / PaymobErrorMapper
 * (design §8). APS ships no SDK and no exception types, so the input is the HTTP status
 * + decoded body. The transport seam (Concerns\SendsHttpRequests) already maps transport
 * failures / 5xx / 429 to a RETRYABLE GatewayUnavailableException, so map() is normally
 * only handed a real failure body — the 5xx/429 branch below is purely defensive.
 *
 * ── The 200-body reality (design §8) ──────────────────────────────────────────
 * APS signals MOST maintenance failures INSIDE an HTTP 200 with a failure
 * `response_code`, so the op methods route body-level failures here EXPLICITLY —
 * map(200, $body, $context). This mapper never guesses that a 200 is a failure on its
 * own; the caller decides that by inspecting the 2-digit status.
 *
 * ── Needles key off STRUCTURED codes, never human strings (design §8) ─────────
 * APS's `response_code` is 5 digits = status(2) + message(3). Classification keys off
 * those STRUCTURED parts, not the opaque `response_message`:
 *  - message code 008 (signature mismatch) → GatewayConfigurationException whose message
 *    pins the CROSSED-PHRASE diagnosis (the classic APS bug, §5.4) — the marquee case.
 *  - message code 001 (missing parameter) / other request-shape codes →
 *    GatewayConfigurationException (a malformed request, not a decline).
 *  - a maintenance BUSINESS rejection — the odd failure-status pairs 05/09/07/03/15 →
 *    PaymentDeclinedException with a decline code derived from the failing status
 *    (capture_unavailable / void_unavailable / refund_exceeds_remaining|refund_unavailable
 *    / declined). MUST NOT retry.
 *  - access/merchant credential rejections → GatewayConfigurationException whose message
 *    pins the access_code + merchant_identifier + test_mode(host) pairing.
 *  - anything else → GatewayConfigurationException.
 *
 * The response_code + response_message are preserved in the context bag (redact before
 * logging via Support\Redactor). `response_message` is opaque diagnostic text — used only
 * to REFINE an already-structurally-identified refund decline (exceeds vs unavailable) and
 * as a secondary credential-rejection hint, never to make a state decision.
 */
final class ApsErrorMapper
{
    /** APS 3-digit message code: signature mismatch (the crossed-phrase symptom, §5.4). */
    private const CODE_SIGNATURE_MISMATCH = '008';

    /** APS 3-digit message code: a required parameter was missing. */
    private const CODE_MISSING_PARAMETER = '001';

    /**
     * Map an APS failure to a package exception. Handed either a genuine non-2xx OR a
     * 200-body failure the op method detected (design §8).
     *
     * @param  array<string, mixed>  $body  The decoded APS response body.
     * @param  array<string, mixed>  $context  Extra caller context (e.g. fort_id, operation).
     */
    public function map(int $httpStatus, array $body, array $context = []): PaymentException
    {
        $responseCode = $this->responseCode($body);
        $status2 = $this->statusPrefix($responseCode, $body);
        $message3 = $this->messagePart($responseCode);
        $message = $this->message($body);
        $ctx = $this->context($httpStatus, $status2, $message3, $message, $responseCode, $context);

        // Defensive: transport normally pre-catches these (SendsHttpRequests).
        if ($httpStatus >= 500 || $httpStatus === 429) {
            return GatewayUnavailableException::for(
                'aps',
                $httpStatus === 429 ? 'rate_limited' : 'server_error',
                $ctx,
            );
        }

        // The crossed-phrase signature mismatch — the marquee diagnosis (§5.4, §8).
        if ($message3 === self::CODE_SIGNATURE_MISMATCH) {
            return new GatewayConfigurationException($this->crossedPhraseMessage($message), $ctx);
        }

        // A missing/invalid required parameter — a request-shape error, not a decline.
        if ($message3 === self::CODE_MISSING_PARAMETER) {
            return new GatewayConfigurationException($this->missingParameterMessage($message), $ctx);
        }

        // A recognized maintenance business rejection is a non-retryable decline.
        $declineCode = $this->classifyDecline($status2, $message);
        if ($declineCode !== null) {
            return $this->decline($message, $declineCode, $responseCode, $ctx);
        }

        // An access_code / merchant_identifier / wrong-host credential rejection.
        if ($this->indicatesCredentialRejection($message)) {
            return new GatewayConfigurationException($this->credentialMessage($message), $ctx);
        }

        // Anything else: a config/usage error (unknown id, malformed request, ...).
        return new GatewayConfigurationException(
            $message !== '' ? $message : 'Amazon Payment Services rejected the request.',
            $ctx,
        );
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    private function decline(string $message, string $declineCode, ?string $code, array $ctx): PaymentDeclinedException
    {
        return new PaymentDeclinedException(
            message: $message !== '' ? $message : 'Amazon Payment Services declined the payment operation.',
            declineCode: $declineCode,
            providerCode: $code,
            context: $ctx + ['business_rule' => $declineCode],
        );
    }

    /**
     * Classify a maintenance business rejection off its 2-digit failure status (the
     * systematic odd=failure APS pairs). Null when the status is not a recognized
     * business decline. The refund sub-code (exceeds vs unavailable) is refined by the
     * message needle — a diagnostic split WITHIN an already-structural refund decline.
     */
    private function classifyDecline(string $status2, string $message): ?string
    {
        return match ($status2) {
            '05' => 'capture_unavailable',   // capture failed
            '09' => 'void_unavailable',      // void failed
            '07' => $this->containsAny(strtolower($message), ['exceed', 'greater', 'more than', 'remaining', 'available amount'])
                ? 'refund_exceeds_remaining'
                : 'refund_unavailable',      // refund failed
            '03', '15' => 'declined',        // auth / purchase failed
            default => null,
        };
    }

    /**
     * The crossed-phrase diagnosis (design §5.4, §8): APS message code 008 on an OUTBOUND
     * call almost always means the request/response phrases are swapped or the dashboard
     * SHA Type does not match.
     */
    private function crossedPhraseMessage(string $message): string
    {
        $hint = 'APS rejected the signature (message code 008). Check the two-phrase pairing: your '
            .'SHA REQUEST phrase must sign everything you SEND and the SHA RESPONSE phrase must verify '
            .'everything APS sends BACK — crossing them is the classic APS bug — and confirm the dashboard '
            .'SHA Type (APS_SHA_TYPE) matches the Security Settings selection.';

        return $message !== '' ? $message.' — '.$hint : $hint;
    }

    private function missingParameterMessage(string $message): string
    {
        $hint = 'APS reported a missing/invalid required parameter (message code 001).';

        return $message !== '' ? $message.' — '.$hint : $hint;
    }

    /**
     * APS surfaces a credential/host mismatch as an "invalid access code / merchant
     * identifier / authentication" style message.
     */
    private function credentialMessage(string $message): string
    {
        $hint = 'APS rejected the credentials — the access_code, the merchant_identifier, and the '
            .'test_mode host pair (sbcheckout/sbpaymentservices vs checkout/paymentservices) must ALL '
            .'belong to the same account. NOT a customer decline; do not retry.';

        return $message !== '' ? $message.' — '.$hint : $hint;
    }

    private function indicatesCredentialRejection(string $message): bool
    {
        if ($message === '') {
            return false;
        }

        $m = strtolower($message);

        return str_contains($m, 'access code')
            || str_contains($m, 'merchant identifier')
            || str_contains($m, 'invalid merchant')
            || str_contains($m, 'authentication');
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
     * The raw 5-digit `response_code` string (or '' when absent/malformed).
     *
     * @param  array<string, mixed>  $body
     */
    private function responseCode(array $body): string
    {
        $code = $body['response_code'] ?? null;

        if (is_string($code)) {
            return $code;
        }

        if (is_int($code)) {
            return (string) $code;
        }

        return '';
    }

    /**
     * The 2-digit status prefix of a 5-digit response_code, falling back to the `status`
     * field (design §7 — response_code prefix wins on disagreement).
     *
     * @param  array<string, mixed>  $body
     */
    private function statusPrefix(string $responseCode, array $body): string
    {
        if (preg_match('/^\d{5}$/', $responseCode) === 1) {
            return substr($responseCode, 0, 2);
        }

        return (string) ($body['status'] ?? '');
    }

    /**
     * The 3-digit message part of a 5-digit response_code (or '' when not 5 digits).
     */
    private function messagePart(string $responseCode): string
    {
        return preg_match('/^\d{5}$/', $responseCode) === 1 ? substr($responseCode, 2) : '';
    }

    /**
     * The human-readable message: `response_message`, then a top-level `message`, then
     * the first string leaf. Diagnostic text only.
     *
     * @param  array<string, mixed>  $body
     */
    private function message(array $body): string
    {
        foreach (['response_message', 'message', 'error', 'detail'] as $key) {
            $value = $body[$key] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return $this->firstStringLeaf($body);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function context(int $status, string $status2, string $message3, string $message, string $responseCode, array $context): array
    {
        return $context + array_filter([
            'gateway' => 'aps',
            'http_status' => $status,
            'aps_status' => $status2,
            'aps_message_code' => $message3,
            'aps_response_code' => $responseCode,
            'aps_message' => $message,
        ], static fn ($v): bool => $v !== '');
    }

    /**
     * The first non-empty string anywhere in the body (one level deep), a last resort so
     * a malformed error still surfaces something human-readable.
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
