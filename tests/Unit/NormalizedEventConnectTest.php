<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;

/**
 * v2.0.0 Wave 3 — the frozen-signature ADDENDUM: NormalizedEvent grew a trailing,
 * default-null $connectedAccountId. Every existing construction (which omits the
 * tail) stays behaviour-identical; the connect stream sets it from the event's
 * top-level 'account'.
 */
it('defaults connectedAccountId to null when the trailing param is omitted (main stream, behaviour-identical)', function (): void {
    $event = new NormalizedEvent(
        eventId: 'evt_1',
        type: 'payment_intent.succeeded',
        gatewayReference: 'pi_1',
        status: PaymentStatus::Succeeded,
        occurredAt: new DateTimeImmutable('@1700000000'),
    );

    expect($event->connectedAccountId)->toBeNull();
});

it('carries the acct_ on the connect stream when the trailing param is supplied', function (): void {
    $event = new NormalizedEvent(
        eventId: 'evt_2',
        type: 'account.updated',
        gatewayReference: 'acct_2',
        status: PaymentStatus::Processing,
        occurredAt: new DateTimeImmutable('@1700000000'),
        connectedAccountId: 'acct_2',
    );

    expect($event->connectedAccountId)->toBe('acct_2');
});
