<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Paymob;

use Gulf\Payments\Installer\AbstractGatewayInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallResult;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;

/**
 * The Paymob gateway installer (design §9), mirroring StripeInstaller.
 *
 * Notable shape:
 *  - composerRequires() is EMPTY — a zero-new-dependency driver (a first); the
 *    driver rides Concerns\SendsHttpRequests, so there is no SDK to install and
 *    the SDK-check step is a no-op.
 *  - env markers  — the six PAYMOB_* keys appended inside an idempotent block.
 *  - opt-in stub  — the ONE return-forwarding controller + route (design §7),
 *    published only on `--stubs`; never scattered by a bare install.
 *  - notes        — where the HMAC secret lives, Integration-ID / Auth-Cap setup,
 *    the non-card/wallet dashboard-callback requirement, and the four region base
 *    URLs (things the package cannot verify or configure remotely).
 *
 * Every step records onto the InstallResult and short-circuits under --dry-run.
 */
final class PaymobInstaller extends AbstractGatewayInstaller
{
    public function key(): string
    {
        return 'paymob';
    }

    public function label(): string
    {
        return 'Paymob (Egypt / KSA / UAE / Oman)';
    }

    public function hint(): string
    {
        return 'MENA cards, mobile wallets, BNPL — hosted checkout, refunds, capture/void.';
    }

    /**
     * Zero new composer dependencies — the driver uses the Laravel HTTP client
     * via Concerns\SendsHttpRequests, not a vendor SDK.
     *
     * @return array<string, string>
     */
    public function composerRequires(): array
    {
        return [];
    }

    /**
     * @return array<string, string>
     */
    public function envKeys(): array
    {
        return [
            'PAYMOB_SECRET_KEY' => '',        // sk_test_/sk_live_ — intention + refund/void/capture
            'PAYMOB_PUBLIC_KEY' => '',        // pk_ — checkout URL only
            'PAYMOB_API_KEY' => '',           // LEGACY — retrieve()/inquiry only; optional
            'PAYMOB_HMAC_SECRET' => '',       // Dashboard -> Developers -> Webhooks
            'PAYMOB_INTEGRATION_CARD' => '',  // int; the default payment_methods entry
            'PAYMOB_INTEGRATION_WALLET' => '', // optional; appended when set
            'PAYMOB_BASE_URL' => '',          // region base URL; blank => https://accept.paymob.com (EG)
        ];
    }

    /**
     * @return InstallStub[]
     */
    public function stubs(): array
    {
        $dir = dirname(__DIR__, 3).'/stubs/paymob';

        return [
            // The ONE opt-in return-forwarding controller (design §7): verifies the
            // Paymob browser-redirect query and routes to the app's own result page.
            new InstallStub(
                source: $dir.'/PaymobReturnController.php.stub',
                destination: 'app/Http/Controllers/Payments/PaymobReturnController.php',
                strategy: MergeStrategy::SkipIfExists,
            ),
            new InstallStub(
                source: $dir.'/routes-paymob-return.php.stub',
                destination: 'routes/web.php',
                strategy: MergeStrategy::AppendMarkers,
                marker: 'gulf/payments:paymob-return-route',
            ),
        ];
    }

    /**
     * @return string[]
     */
    public function postInstallNotes(): array
    {
        $prefix = trim((string) config('payments.webhooks.prefix', 'payments/webhook'), '/');
        $callbackRoute = '/'.$prefix.'/paymob';
        $returnRoute = $callbackRoute.'/return';

        return [
            "ACTIVATE THIS GATEWAY: uncomment the 'paymob' => [...] block in config/payments.php and point at least one flow at it ('gateway' => 'paymob') — the gateway will NOT resolve until you do (an un-activated block yields an undefined-gateway error at runtime).",
            'Set PAYMOB_SECRET_KEY, PAYMOB_PUBLIC_KEY and PAYMOB_HMAC_SECRET in your .env. '.
                'PAYMOB_API_KEY (legacy) is optional and only powers retrieve()/reconcile.',
            'Set PAYMOB_INTEGRATION_CARD (and optionally PAYMOB_INTEGRATION_WALLET) to the numeric '.
                'Integration IDs from Paymob Dashboard -> Developers -> Payment Integrations.',
            'The HMAC secret lives in Paymob Dashboard -> Developers -> Webhooks — copy it into '.
                'PAYMOB_HMAC_SECRET (callbacks are unverifiable without it).',
            'Run: php artisan migrate  (creates the payments ledger tables).',
            'In the Paymob dashboard set the Transaction Processed CALLBACK to: POST '.$callbackRoute,
            'In the Paymob dashboard set the Redirection URL to: GET '.$returnRoute.
                ' — and enable config(\'payments.webhooks.return_url_enabled\') so that route registers.',
            'Wallet / BNPL / Apple Pay Integration IDs ignore the per-request callback URLs: '.
                'configure their callback + redirection URLs ONCE on the Integration ID in the '.
                'Paymob dashboard (a merchant-setup requirement the package cannot set remotely).',
            'Two-step Auth/Cap is a dashboard Integration-ID property, not an API flag: configure a '.
                'card Integration ID as "Auth/Cap" to land RequiresCapture, then use capture()/void().',
            'Region IS the base URL (test vs live is the KEYS, not the URL). Leave PAYMOB_BASE_URL '.
                'blank for Egypt (https://accept.paymob.com), or set it: KSA https://ksa.paymob.com, '.
                'UAE https://uae.paymob.com, Oman https://oman.paymob.com.',
        ];
    }

    public function install(InstallContext $ctx): InstallResult
    {
        $result = new InstallResult;

        // 1. env markers (idempotent, --dry-run aware).
        $this->appendEnvKeys($ctx, $result);

        // 2. SDK check — none: composerRequires() is empty, so this is a no-op
        //    that simply confirms there is nothing to install.
        $this->ensureComposerPackages($ctx, $result);

        // 3. migrations — none from Paymob; the payments ledger is core.

        // 4. Stubs are OPT-IN and are NOT published by default install(); the
        //    command publishes them only when explicitly requested (--stubs).

        foreach ($this->postInstallNotes() as $note) {
            $result->addNote($note);
        }

        return $result;
    }

    public function isInstalled(InstallContext $ctx): bool
    {
        $env = $ctx->files->exists($ctx->envPath) ? $ctx->files->get($ctx->envPath) : '';

        // The four REQUIRED keys (api_key + wallet + base_url are optional).
        foreach (['PAYMOB_SECRET_KEY', 'PAYMOB_PUBLIC_KEY', 'PAYMOB_HMAC_SECRET', 'PAYMOB_INTEGRATION_CARD'] as $key) {
            if (! $this->envHasKey($env, $key)) {
                return false;
            }
        }

        return true;
    }
}
