<?php

declare(strict_types=1);

namespace Gulf\Payments\Jobs;

use Gulf\Payments\Contracts\Metrics;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\PaymentManager;
use Gulf\Payments\Support\NullMetrics;
use Gulf\Payments\Support\PaymentsLogger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * Off-session-charges the deferred balance of deposit_balance rows whose
 * balance_due_at has passed.
 *
 * For every row with a positive balance_due past balance_due_at, it calls
 * PaymentManager::settleBalance() (new off-session PaymentIntent on the saved PM,
 * fires PaymentBalanceCharged / the onBalanceCharged sugar). A hard off-session
 * decline surfaces as PaymentDeclinedException — the manager records the failed
 * attempt as a linked Failed child row (fires PaymentFailed) and rethrows; the
 * sweep swallows it so one decline does not abort the whole batch, leaving
 * balance_due intact for a later retry.
 *
 * Scheduler entry (documented for the app to add):
 *   $schedule->job(new SettleDueBalances)->hourly();
 */
final class SettleDueBalances implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function handle(PaymentManager $manager, ConfigRepository $config, Container $container): void
    {
        // Resolve observability defensively (see ReconcilePendingPayments::handle).
        /** @var PaymentsLogger|null $logger */
        $logger = rescue(fn (): PaymentsLogger => $container->make(PaymentsLogger::class), null, false);
        /** @var Metrics $metrics */
        $metrics = rescue(fn (): Metrics => $container->make(Metrics::class), new NullMetrics, false);

        $now = Carbon::now();

        $logger?->info('payments.settle_balances.started');

        $settled = 0;
        $declined = 0;

        $this->query($config)
            ->whereNotNull('balance_due')
            ->where('balance_due', '>', 0)
            ->whereNotNull('balance_due_at')
            ->where('balance_due_at', '<=', $now)
            ->orderBy('id')
            ->each(function (Payment $payment) use ($manager, &$settled, &$declined): void {
                try {
                    // Fable's mandate: the sweep threads the audit cause 'job'
                    // (an explicit settleBalance() call defaults to 'manual').
                    $manager->settleBalance($payment->uuid(), 'job');
                    $settled++;
                } catch (PaymentDeclinedException) {
                    // The failed attempt is already recorded + PaymentFailed emitted
                    // by the manager; keep sweeping the rest of the batch.
                    $declined++;
                } catch (\Throwable $e) {
                    // A transient/unexpected failure on one row must never abort the
                    // sweep — report it and continue so other due balances settle.
                    report($e);
                }
            });

        $metrics->increment('payments.settle_balances.settled', $settled);
        $metrics->increment('payments.settle_balances.declined', $declined);
        $logger?->info('payments.settle_balances.finished', ['settled' => $settled, 'declined' => $declined]);
    }

    /**
     * A fresh query on the configured model + connection.
     *
     * @return Builder<Payment>
     */
    private function query(ConfigRepository $config)
    {
        /** @var class-string<Payment> $class */
        $class = $config->get('payments.persistence.model', Payment::class);

        $model = new $class;

        $connection = $config->get('payments.persistence.connection');

        if ($connection !== null) {
            $model->setConnection($connection);
        }

        return $model->newQuery();
    }
}
