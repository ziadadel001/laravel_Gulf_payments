<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\PayTabs;

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;

/**
 * Maps PayTabs' transaction status vocabulary onto the package's canonical
 * PaymentStatus (design §3.7). Both channels (the snake_case callback/query JSON
 * and, after retrieve-to-confirm, the return) share the SAME transaction-object
 * shape, so this is ONE case-folded table with a SINGLE owner — and, like
 * TapStatusMapper / TabbyStatusMapper / PaymobStatusMapper, it fails LOUD
 * (UnmappedGatewayStatus) on anything it does not recognize rather than guessing a
 * terminal state.
 *
 * ── The authoritative status enum (RESEARCH §7.2 — the CANONICAL set) ─────────
 * State is keyed on `payment_result.response_status` (never `response_code`, which
 * PayTabs documents as diagnostic-only). The authoritative letters are:
 *
 *   A → Authorised   H → Hold (anti-fraud review)   P → Pending (acquirer/refund)
 *   V → Voided       E → Error                       D → Declined      X → Expired
 *
 * `A` alone is POLYSEMOUS — it cannot distinguish a captured sale from a held
 * authorization from a voided/refunded child — so it is branched on the case-folded
 * `tran_type` (design §3.7):
 *
 *   A + sale / capture (default) → Succeeded        (money moved / captured)
 *   A + auth                     → RequiresCapture  (hold placed, awaiting capture)
 *   A + void / release           → Canceled         (released hold)
 *   A + refund                   → Refunded
 *   H / P                        → Processing        (async confirmation in flight)
 *   V                            → Canceled          (voided hold)
 *   E / D                        → Failed
 *   X                            → Expired           (20-min hosted-page TTL)
 *
 * The `A`+`auth` landing is PaymentStatus::RequiresCapture, NOT Authorized — the
 * ratified package vocabulary for "auth held awaiting explicit merchant capture"
 * (the Tabby/Tap/Paymob manual-capture precedent; the enum's own docblock calls
 * RequiresCapture the "manual-capture auth held" state).
 *
 * Any letter OUTSIDE this authoritative set (including a stray `C`) is
 * intentionally UNMAPPED → UnmappedGatewayStatus (loud), routing it to the
 * reconcile sweep to re-poll rather than guessing a terminal (the package's
 * never-guess rule). Everything is case-folded defensively — PayTabs echoes the
 * status as a single upper-case letter, but the mapper never relies on that.
 */
final class PayTabsStatusMapper
{
    /**
     * Map a transaction object (callback body OR /payment/query response — the same
     * snake_case shape) to a PaymentStatus off its authoritative
     * `payment_result.response_status` (with a top-level `response_status` fallback
     * for child transactions), branched on `tran_type`. The single normalize owner
     * (PayTabsWebhookParser) calls this on BOTH channels (design §3.7, §5.4).
     *
     * @param  array<string, mixed>  $tx  The PayTabs transaction object.
     * @param  array<string, mixed>  $context  Extra context for a loud failure.
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromTransaction(array $tx, array $context = []): PaymentStatus
    {
        return $this->map(
            $this->readResponseStatus($tx),
            (string) ($tx['tran_type'] ?? ''),
            $context,
        );
    }

    /**
     * The core (response_status × tran_type) → PaymentStatus table, both operands
     * case-folded. Public so the conformance kit's native-status probe can drive
     * the full branch matrix directly. Unlisted status → LOUD (design §3.7).
     *
     * @param  array<string, mixed>  $context  Extra context for a loud failure.
     *
     * @throws UnmappedGatewayStatus
     */
    public function map(string $responseStatus, string $tranType, array $context = []): PaymentStatus
    {
        $status = strtoupper(trim($responseStatus));
        $type = strtolower(trim($tranType));

        return match ($status) {
            'A' => match ($type) {
                'auth' => PaymentStatus::RequiresCapture, // hold placed, awaiting capture
                'void', 'release' => PaymentStatus::Canceled,
                'refund' => PaymentStatus::Refunded,
                default => PaymentStatus::Succeeded,       // sale / capture: money moved
            },
            'H', 'P' => PaymentStatus::Processing,  // anti-fraud hold / acquirer-pending
            'V' => PaymentStatus::Canceled,
            'E', 'D' => PaymentStatus::Failed,
            'X' => PaymentStatus::Expired,
            default => throw UnmappedGatewayStatus::for(
                'paytabs',
                'response_status='.$status,
                $context + ['tran_type' => $type],
            ),
        };
    }

    /**
     * Read the authoritative response status: `payment_result.response_status`
     * first (the mainline shape, RESEARCH §7.1), then a top-level `response_status`
     * fallback (some child transactions surface it at the root). Read manually so
     * this mapper stays framework-free and unit-testable in isolation.
     *
     * @param  array<string, mixed>  $tx
     */
    private function readResponseStatus(array $tx): string
    {
        $result = $tx['payment_result'] ?? null;
        if (is_array($result) && isset($result['response_status'])) {
            return (string) $result['response_status'];
        }

        return (string) ($tx['response_status'] ?? '');
    }
}
