<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

/**
 * Domain event: PaymentRequiresAction. Dispatched after commit by the PaymentTransitioner
 * (see PaymentEvent). Carries the PaymentRecord snapshot.
 */
final class PaymentRequiresAction extends PaymentEvent {}
