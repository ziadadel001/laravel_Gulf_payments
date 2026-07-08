<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics\Rules;

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorResult;
use Gulf\Payments\Diagnostics\DoctorRule;
use Gulf\Payments\Jobs\ExpireHeldPayments;
use Gulf\Payments\Jobs\ReconcilePendingPayments;
use Gulf\Payments\Jobs\SettleDueBalances;
use Illuminate\Console\Scheduling\Schedule;

/**
 * The 3 safety-net jobs (Reconcile/Expire/Settle) must run somewhere: either
 * config('payments.schedule.auto_register') is on (Support\ScheduleRegistrar
 * self-schedules them), or the app has scheduled them itself. Detects the
 * latter by inspecting app(Schedule::class)->events() for a job whose
 * description names one of the 3 classes — Schedule::job() defaults an
 * event's description to the job's FQCN when it declares no displayName().
 */
final class ScheduledJobsRule implements DoctorRule
{
    /**
     * @var list<class-string>
     */
    private const JOBS = [
        ReconcilePendingPayments::class,
        ExpireHeldPayments::class,
        SettleDueBalances::class,
    ];

    public function key(): string
    {
        return 'scheduled_jobs';
    }

    public function run(DoctorContext $context): DoctorResult
    {
        if ((bool) $context->config->get('payments.schedule.auto_register', false)) {
            return DoctorResult::ok(
                $this->key(),
                'payments.schedule.auto_register is on; the 3 safety-net jobs self-schedule.',
            );
        }

        try {
            /** @var Schedule $schedule */
            $schedule = $context->container->make(Schedule::class);
        } catch (\Throwable) {
            return DoctorResult::warning(
                $this->key(),
                'Could not resolve the scheduler to verify the 3 safety-net jobs are scheduled.',
            );
        }

        $descriptions = array_map(
            static fn (object $event): string => (string) ($event->description ?? ''),
            $schedule->events(),
        );

        $missing = [];

        foreach (self::JOBS as $job) {
            $found = false;

            foreach ($descriptions as $description) {
                if ($description === $job || str_contains($description, $job)) {
                    $found = true;

                    break;
                }
            }

            if (! $found) {
                $missing[] = $job;
            }
        }

        if ($missing !== []) {
            return DoctorResult::warning(
                $this->key(),
                'Not scheduled: '.implode(', ', $missing).
                '. Enable payments.schedule.auto_register or schedule them yourself.',
                ['missing' => $missing],
            );
        }

        return DoctorResult::ok($this->key(), 'The 3 safety-net jobs are scheduled.');
    }
}
