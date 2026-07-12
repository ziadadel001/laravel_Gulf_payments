<?php

declare(strict_types=1);

namespace Gulf\Payments\Jobs;

use Gulf\Payments\Contracts\Metrics;
use Gulf\Payments\Events\DisputeEvidenceDue;
use Gulf\Payments\Models\PaymentDispute;
use Gulf\Payments\Support\NullMetrics;
use Gulf\Payments\Support\PaymentsLogger;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * WAVE 2 item H: the dispute evidence-deadline sweep. For every opt-in
 * `payment_disputes` row whose `evidence_due_at` falls within the reminder
 * window and is not yet resolved, dispatches DisputeEvidenceDue so the app can
 * alert someone before the chargeback is auto-lost.
 *
 * Mirrors the existing job pattern (SettleDueBalances / ExpireHeldPayments):
 * a per-row \Throwable guard so one bad row never aborts the sweep, and
 * defensive logger/metrics resolution so a missing observability binding
 * never breaks the sweep either.
 *
 * A no-op (zero queries) when the 'disputes' schema module is off — this job
 * is safe to schedule unconditionally.
 *
 * SCHEDULER ENTRY (documented for the integrator — this package does NOT
 * register it; see integratorNotes):
 *   $schedule->job(new RemindDisputeEvidence)->daily();
 */
final class RemindDisputeEvidence implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * The default reminder look-ahead window, in hours. Overridable via the
     * 'payments.disputes.evidence_reminder_hours' config key (added by the
     * config owner) — read at handle() time with this value as the fallback so
     * an install predating the key keeps today's 24h behavior.
     */
    private const DEFAULT_REMINDER_WINDOW_HOURS = 24;

    public function handle(SchemaFeatures $schema, Container $container, Dispatcher $events): void
    {
        /** @var PaymentsLogger|null $logger */
        $logger = rescue(fn (): PaymentsLogger => $container->make(PaymentsLogger::class), null, false);
        /** @var Metrics $metrics */
        $metrics = rescue(fn (): Metrics => $container->make(Metrics::class), new NullMetrics, false);

        if (! $schema->enabled('disputes')) {
            $logger?->info('payments.remind_dispute_evidence.skipped', ['reason' => 'disputes module disabled']);

            return;
        }

        $logger?->info('payments.remind_dispute_evidence.started');

        $configuredHours = config('payments.disputes.evidence_reminder_hours', self::DEFAULT_REMINDER_WINDOW_HOURS);
        $windowHours = is_numeric($configuredHours) ? (int) $configuredHours : self::DEFAULT_REMINDER_WINDOW_HOURS;

        $now = Carbon::now();
        $deadline = $now->copy()->addHours($windowHours);

        $reminded = 0;

        /** @var class-string<PaymentDispute> $class */
        $class = PaymentDispute::class;

        $class::query()
            ->whereNotNull('evidence_due_at')
            ->whereNull('resolved_at')
            ->where('evidence_due_at', '>', $now)
            ->where('evidence_due_at', '<=', $deadline)
            ->orderBy('id')
            ->each(function (PaymentDispute $dispute) use ($events, &$reminded): void {
                try {
                    $events->dispatch(new DisputeEvidenceDue($dispute));
                    $reminded++;
                } catch (\Throwable $e) {
                    // One bad row must never abort the sweep.
                    report($e);
                }
            });

        $metrics->increment('payments.remind_dispute_evidence.reminded', $reminded);
        $logger?->info('payments.remind_dispute_evidence.finished', ['reminded' => $reminded]);
    }
}
