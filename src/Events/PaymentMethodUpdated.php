<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentMethod;

/**
 * Module event (vault): an existing vaulted payment method was updated — its
 * card details enriched (closing the v1 vault-null limitation), its default
 * flag flipped, or a payment_method.automatically_updated webhook applied.
 * Dispatched via DB::afterCommit from Services\VaultSync.
 *
 * Not a PaymentEvent: it carries the PaymentMethod, not a PaymentRecord.
 */
final readonly class PaymentMethodUpdated
{
    public function __construct(
        public PaymentMethod $paymentMethod,
    ) {}
}
