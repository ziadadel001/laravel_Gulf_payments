<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Stripe;

use Gulf\Payments\Installer\AbstractGatewayInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallResult;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;

/**
 * The Stripe gateway installer (SPEC §7.3).
 *
 * Declares Stripe's install metadata and performs the exact, idempotent steps:
 *  1. env markers  — append missing STRIPE_* keys inside a marker block;
 *  2. SDK check    — present → ok; missing → INSTRUCT the composer line (the
 *     command layer confirms+shells only in an interactive local run; CI /
 *     non-interactive always instructs, never shells);
 *  3. migrations   — none (the payments ledger is core);
 *  4. opt-in stubs — a thin webhook controller + route fragment, only when the
 *     operator asks for them (SkipIfExists / AppendMarkers so re-runs no-op).
 *
 * Every step records onto the InstallResult and short-circuits under --dry-run,
 * so `payments:install --dry-run` writes nothing and a re-run reports no
 * changes.
 */
final class StripeInstaller extends AbstractGatewayInstaller
{
    public function key(): string
    {
        return 'stripe';
    }

    public function label(): string
    {
        return 'Stripe';
    }

    public function hint(): string
    {
        return 'Cards, 3-D Secure, hosted checkout, holds and deposits.';
    }

    /**
     * @return array<string, string>
     */
    public function composerRequires(): array
    {
        return ['stripe/stripe-php' => '^16.0'];
    }

    /**
     * @return array<string, string>
     */
    public function envKeys(): array
    {
        return [
            'STRIPE_SECRET' => '',
            'STRIPE_KEY' => '',
            'STRIPE_WEBHOOK_SECRET' => '',
        ];
    }

    /**
     * @return InstallStub[]
     */
    public function stubs(): array
    {
        $dir = dirname(__DIR__, 3).'/stubs/stripe';

        return [
            new InstallStub(
                source: $dir.'/StripeWebhookController.php.stub',
                destination: 'app/Http/Controllers/Payments/StripeWebhookController.php',
                strategy: MergeStrategy::SkipIfExists,
            ),
            new InstallStub(
                source: $dir.'/routes-stripe.php.stub',
                destination: 'routes/web.php',
                strategy: MergeStrategy::AppendMarkers,
                marker: 'gulf/payments:stripe-webhook-route',
            ),
        ];
    }

    /**
     * @return string[]
     */
    public function postInstallNotes(): array
    {
        return [
            'Set STRIPE_SECRET, STRIPE_KEY and STRIPE_WEBHOOK_SECRET in your .env.',
            'Run: php artisan migrate  (creates the payments ledger tables).',
            'Point your Stripe webhook at: POST /payments/webhook/stripe',
            'Copy the endpoint signing secret into STRIPE_WEBHOOK_SECRET.',
        ];
    }

    public function install(InstallContext $ctx): InstallResult
    {
        $result = new InstallResult;

        // 1. env markers (idempotent, --dry-run aware).
        $this->appendEnvKeys($ctx, $result);

        // 2. SDK check — instruct or (interactively) prompt; never shells here.
        $sdkPresent = $this->ensureComposerPackages($ctx, $result);

        if ($sdkPresent) {
            $result->addNote('stripe/stripe-php is already installed.');
        }

        // 3. migrations — none from Stripe; the payments ledger is core.

        // 4. Stubs are OPT-IN and are NOT published by default install(); the
        //    command publishes them only when explicitly requested. install()
        //    keeps the always-safe core steps so a bare `payments:install` never
        //    scatters controllers into an app that did not ask for them.

        foreach ($this->postInstallNotes() as $note) {
            $result->addNote($note);
        }

        return $result;
    }

    public function isInstalled(InstallContext $ctx): bool
    {
        if (! $this->packageInstalled('stripe/stripe-php')) {
            return false;
        }

        $env = $ctx->files->exists($ctx->envPath) ? $ctx->files->get($ctx->envPath) : '';

        foreach (array_keys($this->envKeys()) as $key) {
            if (! $this->envHasKey($env, $key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Publish the opt-in stubs. Kept separate from install() so a team opts in
     * deliberately; idempotent via the stub strategies.
     */
    public function publishStubs(InstallContext $ctx, InstallResult $result): void
    {
        foreach ($this->stubs() as $stub) {
            $this->publishStub($ctx, $result, $stub);
        }
    }
}
