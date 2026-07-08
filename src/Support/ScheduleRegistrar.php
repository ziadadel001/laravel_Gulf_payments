<?php

declare(strict_types=1);

namespace Gulf\Payments\Support;

use Closure;
use Gulf\Payments\Jobs\ExpireHeldPayments;
use Gulf\Payments\Jobs\ReconcilePendingPayments;
use Gulf\Payments\Jobs\RemindDisputeEvidence;
use Gulf\Payments\Jobs\SettleDueBalances;
use Gulf\Payments\Jobs\SettleDueSubscriptions;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * Schedules the 3 safety-net jobs (Jobs\ReconcilePendingPayments,
 * Jobs\ExpireHeldPayments, Jobs\SettleDueBalances) onto the app's console
 * Schedule, gated behind config('payments.schedule.auto_register'). A false
 * (default) config value is a strict no-op — nothing is scheduled, so an app
 * that prefers to wire its own schedule entries is unaffected.
 *
 * Each job is scheduled ->withoutOverlapping() and honors an optional shared
 * queue/connection (config('payments.schedule.queue' / '.connection')). A
 * per-job cron string — config('payments.schedule.reconcile.cron'),
 * '.expire.cron', '.settle.cron' — overrides the sensible shipped default
 * frequency (everyTenMinutes / everyFiveMinutes / hourly) when present.
 *
 * Wired by PaymentsServiceProvider, which invokes it once via the ServiceProvider
 * callAfterResolving() helper (note: that helper is on $this, the provider — NOT
 * on $this->app):
 *
 *   $this->callAfterResolving(Schedule::class, function (Schedule $schedule, $app): void {
 *       $app->make(ScheduleRegistrar::class)->register($schedule, $app->make('config'));
 *   });
 */
final class ScheduleRegistrar
{
    public function register(Schedule $schedule, ConfigRepository $config): void
    {
        if ($config->get('payments.schedule.auto_register') !== true) {
            return;
        }

        $queue = $config->get('payments.schedule.queue');
        $connection = $config->get('payments.schedule.connection');

        $this->scheduleJob(
            $schedule,
            new ReconcilePendingPayments,
            $queue,
            $connection,
            $config->get('payments.schedule.reconcile.cron'),
            static fn (Event $event): Event => $event->everyTenMinutes(),
        );

        $this->scheduleJob(
            $schedule,
            new ExpireHeldPayments,
            $queue,
            $connection,
            $config->get('payments.schedule.expire.cron'),
            static fn (Event $event): Event => $event->everyFiveMinutes(),
        );

        $this->scheduleJob(
            $schedule,
            new SettleDueBalances,
            $queue,
            $connection,
            $config->get('payments.schedule.settle.cron'),
            static fn (Event $event): Event => $event->hourly(),
        );

        // The dispute-evidence reminder is only relevant when the opt-in disputes
        // module is enabled — otherwise there are no dispute rows to sweep.
        if (filter_var($config->get('payments.schema.disputes'), FILTER_VALIDATE_BOOLEAN)) {
            $this->scheduleJob(
                $schedule,
                new RemindDisputeEvidence,
                $queue,
                $connection,
                $config->get('payments.schedule.dispute_reminder.cron'),
                static fn (Event $event): Event => $event->daily(),
            );
        }

        // The subscription-renewal sweep only matters when the subscriptions module
        // is installed.
        if (filter_var($config->get('payments.schema.subscriptions'), FILTER_VALIDATE_BOOLEAN)) {
            $this->scheduleJob(
                $schedule,
                new SettleDueSubscriptions,
                $queue,
                $connection,
                $config->get('payments.schedule.settle_subscriptions.cron'),
                static fn (Event $event): Event => $event->hourly(),
            );
        }
    }

    /**
     * @param  Closure(Event): Event  $default
     */
    private function scheduleJob(
        Schedule $schedule,
        object $job,
        mixed $queue,
        mixed $connection,
        mixed $cron,
        Closure $default,
    ): void {
        $event = $schedule->job(
            $job,
            is_string($queue) && $queue !== '' ? $queue : null,
            is_string($connection) && $connection !== '' ? $connection : null,
        );

        if (is_string($cron) && $cron !== '') {
            $event->cron($cron);
        } else {
            $default($event);
        }

        $event->withoutOverlapping();
    }
}
