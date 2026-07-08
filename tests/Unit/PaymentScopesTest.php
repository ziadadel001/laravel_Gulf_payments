<?php

declare(strict_types=1);

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Tests\Support\Order;
use Illuminate\Support\Facades\Schema;

/*
 * WAVE3_BRIEF item C: the ops/DX query scopes on Models\Payment — pure
 * read-only WHERE-clause sugar over existing owned columns, mirroring the
 * exact definitions payments:doctor's production rules already use.
 */

it('scopeNonTerminal excludes every terminal status', function (): void {
    $nonTerminal = Payment::factory()->create(['status' => PaymentStatus::Authorized]);
    $terminal = Payment::factory()->create(['status' => PaymentStatus::Refunded]);

    $ids = Payment::query()->nonTerminal()->pluck('id');

    expect($ids)->toContain($nonTerminal->id)
        ->and($ids)->not->toContain($terminal->id);
});

it('scopeStuck finds old non-terminal rows past the threshold', function (): void {
    $old = Payment::factory()->create([
        'status' => PaymentStatus::Processing,
        'created_at' => now()->subMinutes(200),
    ]);

    $recent = Payment::factory()->create([
        'status' => PaymentStatus::Processing,
        'created_at' => now()->subMinutes(5),
    ]);

    $terminalOld = Payment::factory()->create([
        'status' => PaymentStatus::Failed,
        'created_at' => now()->subMinutes(200),
    ]);

    $ids = Payment::query()->stuck(120)->pluck('id');

    expect($ids)->toContain($old->id)
        ->and($ids)->not->toContain($recent->id)
        ->and($ids)->not->toContain($terminalOld->id);
});

it('scopeStuck defaults its threshold from config', function (): void {
    config()->set('payments.doctor.thresholds.stuck_minutes', 10);

    $old = Payment::factory()->create([
        'status' => PaymentStatus::Processing,
        'created_at' => now()->subMinutes(15),
    ]);

    $recent = Payment::factory()->create([
        'status' => PaymentStatus::Processing,
        'created_at' => now()->subMinutes(2),
    ]);

    $ids = Payment::query()->stuck()->pluck('id');

    expect($ids)->toContain($old->id)
        ->and($ids)->not->toContain($recent->id);
});

it('scopeExpiringSoon finds holds within the window', function (): void {
    $soon = Payment::factory()->create([
        'status' => PaymentStatus::Authorized,
        'expires_at' => now()->addMinutes(10),
    ]);

    $later = Payment::factory()->create([
        'status' => PaymentStatus::Authorized,
        'expires_at' => now()->addHours(5),
    ]);

    $noExpiry = Payment::factory()->create([
        'status' => PaymentStatus::Authorized,
        'expires_at' => null,
    ]);

    $ids = Payment::query()->expiringSoon(60)->pluck('id');

    expect($ids)->toContain($soon->id)
        ->and($ids)->not->toContain($later->id)
        ->and($ids)->not->toContain($noExpiry->id);
});

it('scopeDueForSettlement finds overdue positive balances only', function (): void {
    $due = Payment::factory()->create([
        'balance_due' => 5000,
        'balance_due_at' => now()->subHour(),
    ]);

    $notYetDue = Payment::factory()->create([
        'balance_due' => 5000,
        'balance_due_at' => now()->addHour(),
    ]);

    $cleared = Payment::factory()->create([
        'balance_due' => null,
        'balance_due_at' => now()->subHour(),
    ]);

    $ids = Payment::query()->dueForSettlement()->pluck('id');

    expect($ids)->toContain($due->id)
        ->and($ids)->not->toContain($notYetDue->id)
        ->and($ids)->not->toContain($cleared->id);
});

it('scopeForSubject filters on the polymorphic subject', function (): void {
    Schema::create('test_orders', function ($table): void {
        $table->id();
    });

    $order = Order::query()->create();
    $otherOrder = Order::query()->create();

    $mine = Payment::factory()->create([
        'subject_type' => $order->getMorphClass(),
        'subject_id' => $order->getKey(),
    ]);

    Payment::factory()->create([
        'subject_type' => $otherOrder->getMorphClass(),
        'subject_id' => $otherOrder->getKey(),
    ]);

    $ids = Payment::query()->forSubject($order)->pluck('id');

    expect($ids->all())->toBe([$mine->id]);
});

it('scopeFailedChildrenOf finds failed rows linked to a parent', function (): void {
    $deposit = Payment::factory()->succeeded()->create();

    $failedChild = Payment::factory()->create([
        'parent_id' => $deposit->id,
        'status' => PaymentStatus::Failed,
    ]);

    Payment::factory()->create([
        'parent_id' => $deposit->id,
        'status' => PaymentStatus::Succeeded,
    ]);

    $ids = Payment::query()->failedChildrenOf($deposit)->pluck('id');

    expect($ids->all())->toBe([$failedChild->id]);

    // Also accepts a raw id.
    $idsByRawId = Payment::query()->failedChildrenOf($deposit->id)->pluck('id');
    expect($idsByRawId->all())->toBe([$failedChild->id]);
});
