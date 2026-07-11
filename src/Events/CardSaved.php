<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Contracts\PaymentRecord;

/**
 * Module event (customers/vault): a save_card flow row reached Succeeded and its
 * SetupIntent yielded a saved payment method. Dispatched via DB::afterCommit.
 *
 * Deliberately DISTINCT from PaymentSucceeded (and it does NOT extend
 * PaymentEvent) so a ->onSucceeded money-charge listener is never conflated with
 * a zero-amount card-vaulting: a save_card row is amount 0 and MUST NOT read as a
 * paid charge. It carries the ledger PaymentRecord (flow='save_card',
 * gateway_reference=seti_) whose savedPaymentMethod() is the harvested pm_.
 */
final readonly class CardSaved
{
    public function __construct(
        public PaymentRecord $payment,
    ) {}
}
