<?php

declare(strict_types=1);

namespace Gulf\Payments\Enums;

/**
 * The lifecycle status of a SINGLE gateway refund (Wave 1: refunds).
 *
 * The five cases map 1:1 onto Stripe's Refund.status vocabulary, so
 * RefundStatus::tryFrom($refund->status) is a lossless, null-tolerant mapper —
 * no bespoke match table is needed.
 *
 * countsAgainstCharge() is the linchpin of the ratified reversal ledger: a
 * refund that is pending, requires_action, or has succeeded is currently
 * REDUCING the charge's net captured amount (it counts against the charge);
 * one that has failed or been canceled does NOT. RefundSync::syncLifecycle
 * decrements payments.amount_refunded ONLY when a refund row transitions FROM a
 * countsAgainstCharge status TO failed/canceled — the double-gate that makes a
 * redelivered refund.failed (and a later charge.refund.updated(failed) for the
 * same failure) unable to double-decrement.
 */
enum RefundStatus: string
{
    case Pending = 'pending';
    case RequiresAction = 'requires_action';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Canceled = 'canceled';

    /**
     * Does a refund in this status currently reduce the charge's net captured
     * amount? True for pending / requires_action / succeeded; false for the
     * terminal-non-refunding failed / canceled.
     */
    public function countsAgainstCharge(): bool
    {
        return match ($this) {
            self::Pending, self::RequiresAction, self::Succeeded => true,
            self::Failed, self::Canceled => false,
        };
    }
}
