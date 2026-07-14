<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tabby;

use Gulf\Payments\Installer\AbstractGatewayInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallResult;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;

/**
 * The Tabby gateway installer (design §7), mirroring MyFatoorahInstaller / PaymobInstaller.
 *
 * Notable shape:
 *  - composerRequires() is EMPTY — a zero-new-dependency driver (like Paymob /
 *    MyFatoorah); the driver rides Concerns\SendsHttpRequests, so there is no SDK to
 *    install and the SDK-check step is a no-op.
 *  - env markers  — the five TABBY_* keys appended inside an idempotent block.
 *  - opt-in stub  — the ONE retrieve-confirmed return-forwarding controller + route
 *    (design §7), published only on `--stubs`; never scattered by a bare install.
 *  - notes        — the API webhook registration (POST /api/v1/webhooks with the chosen
 *    header + X-Merchant-Code), the per-region base-URL table, the test credentials, the
 *    merchant_urls query-preservation caveat (Open Decision 1), and the fill-the-defaults
 *    guidance — things the package cannot verify or configure remotely.
 *
 * Every step records onto the InstallResult and short-circuits under --dry-run.
 */
final class TabbyInstaller extends AbstractGatewayInstaller
{
    public function key(): string
    {
        return 'tabby';
    }

    public function label(): string
    {
        return 'Tabby (BNPL — KSA / UAE / Kuwait)';
    }

    public function hint(): string
    {
        return 'Buy-now-pay-later — hosted checkout, manual capture on fulfillment, close-as-void, refund-post-close.';
    }

    /**
     * Zero new composer dependencies — the driver uses the Laravel HTTP client via
     * Concerns\SendsHttpRequests, not a vendor SDK.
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
            'TABBY_SECRET_KEY' => '',            // sk_test_... (test) / sk_live_... (live) — same host
            'TABBY_MERCHANT_CODE' => '',         // issued by your Tabby account manager
            'TABBY_WEBHOOK_SECRET' => '',        // YOU generate this random value; register it with Tabby
            'TABBY_WEBHOOK_SECRET_HEADER' => '', // blank => X-Tabby-Webhook-Secret (must match registration)
            'TABBY_BASE_URL' => '',              // blank => https://api.tabby.ai (KSA: https://api.tabby.sa)
        ];
    }

    /**
     * @return InstallStub[]
     */
    public function stubs(): array
    {
        $dir = dirname(__DIR__, 3).'/stubs/tabby';

        return [
            // The ONE opt-in return-forwarding controller (design §7): the browser
            // redirect is UNSIGNED, so parseReturn() performs the server-side
            // GET /payments/{id} confirmation and routes to the app's own result page.
            new InstallStub(
                source: $dir.'/TabbyReturnController.php.stub',
                destination: 'app/Http/Controllers/Payments/TabbyReturnController.php',
                strategy: MergeStrategy::SkipIfExists,
            ),
            new InstallStub(
                source: $dir.'/routes-tabby-return.php.stub',
                destination: 'routes/web.php',
                strategy: MergeStrategy::AppendMarkers,
                marker: 'gulf/payments:tabby-return-route',
            ),
        ];
    }

