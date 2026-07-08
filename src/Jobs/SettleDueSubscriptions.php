<?php

declare(strict_types=1);

namespace Gulf\Payments\Jobs;

use Gulf\Payments\Contracts\Metrics;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Models\PaymentSubscription;
use Gulf\Payments\PaymentManager;
use Gulf\Payments\Support\NullMetrics;
use Gulf\Payments\Support\PaymentsLogger;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * Off-session-charges the next period of recurring subscriptions whose
 * next_charge_at has passed (Wave 3). Mirrors SettleDueBalances.
 *
 * For every active/past_due subscription due now, it calls
 * PaymentManager::chargeSubscription($uuid, 'job') — a normal renewal payments row
 * parented to the anchor, with a deterministic idempotency key so overlapping runs
 * cannot double-charge. A hard off-session decline surfaces as
 * PaymentDeclinedException — the manager records the failed renewal row and advances
 * the dunning ladder (past_due, retry_attempt++, and PaymentBalanceSettlementExhausted
 * + canceled once the settlement ceiling is hit); the sweep swallows it so one
 * decline never aborts the batch.
 *
 * The whole sweep is a no-op when the 'subscriptions' module is not installed
 * (config flag off or table absent) so it never hits a missing table.
 *
 * Scheduler entry (documented for the app to add / auto-register):
 *   $schedule->job(new SettleDueSubscriptions)->hourly();
 */
final class SettleDueSubscriptions implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function handle(PaymentManager $manager, Container $container): void
    {
        // No-op when the subscriptions module is not installed — avoids querying a
        // table that does not exist.
        if (! $container->make(SchemaFeatures::class)->enabled('subscriptions')) {
            return;
        }

        // Resolve observability defensively (see ReconcilePendingPayments::handle).
        /** @var PaymentsLogger|null $logger */
        $logger = rescue(fn (): PaymentsLogger => $container->make(PaymentsLogger::class), null, false);
        /** @var Metrics $metrics */
        $metrics = rescue(fn (): Metrics => $container->make(Metrics::class), new NullMetrics, false);

        $now = Carbon::now();

        $logger?->info('payments.settle_subscriptions.started');

        $charged = 0;
        $declined = 0;

        $this->query()
            ->whereIn('status', [PaymentSubscription::STATUS_ACTIVE, PaymentSubscription::STATUS_PAST_DUE])
            ->whereNotNull('next_charge_at')
            ->where('next_charge_at', '<=', $now)
            ->orderBy('id')
            ->each(function (PaymentSubscription $subscription) use ($manager, &$charged, &$declined): void {
                try {
                    $pending = $manager->chargeSubscription($subscription->uuid, 'job');

                    // FOLLOW-UP #2: only count a REAL renewal. A no-op settlement
                    // (a concurrent charger already owns this period, or the row
                    // already reached a terminal state) returns the ANCHOR — whose
                    // parent_id is null — rather than a freshly-charged child
                    // (parent_id = anchor id). Counting no-ops as 'charged'
                    // overstated the sweep and masked a wedged subscription.
                    if ($pending->payment()->parentId() !== null) {
                        $charged++;
                    }
                } catch (PaymentDeclinedException) {
                    // The failed renewal + dunning advance are already recorded by
                    // the manager; keep sweeping the rest of the batch.
                    $declined++;
                } catch (\Throwable $e) {
                    // A transient/unexpected failure on one row must never abort the
                    // sweep — report it and continue so other due subscriptions run.
                    report($e);
                }
            });

        $metrics->increment('payments.settle_subscriptions.charged', $charged);
        $metrics->increment('payments.settle_subscriptions.declined', $declined);
        $logger?->info('payments.settle_subscriptions.finished', ['charged' => $charged, 'declined' => $declined]);
    }

    /**
     * A fresh query on the subscriptions model (routed to the payments connection
     * via HasPaymentsConnection).
     *
     * @return Builder<PaymentSubscription>
     */
    private function query()
    {
        return PaymentSubscription::query();
    }
}
