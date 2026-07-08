<?php

declare(strict_types=1);

namespace Gulf\Payments\Jobs;

use Gulf\Payments\Contracts\Metrics;
use Gulf\Payments\Enums\PaymentStatus;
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
 * Voids authorization holds (book_pay_later) whose auto-void deadline has passed.
 *
 * For every Authorized / RequiresCapture row whose expires_at is in the past, it
 * calls PaymentManager::void() → Canceled (fires PaymentCanceled / the onExpiry
 * sugar). A hold captured before the sweep runs is no longer in a holdable state
 * and is skipped by the status filter.
 *
 * Scheduler entry (documented for the app to add):
 *   $schedule->job(new ExpireHeldPayments)->everyFiveMinutes();
 */
final class ExpireHeldPayments implements ShouldQueue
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

        $logger?->info('payments.expire_holds.started');

        $voided = 0;

        $this->query($config)
            ->whereIn('status', [PaymentStatus::Authorized->value, PaymentStatus::RequiresCapture->value])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->orderBy('id')
            ->each(function (Payment $payment) use ($manager, &$voided): void {
                try {
                    $manager->void($payment->uuid());
                    $voided++;
                } catch (\Throwable $e) {
                    // One row's failure must not abort the sweep — report and continue.
                    report($e);
                }
            });

        $metrics->increment('payments.expire_holds.voided', $voided);
        $logger?->info('payments.expire_holds.finished', ['voided' => $voided]);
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
