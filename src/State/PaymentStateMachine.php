<?php

declare(strict_types=1);

namespace Gulf\Payments\State;

use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;

/**
 * The single authority on legal status transitions (SPEC §5.1).
 *
 * The ALLOWED table below is reproduced verbatim from the constitution and
 * covers EVERY PaymentStatus case — no driver-mapped status can be unhandled.
 * Terminal states (refunded, failed, canceled, expired) have no outgoing edges.
 *
 * This class is a pure decision oracle: it never mutates a record. The
 * PaymentTransitioner is the only writer of status + ledger and consults this
 * to decide whether a transition may proceed and (for refunds) which of
 * PartiallyRefunded / Refunded the amount ledger implies.
 */
final class PaymentStateMachine
{
    /**
     * from => list of allowed to-states. Same-state is always permitted
     * (idempotent replay) and is therefore omitted from the lists.
     *
     * v2.0.0 Wave 1 — RATIFIED MAJOR: the three REFUND-REVERSAL edges make
     * `refunded` recoverable and let a `partially_refunded` row climb back to
     * `succeeded` when a previously-counted refund FAILS or is CANCELED:
     *   - partially_refunded -> succeeded  (the last remaining refund reversed)
     *   - refunded           -> partially_refunded  (one of several refunds reversed)
     *   - refunded           -> succeeded  (the sole/full refund reversed)
     * These edges are traversed ONLY by PaymentTransitioner::applyRefundReversal
     * (driven by RefundSync's double-gated recompute); no driver-mapped status
     * ever reaches them, because driver refund statuses only ever move the
     * amount_refunded ledger UP. This flips `refunded` from terminal in the
     * transition oracle (PaymentStateMachine::isTerminal) — see the amended
     * StateMachineTest and the CHANGELOG BREAKING note.
     *
     * @var array<string, list<string>>
     */
    private const ALLOWED = [
        'created' => ['requires_action', 'processing', 'authorized', 'requires_capture', 'succeeded', 'failed', 'canceled', 'expired'],
        'requires_action' => ['processing', 'authorized', 'requires_capture', 'succeeded', 'failed', 'canceled', 'expired'],
        'processing' => ['succeeded', 'authorized', 'requires_capture', 'failed', 'canceled', 'expired'],
        'authorized' => ['requires_capture', 'succeeded', 'canceled', 'failed'],
        'requires_capture' => ['succeeded', 'canceled', 'failed'],
        'succeeded' => ['partially_refunded', 'refunded', 'disputed'],
        'partially_refunded' => ['partially_refunded', 'refunded', 'disputed', 'succeeded'],
        'refunded' => ['partially_refunded', 'succeeded'],
        'disputed' => ['succeeded', 'partially_refunded', 'refunded', 'failed'],
        // terminal (no outgoing): failed, canceled, expired
    ];

    /**
     * May the payment move from $from to $to? Same-state is always true.
     */
    public function canTransition(PaymentStatus $from, PaymentStatus $to): bool
    {
        if ($from === $to) {
            return true;
        }

        return in_array($to->value, self::ALLOWED[$from->value] ?? [], true);
    }

    /**
     * Is $status terminal (no outgoing edges)?
     */
    public function isTerminal(PaymentStatus $status): bool
    {
        return $this->allowedFrom($status) === [];
    }

    /**
     * The set of legal next states from $status (excluding same-state).
     *
     * @return list<PaymentStatus>
     */
    public function allowedFrom(PaymentStatus $status): array
    {
        return array_map(
            static fn (string $value): PaymentStatus => PaymentStatus::from($value),
            self::ALLOWED[$status->value] ?? [],
        );
    }

    /**
     * The monotonic out-of-order guard. Returns false when $occurredAt predates
     * the record's last applied event timestamp, so a late/duplicate webhook is
     * dropped as a no-op (the ingress still ACKs 2xx — no retry storm).
     */
    public function isStale(PaymentRecord $record, ?\DateTimeInterface $occurredAt): bool
    {
        if ($occurredAt === null) {
            return false;
        }

        $last = $record->lastEventAt();

        if ($last === null) {
            return false;
        }

        return $occurredAt->getTimestamp() < $last->getTimestamp();
    }

    /**
     * Resolve the terminal-refund vs partial-refund status from the AMOUNT
     * LEDGER, not the status alone (SPEC §5.1). A cumulative refund equal to or
     * exceeding the captured total is a full Refunded; any positive-but-smaller
     * refund is PartiallyRefunded.
     */
    public function refundStatusFor(Money $captured, Money $refunded): PaymentStatus
    {
        if ($refunded->isZero()) {
            // Nothing refunded yet — the caller should not have asked, but be safe.
            return PaymentStatus::Succeeded;
        }

        // A zero captured total cannot be partially refunded meaningfully; treat
        // any refund against it as full.
        if ($captured->isZero()) {
            return PaymentStatus::Refunded;
        }

        $remaining = $captured->minus($refunded);

        return $remaining->minorUnits() <= 0
            ? PaymentStatus::Refunded
            : PaymentStatus::PartiallyRefunded;
    }
}
