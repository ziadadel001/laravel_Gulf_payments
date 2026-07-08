<?php

declare(strict_types=1);

use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Events\PaymentCaptured;
use Gulf\Payments\Events\PaymentEvent;
use Gulf\Payments\Listeners\ScopedPaymentListener;
use Gulf\Payments\Models\Payment;

/*
 * WAVE3_BRIEF item E: ScopedPaymentListener — the durable answer to the
 * builder's process-local on*() sugar. A plain mutable recorder object (not a
 * by-reference constructor param, which PHP's constructor-promotion syntax
 * disallows) captures what handlePayment() saw.
 */

final class ScopedListenerRecorder
{
    /** @var list<string> */
    public array $handledUuids = [];

    public bool $called = false;
}

it('handles every matching event when unscoped', function (): void {
    $recorder = new ScopedListenerRecorder;

    $listener = new class($recorder) extends ScopedPaymentListener
    {
        public function __construct(private ScopedListenerRecorder $recorder) {}

        protected function handlePayment(PaymentRecord $payment, PaymentEvent $event): void
        {
            $this->recorder->handledUuids[] = $payment->uuid();
        }
    };

    $payment = Payment::factory()->succeeded()->create();

    $listener->handle(new PaymentCaptured($payment));

    expect($recorder->handledUuids)->toBe([$payment->uuid()]);
});

it('ignores a non-PaymentEvent defensively', function (): void {
    $recorder = new ScopedListenerRecorder;

    $listener = new class($recorder) extends ScopedPaymentListener
    {
        public function __construct(private ScopedListenerRecorder $recorder) {}

        protected function handlePayment(PaymentRecord $payment, PaymentEvent $event): void
        {
            $this->recorder->called = true;
        }
    };

    $listener->handle(new stdClass);

    expect($recorder->called)->toBeFalse();
});

it('scopes handling to a single uuid via the uuid() override', function (): void {
    $recorder = new ScopedListenerRecorder;

    $payment = Payment::factory()->succeeded()->create();
    $other = Payment::factory()->succeeded()->create();

    $listener = new class($recorder, $payment->uuid()) extends ScopedPaymentListener
    {
        public function __construct(private ScopedListenerRecorder $recorder, private string $scopedUuid) {}

        protected function uuid(): ?string
        {
            return $this->scopedUuid;
        }

        protected function handlePayment(PaymentRecord $payment, PaymentEvent $event): void
        {
            $this->recorder->handledUuids[] = $payment->uuid();
        }
    };

    $listener->handle(new PaymentCaptured($other));
    $listener->handle(new PaymentCaptured($payment));

    expect($recorder->handledUuids)->toBe([$payment->uuid()]);
});

it('scopes handling to a single flow via the flow() override', function (): void {
    $recorder = new ScopedListenerRecorder;

    $matching = Payment::factory()->succeeded()->create(['flow' => 'book_pay_later']);
    $other = Payment::factory()->succeeded()->create(['flow' => 'pay_now']);

    $listener = new class($recorder) extends ScopedPaymentListener
    {
        public function __construct(private ScopedListenerRecorder $recorder) {}

        protected function flow(): ?string
        {
            return 'book_pay_later';
        }

        protected function handlePayment(PaymentRecord $payment, PaymentEvent $event): void
        {
            $this->recorder->handledUuids[] = $payment->uuid();
        }
    };

    $listener->handle(new PaymentCaptured($other));
    $listener->handle(new PaymentCaptured($matching));

    expect($recorder->handledUuids)->toBe([$matching->uuid()]);
});
