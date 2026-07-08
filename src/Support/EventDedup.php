<?php

declare(strict_types=1);

namespace Gulf\Payments\Support;

/**
 * Derives a deterministic dedupe key for a logical gateway event.
 *
 * When a gateway lacks a native, stable event id (Capability::NativeEventDedup
 * is false), the ingress can synthesize one from the tuple that uniquely
 * identifies the logical transition — gateway, reference, target status and the
 * gateway's own occurred-at timestamp — so redeliveries collapse to the same key.
 *
 * The key is a hex sha256 of "{gateway}|{reference}|{status}|{iso8601}". It is a
 * pure function of its inputs: identical inputs always yield the same key, and any
 * differing field yields a different key.
 */
final class EventDedup
{
    public function key(
        string $gateway,
        string $reference,
        string $status,
        \DateTimeInterface $occurredAt,
    ): string {
        return hash(
            'sha256',
            $gateway.'|'.$reference.'|'.$status.'|'.$occurredAt->format(\DateTimeInterface::ATOM),
        );
    }
}
