<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Contracts\PaymentRecord;

/**
 * Emitted when the PaymentTransitioner DROPS an incoming transition without
 * advancing the record — either because the event is stale (older than the last
 * applied event, the monotonic guard) or because the requested transition is
 * illegal under the state machine.
 *
 * This is an OPERATIONAL/observability signal, not a lifecycle event: it lets an
 * app alert on unexpected drop rates. It still carries the record snapshot so a
 * listener can inspect the affected payment. $reason is 'stale' or 'illegal'.
 */
final class PaymentTransitionRejected extends PaymentEvent
{
    public function __construct(
        PaymentRecord $payment,
        public readonly string $reason,
    ) {
        parent::__construct($payment);
    }
}
