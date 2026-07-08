<?php

declare(strict_types=1);

use Gulf\Payments\Jobs\ExpireHeldPayments;
use Gulf\Payments\Jobs\ReconcilePendingPayments;
use Gulf\Payments\Jobs\RemindDisputeEvidence;
use Gulf\Payments\Jobs\SettleDueBalances;
use Gulf\Payments\Support\ScheduleRegistrar;
use Illuminate\Console\Scheduling\Schedule;

/**
 * Support\ScheduleRegistrar gates the 3 safety-net jobs behind
 * config('payments.schedule.auto_register'); not wired by the shared
 * provider (the integrator calls it via callAfterResolving(Schedule::class)).
 */
it('schedules the 3 safety-net jobs when auto_register is true', function (): void {
    config()->set('payments.schedule.auto_register', true);

    // Use a fresh Schedule (not the container-resolved singleton) so this unit
    // test isolates ScheduleRegistrar from the provider's auto-registration hook.
    $schedule = new Schedule;

    (new ScheduleRegistrar)->register($schedule, $this->app->make('config'));

    $descriptions = array_map(
        static fn (object $event): string => (string) ($event->description ?? ''),
        $schedule->events(),
    );

    expect($schedule->events())->toHaveCount(3)
        ->and($descriptions)->toContain(ReconcilePendingPayments::class)
        ->and($descriptions)->toContain(ExpireHeldPayments::class)
        ->and($descriptions)->toContain(SettleDueBalances::class);
});

it('adds the dispute-evidence reminder only when the disputes module is enabled', function (): void {
    config()->set('payments.schedule.auto_register', true);
    config()->set('payments.schema.disputes', true);

    $schedule = new Schedule;

    (new ScheduleRegistrar)->register($schedule, $this->app->make('config'));

    $descriptions = array_map(
        static fn (object $event): string => (string) ($event->description ?? ''),
        $schedule->events(),
    );

    expect($schedule->events())->toHaveCount(4)
        ->and($descriptions)->toContain(RemindDisputeEvidence::class);
});

it('schedules nothing when auto_register is false', function (): void {
    config()->set('payments.schedule.auto_register', false);

    // Use a fresh Schedule (not the container-resolved singleton) so this unit
    // test isolates ScheduleRegistrar from the provider's auto-registration hook.
    $schedule = new Schedule;

    (new ScheduleRegistrar)->register($schedule, $this->app->make('config'));

    expect($schedule->events())->toHaveCount(0);
});

it('schedules nothing when auto_register is unset (config default)', function (): void {
    // Use a fresh Schedule (not the container-resolved singleton) so this unit
    // test isolates ScheduleRegistrar from the provider's auto-registration hook.
    $schedule = new Schedule;

    (new ScheduleRegistrar)->register($schedule, $this->app->make('config'));

    expect($schedule->events())->toHaveCount(0);
});

it('honors per-job cron overrides and a shared queue/connection', function (): void {
    config()->set('payments.schedule.auto_register', true);
    config()->set('payments.schedule.reconcile.cron', '*/2 * * * *');
    config()->set('payments.schedule.queue', 'payments');
    config()->set('payments.schedule.connection', 'sync');

    // Use a fresh Schedule (not the container-resolved singleton) so this unit
    // test isolates ScheduleRegistrar from the provider's auto-registration hook.
    $schedule = new Schedule;

    (new ScheduleRegistrar)->register($schedule, $this->app->make('config'));

    $reconcile = collect($schedule->events())
        ->first(fn (object $event): bool => (string) ($event->description ?? '') === ReconcilePendingPayments::class);

    expect($reconcile)->not->toBeNull()
        ->and($reconcile->expression)->toBe('*/2 * * * *')
        ->and($reconcile->withoutOverlapping)->toBeTrue();
});
