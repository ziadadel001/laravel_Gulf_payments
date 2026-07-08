<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

/**
 * Domain event: PaymentFailed. Dispatched after commit by the PaymentTransitioner
 * (see PaymentEvent). Carries the PaymentRecord snapshot.
 */
final class PaymentFailed extends PaymentEvent {}
