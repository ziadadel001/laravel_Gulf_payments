<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentCustomer;

/**
 * Module event (customers): an existing gateway customer row was updated.
 * Dispatched via DB::afterCommit from Services\CustomerSync when a converging
 * API update or customer.updated webhook writes an already-present row.
 *
 * Not a PaymentEvent: it carries the PaymentCustomer, not a PaymentRecord.
 */
final readonly class CustomerUpdated
{
    public function __construct(
        public PaymentCustomer $customer,
    ) {}
}
