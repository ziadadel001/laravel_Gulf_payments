<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Aps;

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;

/**
 * Maps APS's 2-digit operation-status vocabulary onto the package's canonical
 * PaymentStatus (design §4.7). Both inbound channels (the signed return feedback and
 * the signed notification) carry the SAME param family, so this is ONE table with a
 * SINGLE owner — and, like PayTabsStatusMapper / TapStatusMapper / PaymobStatusMapper,
 * it fails LOUD (UnmappedGatewayStatus) on anything it does not recognize rather than
 * guessing a terminal state.
 *
 * ── The state key: the 2-digit STATUS (response_code prefix WINS) ─────────────
 * APS's `response_code` is FIVE digits = `status`(2) + `message`(3), e.g. 14000 =
 * status 14 + message 000 (Success). State is keyed on that 2-digit prefix, falling
 * back to the `status` field only when `response_code` is absent/malformed. On
 * DISAGREEMENT the response_code prefix WINS — the ratified void-doc lesson
 * (RESEARCH §3.3/§7: a Void response was documented with status:"04" but
 * response_code:"08000"; 08 = Void is the truth).
 *
 * ── The authoritative 2-digit table (RESEARCH §7) ─────────────────────────────
 *   14 → Succeeded        (purchase success — confirmed)
 *   02 → RequiresCapture  (authorization held — the ratified "manual-capture auth held"
 *                          vocabulary, NOT Authorized; the Paymob/Tabby/PayTabs precedent)
 *   04 → Succeeded        (capture success)
 *   20 → Processing       (on hold / review — async resolution follows)
 *   06 → Refunded         (refund success — routed by the parser with amount=null, §0.5)
 *   08 → Canceled         (void success)
 *   03/05/07/09/15 → Failed  (the systematic even=success / odd=failure APS pairs:
 *                          03 auth-failed, 05 capture-failed, 07 refund-failed,
 *                          09 void-failed, 15 purchase-failed)
 *
 * Anything else — including `12` (Check Status success, which is the QUERY ENVELOPE's
 * own status, never a payment state; retrieve() disambiguates via the money fields and
 * projects transaction_status through this table) — is intentionally UNMAPPED →
 * UnmappedGatewayStatus (loud), routing it to the reconcile sweep rather than guessing
 * a terminal (the package's never-guess rule; the failure family is completed from the
 * official Response Codes page — design §4.7 Open Decision 3).
 *
 * On the FEEDBACK channel the parser intercepts `04` (capture confirmation) BEFORE this
 * mapper and returns null (§0.4 — a capture feedback carries this-capture's amount, not
 * the cumulative; only the synchronous capture()/CHECK_STATUS path can resolve
 * full-vs-partial). The `04 → Succeeded` arm here is therefore the full-capture default
 * used by retrieve()'s projection; retrieve overlays the partial-capture case itself.
 *
 * `response_message` and the 3-digit message part are DIAGNOSTIC ONLY — never parsed for
 * state (message code 008 = signature-mismatch is used by the ErrorMapper needle, §8).
 */
final class ApsStatusMapper
{
    /**
     * Map an APS feedback param set (return OR notification — the same shape) to a
     * PaymentStatus off its 2-digit status (response_code prefix, then the `status`
     * field). The single normalize owner (ApsWebhookParser) calls this on BOTH channels
     * (design §4.4, §4.7).
     *
     * @param  array<string, mixed>  $params  The APS feedback param set.
     * @param  array<string, mixed>  $ctx  Extra context for a loud failure.
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromFeedback(array $params, array $ctx = []): PaymentStatus
    {
        return $this->map($this->twoDigit($params), $ctx);
    }

    /**
     * The core 2-digit → PaymentStatus table. Public so the conformance kit's
     * native-status probe and retrieve()'s projection can drive it directly with an
     * already-extracted 2-digit status (e.g. CHECK_STATUS's `transaction_status`).
     * Unlisted status → LOUD (design §4.7).
     *
     * @param  array<string, mixed>  $ctx  Extra context for a loud failure.
     *
     * @throws UnmappedGatewayStatus
     */
    public function map(string $status2, array $ctx = []): PaymentStatus
    {
        return match ($status2) {
            '14', '04' => PaymentStatus::Succeeded,        // purchase / capture success
            '02' => PaymentStatus::RequiresCapture,         // auth held awaiting capture
            '20' => PaymentStatus::Processing,              // on hold / review
            '06' => PaymentStatus::Refunded,                // refund success (parser sets amount=null)
            '08' => PaymentStatus::Canceled,                // void success
            '03', '05', '07', '09', '15' => PaymentStatus::Failed, // the odd=failure APS pairs
            default => throw UnmappedGatewayStatus::for('aps', 'status='.$status2, $ctx),
        };
    }

    /**
     * The canonical 2-digit status: the first 2 chars of a 5-digit `response_code`,
     * falling back to the `status` field when response_code is absent/not-5-digits. The
     * response_code prefix WINS on disagreement (design §4.4 — the void-doc typo lesson).
     * Read manually so this mapper stays framework-free and unit-testable in isolation.
     *
     * @param  array<string, mixed>  $params
     */
    private function twoDigit(array $params): string
    {
        $responseCode = (string) ($params['response_code'] ?? '');

        if (preg_match('/^\d{5}$/', $responseCode) === 1) {
            return substr($responseCode, 0, 2);
        }

        return (string) ($params['status'] ?? '');
    }
}
