<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

/**
 * Domain event: PaymentAuthorized. Dispatched after commit by the PaymentTransitioner
 * (see PaymentEvent). Carries the PaymentRecord snapshot.
 */
final class PaymentAuthorized extends PaymentEvent {}
