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
        'processing' => ['succeeded', 'authorized', 'requires_capture', 'failed', 'canceled'],
        'authorized' => ['requires_capture', 'succeeded', 'canceled', 'failed'],
        'requires_capture' => ['succeeded', 'canceled', 'failed'],
        'succeeded' => ['partially_refunded', 'refunded', 'disputed'],
        'partially_refunded' => ['partially_refunded', 'refunded', 'disputed'],
        'disputed' => ['succeeded', 'refunded', 'failed'],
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
        ->and($this->machine->canTransition(PaymentStatus::Refunded, PaymentStatus::Succeeded))->toBeFalse()
        ->and($this->machine->canTransition(PaymentStatus::Failed, PaymentStatus::Succeeded))->toBeFalse();
});

it('treats refunded, failed, canceled and expired as terminal', function (): void {
    expect($this->machine->isTerminal(PaymentStatus::Refunded))->toBeTrue()
        ->and($this->machine->isTerminal(PaymentStatus::Failed))->toBeTrue()
        ->and($this->machine->isTerminal(PaymentStatus::Canceled))->toBeTrue()
        ->and($this->machine->isTerminal(PaymentStatus::Expired))->toBeTrue();
});

it('treats succeeded, disputed and partially_refunded as NON-terminal', function (): void {
    expect($this->machine->isTerminal(PaymentStatus::Succeeded))->toBeFalse()
        ->and($this->machine->isTerminal(PaymentStatus::Disputed))->toBeFalse()
        ->and($this->machine->isTerminal(PaymentStatus::PartiallyRefunded))->toBeFalse();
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
