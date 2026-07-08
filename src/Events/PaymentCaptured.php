<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

/**
 * Domain event: PaymentCaptured. Dispatched after commit by the PaymentTransitioner
 * (see PaymentEvent). Carries the PaymentRecord snapshot.
 */
final class PaymentCaptured extends PaymentEvent {}
