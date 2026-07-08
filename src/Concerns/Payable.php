<?php

declare(strict_types=1);

namespace Gulf\Payments\Concerns;

use Gulf\Payments\Facades\Payments;
use Gulf\Payments\PendingPaymentBuilder;

/**
 * Write-side sugar over Facades\Payments for a subject model: each method
 * returns a PendingPaymentBuilder pre-attached to $this via ->for($this) and
 * NEVER executes it — the caller always finishes the chain with ->execute().
 *
 * Pulls in Concerns\HasPayments for the read side (payment()/payments()/
 * isPaid()/...). The write entrypoint is pay() (not payment()) so it does NOT
 * shadow HasPayments::payment(): ?Payment — the read accessor the read methods
 * rely on internally. Read with $order->payment(); write with
 * $order->pay()->charge(...)->execute().
 */
trait Payable
{
    use HasPayments;

    /**
     * A builder for the named flow (default config('payments.default'))
     * pre-attached to this subject. Reads well as
     * $order->pay()->charge(...)->execute().
     */
    public function pay(?string $flow = null): PendingPaymentBuilder
    {
        return Payments::flow($flow)->for($this);
    }

    /**
     * A book_pay_later-shaped (hold) builder pre-attached to this subject.
     */
    public function holdPayment(?string $flow = 'book_pay_later'): PendingPaymentBuilder
    {
        return $this->pay($flow);
    }

    /**
     * A deposit_balance-shaped builder pre-attached to this subject.
     */
    public function depositPayment(?string $flow = 'deposit_balance'): PendingPaymentBuilder
    {
        return $this->pay($flow);
    }
}
