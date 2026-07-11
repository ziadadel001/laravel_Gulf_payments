<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Models\PaymentCustomer;

/**
 * Module event (customers): a gateway customer row was soft-deleted. Dispatched
 * via DB::afterCommit from Services\CustomerSync when an API delete (LOCAL
 * soft-delete) or a customer.deleted webhook first trashes the row — fired once
 * (a redelivery / converging site observing an already-trashed row no-ops).
 *
 * Not a PaymentEvent: it carries the (soft-deleted) PaymentCustomer.
 */
final readonly class CustomerDeleted
{
    public function __construct(
        public PaymentCustomer $customer,
    ) {}
}
