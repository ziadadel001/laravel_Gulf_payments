<?php

declare(strict_types=1);

namespace Gulf\Payments\Console\Commands;

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Services\ConnectedAccountSync;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Console\Command;

/**
 * WAVE 3: `php artisan payments:backfill-connected-accounts` — best-effort retro
 * backfill of `payment_connected_accounts` rows from the retained
 * `payment_webhook_events.payload` JSON (the dedupe + audit store the base schema
 * already keeps for every ingested webhook, including the acct-prefixed /connect
 * events).
 *
 * Mirrors `payments:backfill-refunds` exactly:
 *  - Idempotent: re-running is always safe — Services\ConnectedAccountSync upserts
 *    on (gateway, gateway_reference, tenant_id), the SAME identity the live
 *    /connect webhook path uses, so this can be run after enabling the
 *    'connected_accounts' module to catch accounts that changed before it was on.
 *  - Best-effort: a retained event whose payload shape is unrecognized (no acct_
 *    reference) is silently skipped rather than failing the whole run — this is a
 *    convenience, not a correctness-critical path.
 *  - Module-gated: a no-op FAILURE with a clear message when the module is off.
 *
 * account.updated payloads carry the account object at data.object;
 * account.application.deauthorized carries the acct_ at the event's top-level
 * 'account' field (its data.object is the Application, not the account), so the
 * two event types resolve their reference differently.
 *
 * NOT auto-registered anywhere (this wave must not edit the shared provider);
 * INTEGRATE adds the `$this->commands([...])` line.
 */
final class BackfillConnectedAccountsCommand extends Command
{
    /** @var string */
    protected $signature = 'payments:backfill-connected-accounts
        {--dry-run : Report what would be written without persisting anything}';

    /** @var string */
    protected $description = 'Best-effort backfill of payment_connected_accounts rows from retained connect webhook payloads.';

    public function handle(SchemaFeatures $schema, ConnectedAccountSync $sync): int
    {
        if (! $schema->enabled('connected_accounts')) {
            $this->components->warn(
                "The 'connected_accounts' schema module is not enabled ".
                "(config('payments.schema.connected_accounts') and its table) — nothing to backfill."
            );

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $scanned = 0;
        $written = 0;
        $skipped = 0;

        WebhookEvent::query()
            ->whereIn('type', ['account.updated', 'account.application.deauthorized'])
            ->orderBy('id')
            ->each(function (WebhookEvent $webhookEvent) use ($sync, $dryRun, &$scanned, &$written, &$skipped): void {
                $scanned++;

                $payload = $webhookEvent->payload;
                $payload = is_array($payload) ? $payload : [];

                $deauthorized = $webhookEvent->type === 'account.application.deauthorized';

                // account.application.deauthorized carries the acct_ at the top
                // level; account.updated carries the whole account at data.object.
                $object = $payload['data']['object'] ?? null;
                $object = is_array($object) ? $object : [];

                $reference = $deauthorized
                    ? (is_string($payload['account'] ?? null) ? $payload['account'] : null)
                    : (is_string($object['id'] ?? null) ? $object['id'] : null);

                if ($reference === null || $reference === '') {
                    $skipped++;

                    return;
                }

                if ($dryRun) {
                    $written++;

                    return;
                }

                if ($deauthorized) {
                    $sync->syncDeauthorized($webhookEvent->gateway, $reference, null);
                } else {
                    $sync->syncFromResponse(
                        $webhookEvent->gateway,
                        new GatewayResponse(gatewayReference: $reference, raw: $object),
                        null,
                    );
                }

                $written++;
            });

        $suffix = $dryRun ? ' (dry-run — nothing persisted)' : '';
        $this->components->info(
            "Scanned {$scanned} retained connect webhook(s); wrote/updated {$written} ".
            "payment_connected_accounts row(s); skipped {$skipped}.{$suffix}"
        );

        return self::SUCCESS;
    }
}
