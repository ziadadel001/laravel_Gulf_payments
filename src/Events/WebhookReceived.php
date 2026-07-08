<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Data\NormalizedEvent;

/**
 * Sync, audit-only event fired by the webhook ingress (M4) the moment a payload
 * is verified and normalized — BEFORE any state transition. Unlike the domain
 * PaymentEvents it is NOT dispatched after commit and does not carry a
 * PaymentRecord; it exists so apps can log/observe raw ingress.
 *
 * Authored in M1 for a complete Events surface; the M4 WebhookController emits it.
 */
final class WebhookReceived
{
    public function __construct(
        public readonly string $gateway,
        public readonly NormalizedEvent $event,
    ) {}
}
