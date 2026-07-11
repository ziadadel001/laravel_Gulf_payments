<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentCustomer;

/**
 * Module event (customers): a gateway customer row was recorded for the first
 * time. Dispatched via DB::afterCommit from Services\CustomerSync, the sole
 * writer of payment_customers — fired once on a genuine INSERT no matter which
 * convergent site (API create or a customer.created webhook) observed it first.
 *
 * Not a PaymentEvent: it carries the PaymentCustomer, not a PaymentRecord.
 */
final readonly class CustomerCreated
{
    public function __construct(
        public PaymentCustomer $customer,
    ) {}
}
