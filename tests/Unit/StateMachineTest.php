<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\State\PaymentStateMachine;

beforeEach(function (): void {
    $this->machine = new PaymentStateMachine;
});

it('allows every edge in the locked SPEC transition table', function (): void {
    $allowed = [
        'created' => ['requires_action', 'processing', 'authorized', 'requires_capture', 'succeeded', 'failed', 'canceled', 'expired'],
        'requires_action' => ['processing', 'authorized', 'requires_capture', 'succeeded', 'failed', 'canceled', 'expired'],
        // v2.5.0 — 'expired' added for the Tamara post-approval 72h-expiry path
        // (Processing == Tamara 'approved'); widening-only, inert for the other gateways.
        'processing' => ['succeeded', 'authorized', 'requires_capture', 'failed', 'canceled', 'expired'],
        'authorized' => ['requires_capture', 'succeeded', 'canceled', 'failed'],
        'requires_capture' => ['succeeded', 'canceled', 'failed'],
        'succeeded' => ['partially_refunded', 'refunded', 'disputed'],
        // v2.0.0 Wave 1 — RATIFIED MAJOR reversal edges (refund fail/cancel):
        'partially_refunded' => ['partially_refunded', 'refunded', 'disputed', 'succeeded'],
        'refunded' => ['partially_refunded', 'succeeded'],
        // v2.11.3 — 'partially_refunded' added: a PARTIAL refund of a disputed payment
        // resolves to partially_refunded (resolveTargetStatus derives it from the ledger),
        // and disputed->refunded (full) was already legal — this makes the declared table
        // match the behavior the transitioner applies (guard-vs-apply consistency).
        'disputed' => ['succeeded', 'partially_refunded', 'refunded', 'failed'],
    ];

    foreach ($allowed as $from => $tos) {
        $fromStatus = PaymentStatus::from($from);

        foreach ($tos as $to) {
            expect($this->machine->canTransition($fromStatus, PaymentStatus::from($to)))
                ->toBeTrue("expected {$from} -> {$to} to be allowed");
        }
    }
});

it('always permits same-state transitions (idempotent replay)', function (): void {
    foreach (PaymentStatus::cases() as $status) {
        expect($this->machine->canTransition($status, $status))->toBeTrue();
    }
});

it('rejects illegal transitions', function (): void {
    expect($this->machine->canTransition(PaymentStatus::Created, PaymentStatus::Refunded))->toBeFalse()
        ->and($this->machine->canTransition(PaymentStatus::Succeeded, PaymentStatus::Created))->toBeFalse()
        ->and($this->machine->canTransition(PaymentStatus::Authorized, PaymentStatus::Refunded))->toBeFalse()
        // v2.0.0 Wave 1: refunded IS now recoverable to succeeded/partially_refunded
        // (the ratified reversal edges), but never back to created.
        ->and($this->machine->canTransition(PaymentStatus::Refunded, PaymentStatus::Created))->toBeFalse()
        ->and($this->machine->canTransition(PaymentStatus::Failed, PaymentStatus::Succeeded))->toBeFalse();
});

it('permits a partial refund of a disputed payment (v2.11.3 — guard/apply consistency)', function (): void {
    // A partial refund of a disputed charge resolves to partially_refunded; disputed->refunded
    // (full) was already legal, so this closes the guard-checks-raw-target / applies-resolved
    // -target divergence rather than stranding a refund that already executed at the gateway.
    expect($this->machine->canTransition(PaymentStatus::Disputed, PaymentStatus::PartiallyRefunded))->toBeTrue()
        ->and($this->machine->canTransition(PaymentStatus::Disputed, PaymentStatus::Refunded))->toBeTrue();
});

it('permits the ratified refund-reversal edges (v2.0.0 MAJOR)', function (): void {
    expect($this->machine->canTransition(PaymentStatus::PartiallyRefunded, PaymentStatus::Succeeded))->toBeTrue()
        ->and($this->machine->canTransition(PaymentStatus::Refunded, PaymentStatus::PartiallyRefunded))->toBeTrue()
        ->and($this->machine->canTransition(PaymentStatus::Refunded, PaymentStatus::Succeeded))->toBeTrue();
});

it('treats failed, canceled and expired as terminal (refunded is now recoverable)', function (): void {
    expect($this->machine->isTerminal(PaymentStatus::Failed))->toBeTrue()
        ->and($this->machine->isTerminal(PaymentStatus::Canceled))->toBeTrue()
        ->and($this->machine->isTerminal(PaymentStatus::Expired))->toBeTrue();
});

it('treats succeeded, disputed, partially_refunded and refunded as NON-terminal', function (): void {
    expect($this->machine->isTerminal(PaymentStatus::Succeeded))->toBeFalse()
        ->and($this->machine->isTerminal(PaymentStatus::Disputed))->toBeFalse()
        ->and($this->machine->isTerminal(PaymentStatus::PartiallyRefunded))->toBeFalse()
        // v2.0.0 Wave 1: the reversal edges give refunded outgoing transitions.
        ->and($this->machine->isTerminal(PaymentStatus::Refunded))->toBeFalse();
});

it('drops events older than the last applied event (monotonic guard)', function (): void {
    $record = Payment::factory()->succeeded()->create([
        'last_event_at' => new DateTimeImmutable('2026-07-07 12:00:00'),
    ]);

    $older = new DateTimeImmutable('2026-07-07 11:59:59');
    $newer = new DateTimeImmutable('2026-07-07 12:00:01');

    expect($this->machine->isStale($record, $older))->toBeTrue()
        ->and($this->machine->isStale($record, $newer))->toBeFalse()
        ->and($this->machine->isStale($record, null))->toBeFalse();
});

it('never marks an event stale when there is no prior event', function (): void {
    $record = Payment::factory()->created()->create(['last_event_at' => null]);

    expect($this->machine->isStale($record, new DateTimeImmutable('2000-01-01')))->toBeFalse();
});

it('decides refunded vs partially_refunded from the amount ledger', function (): void {
    $captured = Money::ofMinor(10000, 'USD');

    expect($this->machine->refundStatusFor($captured, Money::ofMinor(4000, 'USD')))
        ->toBe(PaymentStatus::PartiallyRefunded)
        ->and($this->machine->refundStatusFor($captured, Money::ofMinor(10000, 'USD')))
        ->toBe(PaymentStatus::Refunded)
        ->and($this->machine->refundStatusFor($captured, Money::ofMinor(12000, 'USD')))
        ->toBe(PaymentStatus::Refunded);
});
