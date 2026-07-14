<?php

declare(strict_types=1);

namespace Gulf\Payments\Jobs;

use Gulf\Payments\Contracts\Metrics;
use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Contracts\SupportsConnectedAccountScoping;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\ReconcileRepaired;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\State\PaymentTransitioner;
use Gulf\Payments\Support\NullMetrics;
use Gulf\Payments\Support\PaymentsLogger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The confirmation safety net: polls driver->retrieve() for rows stuck in a
 * non-terminal early state (created / processing / requires_action) past a
 * threshold, and applies the authoritative gateway status through the
 * transitioner — the same path a webhook would take.
 *
 * This is what makes the webhook-before-initiate 202 race self-heal even without
 * a redelivery: a row whose terminal webhook was 202'd (unmatched) before its
 * ledger row existed is caught here and reconciled from the source of truth.
 *
 * Threshold: config('payments.idempotency.reuse_window') seconds of no activity.
 *
 * Scheduler entry (documented for the app to add):
 *   $schedule->job(new ReconcilePendingPayments)->everyTenMinutes();
 */
final class ReconcilePendingPayments implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * The early, non-terminal states worth polling.
     *
     * @var list<string>
     */
    private const STUCK = [
        'created',
        'processing',
        'requires_action',
    ];

    public function handle(
        GatewayManager $gateways,
        PaymentTransitioner $transitioner,
        ConfigRepository $config,
        Container $container,
    ): void {
        // Resolve observability defensively: PaymentsLogger auto-resolves; Metrics
        // (an interface) falls back to a no-op until the integrator binds a driver.
        // This keeps the job runnable with or without provider wiring.
        /** @var PaymentsLogger|null $logger */
        $logger = rescue(fn (): PaymentsLogger => $container->make(PaymentsLogger::class), null, false);
        /** @var Metrics $metrics */
        $metrics = rescue(fn (): Metrics => $container->make(Metrics::class), new NullMetrics, false);
        /** @var Dispatcher $events */
        $events = $container->make(Dispatcher::class);

        $window = (int) $config->get('payments.idempotency.reuse_window', 86400);
        $threshold = Carbon::now()->subSeconds(max($window, 0));

        $logger?->info('payments.reconcile.started');

        $scanned = 0;
        $repaired = 0;

        $this->query($config)
            ->whereIn('status', self::STUCK)
            ->whereNotNull('gateway_reference')
            ->where('updated_at', '<=', $threshold)
            ->orderBy('id')
            ->each(function (Payment $payment) use ($gateways, $transitioner, $events, &$scanned, &$repaired): void {
                $scanned++;

                $reference = $payment->gatewayReference();

                if ($reference === null || $reference === '') {
                    return;
                }

                try {
                    $driver = $gateways->gateway($payment->gateway());

                    // WAVE 4.1 (Ruling A): scope the poll to a DIRECT-charge row's
                    // connected account so retrieve() replays the Stripe-Account
                    // header (the pi_ lives ON the connected account). Armed
                    // unconditionally (null on non-direct rows) so a cached driver
                    // never leaks a prior row's scope onto this one.
                    if ($driver instanceof SupportsConnectedAccountScoping) {
                        $driver->forConnectedAccount($payment->connectedAccountId());
                    }

                    $response = $driver->retrieve($reference);

                    $status = $response->status();

                    if ($status === null) {
                        return;
                    }

                    // Whether the poll actually MOVES the status. A same-state poll (the gateway
                    // still reports the status the row already holds — a genuinely still-pending
                    // intent) is applied deliberately: it re-emits the lifecycle event so a
                    // webhook-driven authorise reactor (SupportsOrderAuthorization — Tamara /
                    // PayPal) re-fires for a row stuck at Processing/approved (the emergent
                    // backstop, TamaraReconcileTest). But it is NOT a repair.
                    $statusChanged = $status !== $payment->status();

                    $advanced = $transitioner->applyEvent($payment, $this->toEvent($payment, $response, $status));

                    // Count + signal a REPAIR only when the status truly advanced — gating the
                    // repaired metric + ReconcileRepaired on $statusChanged fixes the false-repair
                    // inflation from a same-state re-apply while keeping the reactor re-trigger.
                    if ($advanced && $statusChanged) {
                        $repaired++;
                        // Mirror the transitioner's locked dispatch rule: after commit.
                        DB::afterCommit(fn () => $events->dispatch(new ReconcileRepaired($payment)));
                    }
                } catch (\Throwable $e) {
                    // A gateway/transport error on one row must not abort the
                    // reconcile sweep — report and continue.
                    report($e);
                }
            });

        $metrics->increment('payments.reconcile.scanned', $scanned);
        $metrics->increment('payments.reconcile.repaired', $repaired);
        $logger?->info('payments.reconcile.finished', ['scanned' => $scanned, 'repaired' => $repaired]);
    }

    /**
     * Synthesize a NormalizedEvent from a poll response so the transitioner can
     * apply it exactly like a webhook. occurredAt = now so it is never treated as
     * stale relative to prior events.
     */
    private function toEvent(PaymentRecord $record, GatewayResponse $response, PaymentStatus $status): NormalizedEvent
    {
        return new NormalizedEvent(
            eventId: 'reconcile:'.$record->uuid().':'.$status->value,
            type: 'reconcile.poll',
            gatewayReference: $response->gatewayReference() ?? (string) $record->gatewayReference(),
            status: $status,
            occurredAt: Carbon::now(),
            amountAuthorized: $response->amountAuthorized(),
            amountCaptured: $response->amountCaptured(),
            amountRefunded: $response->amountRefunded(),
            raw: $response->raw(),
        );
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
