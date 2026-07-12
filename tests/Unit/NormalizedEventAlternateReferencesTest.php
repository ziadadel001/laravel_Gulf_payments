<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;

/**
 * v2.2.0 (Paymob) — the frozen-signature ADDENDUM: NormalizedEvent grew a
 * trailing, default-[] $alternateReferences. Every existing construction (which
 * omits the tail) stays behaviour-identical; a re-keying gateway (Paymob) fills it
 * with the extra correlation keys the ingress may match a row by (order id,
 * merchant_order_id).
 */
it('defaults alternateReferences to [] when the trailing param is omitted (byte-identical for existing drivers)', function (): void {
    $event = new NormalizedEvent(
        eventId: 'evt_1',
        type: 'payment_intent.succeeded',
        gatewayReference: 'pi_1',
        status: PaymentStatus::Succeeded,
        occurredAt: new DateTimeImmutable('@1700000000'),
    );

    expect($event->alternateReferences)->toBe([]);
});

it('carries the extra correlation keys when the trailing param is supplied', function (): void {
    $event = new NormalizedEvent(
        eventId: 'evt_2',
        type: 'transaction.processed',
        gatewayReference: '192036465',        // txn id (canonical)
        status: PaymentStatus::Succeeded,
        occurredAt: new DateTimeImmutable('@1700000000'),
        alternateReferences: ['265715202', 'ORD-2025-1'], // order id + merchant_order_id
    );

    expect($event->alternateReferences)->toBe(['265715202', 'ORD-2025-1']);
});

it('leaves alternateReferences independent of the also-trailing connectedAccountId', function (): void {
    // Both trailing addenda coexist: supplying connectedAccountId must not disturb
    // the alternateReferences default, and vice versa.
    $connectOnly = new NormalizedEvent(
        eventId: 'evt_3',
        type: 'account.updated',
        gatewayReference: 'acct_3',
        status: PaymentStatus::Processing,
        occurredAt: new DateTimeImmutable('@1700000000'),
        connectedAccountId: 'acct_3',
    );

    expect($connectOnly->alternateReferences)->toBe([])
        ->and($connectOnly->connectedAccountId)->toBe('acct_3');
});
