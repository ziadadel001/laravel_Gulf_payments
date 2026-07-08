<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

use Gulf\Payments\Enums\PaymentStatus;

/**
 * A gateway webhook normalized into the package's canonical vocabulary.
 *
 * The state machine uses $occurredAt (the gateway's own timestamp) as the
 * monotonic guard against out-of-order delivery, and $eventId as the dedupe
 * key. $gatewayReference is normalized to the primary reference the ledger
 * keys on (e.g. a Stripe "pi_..." even when the event body was a charge).
 *
 * CONTRACT: $eventId MUST be deterministic and unique-per-logical-event — the
 * same logical event redelivered must carry the SAME id (so the dedupe unique
 * index collapses it), and two distinct logical events must carry DIFFERENT ids.
 * A gateway with a native stable event id (Capability::NativeEventDedup) should
 * pass it through verbatim; one without should synthesize a deterministic id
 * (see Support\EventDedup). This signature is frozen — the constraint is a
 * documentation-only guarantee, not a new parameter.
 */
final readonly class NormalizedEvent
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $eventId,
        public string $type,
        public string $gatewayReference,
        public PaymentStatus $status,
        public \DateTimeInterface $occurredAt,
        public ?Money $amountAuthorized = null,
        public ?Money $amountCaptured = null,
        public ?Money $amountRefunded = null,
        public array $raw = [],
    ) {}
}
