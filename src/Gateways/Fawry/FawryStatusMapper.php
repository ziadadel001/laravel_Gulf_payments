<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Fawry;

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;

/**
 * Maps Fawry's `orderStatus` vocabulary onto the package's canonical PaymentStatus
 * (design §3.3). Fawry uses ONE status enum on both the Notification V2 webhook and the
 * Status V2 retrieve (same shape), so this is ONE case-folded table — and, like
 * ApsStatusMapper / TapStatusMapper / PaymobStatusMapper, it fails LOUD
 * (UnmappedGatewayStatus) on anything it does not recognize rather than guessing a
 * terminal state.
 *
 * ── The 7-status lifecycle table (design §3.3) ────────────────────────────────
 *   NEW / PENDING    → Processing          (async confirmation in flight — the long-lived
 *                                           PayAtFawry cash-reference dwell)
 *   PAID             → Succeeded           (+ amountCaptured = orderAmount, set by the parser)
 *   EXPIRED          → Expired             (reference lapsed / hosted session abandoned)
 *   CANCELED         → Canceled            (unpaid order / hold cancelled)
 *   FAILED           → Failed
 *   REFUNDED         → Refunded            (parser sets amountRefunded = null, §0.7)
 *   PARTIAL_REFUNDED → PartiallyRefunded   (parser sets amountRefunded = null, §0.7)
 *
 * ── Channel-aware on NEW / PENDING (the key subtlety, design §0.10, §3.3) ──────
 * The two confirmation channels treat NEW/PENDING DIFFERENTLY:
 *  - WEBHOOK channel — the order-creation notification (orderStatus NEW,
 *    paymentRefrenceNumber '') re-announces what the initiation row already holds, so the
 *    parser 200-IGNORES it (returns null) via isIgnorableStatus() BEFORE mapping — it
 *    never burns a dedupe slot on noise (the Tap INITIATED → null precedent).
 *  - RETRIEVE / reconcile channel — maps NEW/PENDING → Processing (never null;
 *    ReconcilePendingPayments reads $response->status() and skips nulls). This same-state
 *    apply is what keeps the multi-day pending row alive without ever abandoning it.
 *
 * So map() (and therefore fromRetrieve()) maps NEW/PENDING → Processing; the webhook
 * path's null-handling lives in isIgnorableStatus(), called by the parser before map()
 * (the Tap isIgnorableStatus split). Status comparison is case-insensitive (strtoupper
 * before the match) — `New` appears in the Status V2 doc, `NEW` in the notification table.
 */
final class FawryStatusMapper
{
    /**
     * The core `orderStatus` → PaymentStatus table (case-folded). Public so the
     * conformance kit's native-status probe and retrieve()'s projection can drive it
     * directly. NEW/PENDING → Processing here (the channel-agnostic core); the webhook
     * channel's 200-ignore is applied separately via isIgnorableStatus(). Unlisted status
     * → LOUD UnmappedGatewayStatus (design §3.3 — the package never-guess rule).
     *
     * @param  array<string, mixed>  $context  Extra context for a loud failure.
     *
     * @throws UnmappedGatewayStatus
     */
    public function map(string $orderStatus, array $context = []): PaymentStatus
    {
        $raw = $this->normalize($orderStatus);

        return match ($raw) {
            'NEW', 'PENDING' => PaymentStatus::Processing,
            'PAID' => PaymentStatus::Succeeded,
            'EXPIRED' => PaymentStatus::Expired,
            'CANCELED' => PaymentStatus::Canceled,
            'FAILED' => PaymentStatus::Failed,
            'REFUNDED' => PaymentStatus::Refunded,
            'PARTIAL_REFUNDED' => PaymentStatus::PartiallyRefunded,
            default => throw UnmappedGatewayStatus::for('fawry', 'orderStatus='.$raw, $context),
        };
    }

    /**
     * Map an `orderStatus` reported by the Status V2 retrieve / reconcile channel — where
     * NEW/PENDING resolve to Processing (never null), keeping the §0.1d reconcile cycle
     * alive. Delegates to map(); the retrieve channel never ignores NEW/PENDING.
     *
     * @param  array<string, mixed>  $context  Extra context for a loud failure.
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromRetrieve(string $orderStatus, array $context = []): PaymentStatus
    {
        return $this->map($orderStatus, $context);
    }

    /**
     * Whether this `orderStatus` is the ignorable NEW/PENDING transition — the states the
     * webhook parser 200-ignores (returns null for) instead of mapping and burning a
     * dedupe slot on noise (design §0.10, §3.3). Case-folded here so the case-fold
     * discipline lives in ONE place; the parser calls this before map() on the webhook
     * path only (the Tap isIgnorableStatus split).
     */
    public function isIgnorableStatus(string $orderStatus): bool
    {
        return in_array($this->normalize($orderStatus), ['NEW', 'PENDING'], true);
    }

    /**
     * The UPPERCASE, trimmed `orderStatus` string — the single case-fold point.
     */
    private function normalize(string $orderStatus): string
    {
        return strtoupper(trim($orderStatus));
    }
}
