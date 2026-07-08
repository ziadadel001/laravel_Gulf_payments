<?php

declare(strict_types=1);

namespace Gulf\Payments\Listeners;

use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Events\PaymentEvent;

/**
 * The DURABLE answer to the builder's process-local ->onCapture()/->onExpiry()
 * sugar (WAVE3_BRIEF item E). Those closures are request-scoped by design —
 * they never survive past the current process, so a queue worker, a
 * webhook-driven transition in a LATER request, or an Octane-recycled worker
 * will simply never invoke them. A real, registered EventServiceProvider
 * listener is the only honest way to react to a payment event durably; this
 * abstract base removes the uuid/flow-scoping boilerplate that pattern still
 * needs.
 *
 * Extend it and implement handlePayment():
 *
 *   final class SendReceipt extends ScopedPaymentListener
 *   {
 *       protected function handlePayment(PaymentRecord $payment, PaymentEvent $event): void
 *       {
 *           Mail::to(...)->send(new ReceiptMail($payment));
 *       }
 *   }
 *
 * Register it on the matching event in your EventServiceProvider exactly like
 * any other listener — this base class adds NO magic discovery:
 *
 *   protected $listen = [
 *       \Gulf\Payments\Events\PaymentCaptured::class => [SendReceipt::class],
 *   ];
 *
 * Override uuid()/flow() to scope handling to one payment or one flow; both
 * default to null (unscoped — handle every event of the class it is
 * registered against).
 */
abstract class ScopedPaymentListener
{
    /**
     * Laravel's event dispatcher calls this. Filters by uuid()/flow() before
     * delegating to handlePayment(); a non-PaymentEvent (should not happen
     * when registered correctly) is ignored defensively rather than fatal.
     */
    public function handle(object $event): void
    {
        if (! $event instanceof PaymentEvent) {
            return;
        }

        if (! $this->shouldHandle($event)) {
            return;
        }

        $this->handlePayment($event->payment, $event);
    }

    /**
     * Restrict handling to a single payment's uuid. Null (default) = every
     * payment.
     */
    protected function uuid(): ?string
    {
        return null;
    }

    /**
     * Restrict handling to payments created under a single flow name. Null
     * (default) = every flow.
     */
    protected function flow(): ?string
    {
        return null;
    }

    /**
     * The actual side effect. Receives the PaymentRecord snapshot and the
     * full event (for access to event-specific data on a subclassed event).
     */
    abstract protected function handlePayment(PaymentRecord $payment, PaymentEvent $event): void;

    private function shouldHandle(PaymentEvent $event): bool
    {
        $uuid = $this->uuid();

        if ($uuid !== null && $event->payment->uuid() !== $uuid) {
            return false;
        }

        $flow = $this->flow();

        if ($flow !== null && $event->payment->flow() !== $flow) {
            return false;
        }

        return true;
    }
}
