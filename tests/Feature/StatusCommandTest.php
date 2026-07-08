<?php

declare(strict_types=1);

use Gulf\Payments\Console\Commands\StatusCommand;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Models\Payment;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

/*
 * WAVE3_BRIEF item F: `payments:status {uuid}` — read-only inspector via
 * PaymentRepository::findByUuid(), zero new persistence.
 */

beforeEach(function (): void {
    /** @var Kernel $kernel */
    $kernel = $this->app->make(Kernel::class);
    $kernel->registerCommand($this->app->make(StatusCommand::class));
});

it('renders a payment record by uuid', function (): void {
    $payment = Payment::factory()->succeeded()->create();

    $this->artisan('payments:status', ['uuid' => $payment->uuid()])
        ->expectsOutputToContain($payment->uuid())
        ->expectsOutputToContain('succeeded')
        ->assertExitCode(0);
});

it('errors clearly for an unknown uuid', function (): void {
    $this->artisan('payments:status', ['uuid' => '00000000-0000-0000-0000-000000000000'])
        ->expectsOutputToContain('No payment found')
        ->assertExitCode(1);
});

it('reports parent/failed-children linkage', function (): void {
    $deposit = Payment::factory()->succeeded()->create();

    $failedChild = Payment::factory()->create([
        'parent_id' => $deposit->id,
        'status' => PaymentStatus::Failed,
    ]);

    $this->artisan('payments:status', ['uuid' => $failedChild->uuid()])
        ->expectsOutputToContain($deposit->uuid())
        ->assertExitCode(0);

    $this->artisan('payments:status', ['uuid' => $deposit->uuid()])
        ->expectsOutputToContain($failedChild->uuid())
        ->assertExitCode(0);
});

it('outputs a machine-readable JSON report', function (): void {
    $payment = Payment::factory()->succeeded()->create();

    $exitCode = Artisan::call('payments:status', ['uuid' => $payment->uuid(), '--json' => true]);
    $decoded = json_decode(Artisan::output(), true);

    expect($exitCode)->toBe(0)
        ->and($decoded['uuid'])->toBe($payment->uuid())
        ->and($decoded['status'])->toBe('succeeded')
        ->and($decoded['ledger']['captured'])->toBe(10000);
});
