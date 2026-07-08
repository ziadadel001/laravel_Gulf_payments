<?php

declare(strict_types=1);

namespace Gulf\Payments\Console\Commands;

use Gulf\Payments\Contracts\PaymentRepository;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Services\RefundSync;
use Gulf\Payments\Support\SchemaFeatures;
use Gulf\Payments\Support\StripeRefundPayload;
use Illuminate\Console\Command;

/**
 * WAVE 2 item G: `php artisan payments:backfill-refunds` — best-effort retro
 * backfill of `payment_refunds` rows from the retained
 * `payment_webhook_events.payload` JSON (the dedupe + audit store the base
 * schema already keeps for every applied webhook).
 *
 * Idempotent: re-running is always safe — Services\RefundSync upserts on
 * (gateway, gateway_reference), the SAME identity the live webhook / API
 * write sites use, so this command can be run after the fact once the
 * 'refunds' module is enabled to catch refunds that happened before it was.
 *
 * Best-effort: a retained event whose payment_intent reference no longer
 * matches a payment row (or whose payload shape is unrecognized) is silently
 * skipped rather than failing the whole run — this is a backfill convenience,
 * not a correctness-critical path (the aggregate `amount_refunded` on
 * `payments` was always the source of truth and is untouched by this command).
 *
 * NOT auto-registered anywhere (this wave must not edit the shared provider);
 * see integratorNotes for the `$this->commands([...])` line to add.
 */
final class BackfillRefundsCommand extends Command
{
    /** @var string */
    protected $signature = 'payments:backfill-refunds
        {--dry-run : Report what would be written without persisting anything}';

    /** @var string */
    protected $description = 'Best-effort backfill of payment_refunds rows from retained refund webhook payloads.';

    public function handle(SchemaFeatures $schema, PaymentRepository $repository, RefundSync $refundSync): int
    {
        if (! $schema->enabled('refunds')) {
            $this->components->warn(
                "The 'refunds' schema module is not enabled (config('payments.schema.refunds') and its ".
                'table) — nothing to backfill.'
            );

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $scanned = 0;
        $written = 0;
        $skipped = 0;

        WebhookEvent::query()
            ->whereIn('type', ['charge.refunded', 'charge.refund.updated'])
            ->orderBy('id')
            ->each(function (WebhookEvent $webhookEvent) use ($repository, $refundSync, $dryRun, &$scanned, &$written, &$skipped): void {
                $scanned++;

                $payload = $webhookEvent->payload;
                $object = is_array($payload) ? ($payload['data']['object'] ?? null) : null;

                if (! is_array($object)) {
                    $skipped++;

                    return;
                }

                $reference = StripeRefundPayload::paymentIntentReference($object);

                if ($reference === null) {
                    $skipped++;

                    return;
                }

                $record = $repository->findByReference($reference);

                if ($record === null) {
                    // Best-effort: no matching payment (never arrived / different
                    // gateway/tenant) — skip rather than fail the run.
                    $skipped++;

                    return;
                }

                $entries = StripeRefundPayload::entries($object);

                if ($entries === []) {
                    $skipped++;

                    return;
                }

                foreach ($entries as $entry) {
                    if ($dryRun) {
                        $written++;

                        continue;
                    }

                    $ok = $refundSync->upsert(
                        payment: $record,
                        gateway: $record->gateway(),
                        reference: $entry['reference'],
                        amount: Money::ofMinor($entry['amount'], $entry['currency']),
                        status: $entry['status'],
                        reason: $entry['reason'],
                        eventId: $webhookEvent->event_id,
                    );

                    if ($ok) {
                        $written++;
                    }
                }
            });

        $suffix = $dryRun ? ' (dry-run — nothing persisted)' : '';
        $this->components->info(
            "Scanned {$scanned} retained refund webhook(s); wrote/updated {$written} payment_refunds row(s); ".
            "skipped {$skipped}.{$suffix}"
        );

        return self::SUCCESS;
    }
}
