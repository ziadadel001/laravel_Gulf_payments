<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

/**
 * Emitted when a verified webhook could not be matched to a ledger row (the
 * webhook-before-initiate race, SPEC §5.4). The ingress ACKs 202 and does NOT
 * consume the dedupe slot; the redelivery or ReconcilePendingPayments applies it
 * later.
 *
 * This operational signal lets an app observe how often the race fires (a spike
 * can indicate initiate() persisting the row too late). It carries no record —
 * by definition none was found — only the routing identity.
 */
final class WebhookUnmatched
{
    public function __construct(
        public readonly string $gateway,
        public readonly string $gatewayReference,
        public readonly string $eventId,
    ) {}
}
