<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentMethod;

/**
 * Module event (vault): a payment method was vaulted for the first time.
 * Dispatched via DB::afterCommit from Services\VaultSync, the sole writer of
 * payment_methods — fired once on a genuine INSERT no matter which convergent
 * site (attach op, payment_method.attached webhook, or the enriched
 * recordSavedPaymentMethod save path) observed it first.
 *
 * Not a PaymentEvent: it carries the PaymentMethod, not a PaymentRecord.
 */
final readonly class PaymentMethodAttached
{
    public function __construct(
        public PaymentMethod $paymentMethod,
    ) {}
}