    /**
     * @return string[]
     */
    public function postInstallNotes(): array
    {
        $prefix = trim((string) config('payments.webhooks.prefix', 'payments/webhook'), '/');
        $webhookRoute = '/'.$prefix.'/tabby';
        $returnRoute = $webhookRoute.'/return';

        return [
            "ACTIVATE THIS GATEWAY: uncomment the 'tabby' => [...] block in config/payments.php and point at least one flow at it ('gateway' => 'tabby') — the gateway will NOT resolve until you do (an un-activated block yields an undefined-gateway error at runtime).",
            'Set TABBY_SECRET_KEY and TABBY_MERCHANT_CODE in your .env. The secret key '.
                '(sk_test_... test / sk_live_... live — SAME host either way) is your Tabby dashboard API key; '.
                'the merchant_code is issued by your Tabby account manager (there is no self-serve way to generate it).',
            'Region IS the base URL (test vs live is the KEY prefix, not the URL). Leave TABBY_BASE_URL '.
                'blank for UAE/Kuwait (https://api.tabby.ai), or set KSA: https://api.tabby.sa.',
            'Generate a long random TABBY_WEBHOOK_SECRET yourself, then REGISTER the webhook with Tabby: '.
                'POST https://api.tabby.ai/api/v1/webhooks with headers Authorization: Bearer <secret_key> AND '.
                'X-Merchant-Code: <merchant_code>, body {"url":"https://your-app'.$webhookRoute.'","header":{"title":'.
                '"X-Tabby-Webhook-Secret","value":"<your TABBY_WEBHOOK_SECRET>"}}. The registered header.title/value '.
                'MUST equal TABBY_WEBHOOK_SECRET_HEADER/TABBY_WEBHOOK_SECRET (blank title => X-Tabby-Webhook-Secret). '.
                'Verification is a STATIC shared-secret header compare, NOT an HMAC.',
            'Webhooks are registered per merchant_code + environment: a test key (sk_test_) registers test-payment '.
                'webhooks, a production key (sk_live_/sk_) production ones — up to 4 per merchant_code + key pair. The '.
                'webhook URL must be HTTPS and non-local (use a tunnel in dev).',
            'Run: php artisan migrate  (creates the payments ledger tables).',
            'The package receives Tabby webhooks at: POST '.$webhookRoute.' (verified by the static header).',
            'For the browser return, point Tabby\'s merchant_urls at: GET '.$returnRoute.
                ' — and enable config(\'payments.webhooks.return_url_enabled\') so that route registers. The return is '.
                'UNSIGNED; parseReturn() confirms it with a server-side GET /payments/{id} retrieve (Tabby\'s own rule: '.
                'never trust the redirect/query params).',
            'Test credentials: OTP 8888 on the hosted page; the buyer EMAIL selects the branch — otp.success@tabby.ai '.
                '(approve) vs otp.rejected@tabby.ai (reject); the ...0002-suffixed test phone simulates a '.
                'background pre-scoring rejection. A rejected checkout is a CLEAN decline (200 + status rejected), never an error.',
            'The checkout body requires buyer/order/history/shipping data the package\'s FlowContext does not carry: '.
                'fill the one-time gateways.tabby.defaults block (buyer_email, buyer_phone, shipping, registered_since, '.
                'loyalty_level, item_title, item_category, lang) ONCE, and pass real per-charge approval-rate data via '.
                '->withGatewayOptions([...]) — placeholder data raises the decline rate.',
            'VERIFY the merchant_urls query-param preservation against your Tabby sandbox before production (Open '.
                'Decision 1): the return channel bakes tabby_ref= onto the redirect URLs. If Tabby strips merchant '.
                'query params on the redirect, the return route degrades to UX-only and the webhook stays authoritative '.
                '(no code change needed) — capture a real hosted-flow round trip to confirm.',
        ];
    }

    public function install(InstallContext $ctx): InstallResult
    {
        $result = new InstallResult;

        // 1. env markers (idempotent, --dry-run aware).
        $this->appendEnvKeys($ctx, $result);

        // 2. SDK check — none: composerRequires() is empty, so this is a no-op that
        //    simply confirms there is nothing to install.
        $this->ensureComposerPackages($ctx, $result);

        // 3. migrations — none from Tabby; the payments ledger is core.

        // 4. Stubs are OPT-IN and are NOT published by default install(); the command
        //    publishes them only when explicitly requested (--stubs).

        foreach ($this->postInstallNotes() as $note) {
            $result->addNote($note);
        }

        return $result;
    }

    public function isInstalled(InstallContext $ctx): bool
    {
        $env = $ctx->files->exists($ctx->envPath) ? $ctx->files->get($ctx->envPath) : '';

        // The three REQUIRED keys (secret_header + base_url are optional — blank => defaults).
        foreach (['TABBY_SECRET_KEY', 'TABBY_MERCHANT_CODE', 'TABBY_WEBHOOK_SECRET'] as $key) {
            if (! $this->envHasKey($env, $key)) {
                return false;
            }
        }

        return true;
    }
}
