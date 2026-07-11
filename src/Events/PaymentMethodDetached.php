<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentMethod;

/**
 * Module event (vault): a payment method was detached (removed from its
 * customer). Dispatched via DB::afterCommit from Services\VaultSync when a
 * detach op or a payment_method.detached webhook first removes the local vault
 * row — fired once (a converging site observing no row no-ops).
 *
 * Not a PaymentEvent: it carries the (removed) PaymentMethod snapshot.
 */
final readonly class PaymentMethodDetached
{
    public function __construct(
        public PaymentMethod $paymentMethod,
    ) {}
}
