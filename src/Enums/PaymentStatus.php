<?php

declare(strict_types=1);

namespace Gulf\Payments\Enums;

/**
 * The single, canonical payment status vocabulary for the whole package.
 *
 * Every driver-native status must map onto one of these cases, and the
 * PaymentStateMachine's transition table must enumerate every case here.
 *
 * NOTE: Succeeded, Disputed and PartiallyRefunded are intentionally
 * NON-terminal — refund and dispute edges leave them.
 */
enum PaymentStatus: string
{
    case Created = 'created';
    case RequiresAction = 'requires_action';       // 3DS / SCA / redirect pending
    case Processing = 'processing';                 // async confirmation in flight
    case Authorized = 'authorized';                 // funds held, not captured
    case RequiresCapture = 'requires_capture';      // manual-capture auth held
    case Succeeded = 'succeeded';                    // captured / paid — NON-terminal
    case PartiallyRefunded = 'partially_refunded';
    case Refunded = 'refunded';                      // terminal
    case Failed = 'failed';                          // terminal
    case Canceled = 'canceled';                      // terminal (void / expire)
    case Disputed = 'disputed';                      // chargeback opened
    case Expired = 'expired';                        // hosted session / abandoned 3DS

    /**
     * Terminal = no outgoing edges in the state machine.
     */
    public function isTerminal(): bool
    {
        return in_array($this, [
            self::Refunded,
            self::Failed,
            self::Canceled,
            self::Expired,
        ], true);
    }

    /**
     * A "money is safe / held" state — funds are authorized, captured, or
     * (partially) refunded but were successfully collected first.
     */
    public function isSuccessful(): bool
    {
        return in_array($this, [
            self::Succeeded,
            self::Authorized,
            self::RequiresCapture,
            self::PartiallyRefunded,
            self::Refunded,
        ], true);
    }
}
