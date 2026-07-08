<?php

declare(strict_types=1);

namespace Gulf\Payments\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * `php artisan payments:webhook:listen` (WAVE3_BRIEF item F) — GUIDANCE ONLY.
 * Prints the exact `stripe listen` command, where the printed webhook signing
 * secret goes, and a replay curl — it NEVER spawns a tunnel/CLI process
 * itself. Owning ngrok/stripe-cli process lifecycle imports failure modes
 * (orphaned tunnels, credential handling) far outside this package's mandate
 * (explicitly rejected in FABLE_ROADMAP.md).
 */
final class WebhookListenCommand extends Command
{
    /** @var string */
    protected $signature = 'payments:webhook:listen
        {--gateway=stripe : Which gateway to print webhook guidance for}
        {--url= : Override the local app URL (defaults to config app.url)}';

    /** @var string */
    protected $description = 'Print webhook-tunnel guidance (stripe listen / secret placement / replay curl) — never spawns a process.';

    public function handle(ConfigRepository $config): int
    {
        $gatewayOption = $this->option('gateway');
        $gateway = is_string($gatewayOption) ? $gatewayOption : 'stripe';

        if ($gateway !== 'stripe') {
            $this->components->warn("No guidance is shipped for gateway [{$gateway}] yet — showing the Stripe example; the shape is the same for any {prefix}/{gateway} route.");
        }

        $prefix = (string) $config->get('payments.webhooks.prefix', 'payments/webhook');
        $appUrl = is_string($this->option('url')) && $this->option('url') !== ''
            ? (string) $this->option('url')
            : rtrim((string) $config->get('app.url', 'http://localhost'), '/');

        $localWebhookUrl = $appUrl.'/'.ltrim($prefix, '/').'/stripe';

        $this->components->info('This command never spawns a process — copy/paste the lines below yourself.');
        $this->newLine();

        $this->line('1) Forward Stripe events to your local app with the Stripe CLI:');
        $this->newLine();
        $this->line('    stripe listen --forward-to '.$localWebhookUrl);
        $this->newLine();

        $this->line('2) The CLI prints a webhook signing secret ("whsec_..."). Put it in your .env:');
        $this->newLine();
        $this->line('    STRIPE_WEBHOOK_SECRET=whsec_...');
        $this->newLine();

        $this->line('3) Trigger a test event:');
        $this->newLine();
        $this->line('    stripe trigger payment_intent.succeeded');
        $this->newLine();

        $this->line('4) Replay a specific event by id (useful for reproducing a bug without a live charge):');
        $this->newLine();
        $this->line('    stripe events resend evt_XXXXXXXXXXXXXXXXXXXXXXXX');
        $this->newLine();

        $this->line('   ...or replay the raw payload directly against your local route with curl (grab the payload');
        $this->line('   + Stripe-Signature header from the Stripe CLI/dashboard event detail):');
        $this->newLine();
        $this->line('    curl -X POST '.$localWebhookUrl.' \\');
        $this->line('      -H "Content-Type: application/json" \\');
        $this->line('      -H "Stripe-Signature: t=...,v1=..." \\');
        $this->line('      --data-binary @event-payload.json');
        $this->newLine();

        return self::SUCCESS;
    }
}
