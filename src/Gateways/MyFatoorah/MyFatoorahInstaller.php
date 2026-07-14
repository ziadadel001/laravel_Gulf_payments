<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\MyFatoorah;

use Gulf\Payments\Installer\AbstractGatewayInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallResult;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;

/**
 * The MyFatoorah gateway installer (design §7), mirroring PaymobInstaller.
 *
 * Notable shape:
 *  - composerRequires() is EMPTY — a zero-new-dependency driver (like Paymob);
 *    the driver rides Concerns\SendsHttpRequests, so there is no SDK to install
 *    and the SDK-check step is a no-op.
 *  - env markers  — the three MYFATOORAH_* keys appended inside an idempotent
 *    block.
 *  - opt-in stub  — the ONE retrieve-confirmed return-forwarding controller +
 *    route (design §7), published only on `--stubs`; never scattered by a bare
 *    install.
 *  - notes        — the portal Webhook V2 + secret setup, the CallBackUrl/ErrorUrl
 *    limits, the country-scoped token + per-country base-URL table, the sandbox
 *    self-registration, the "one refund request at a time" v2 warning, and the
 *    Open-Decision-1 "verify the HMAC field order against your sandbox" caveat
 *    (things the package cannot verify or configure remotely).
 *
 * Every step records onto the InstallResult and short-circuits under --dry-run.
 */
final class MyFatoorahInstaller extends AbstractGatewayInstaller
{
    public function key(): string
    {
        return 'myfatoorah';
    }

    public function label(): string
    {
        return 'MyFatoorah (Kuwait / GCC / MENA)';
    }

    public function hint(): string
    {
        return 'KNET, mada, cards, Apple Pay — hosted checkout, refunds, webhook/return confirmation.';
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
            'MYFATOORAH_API_TOKEN' => '',      // Bearer; country-scoped — must match MYFATOORAH_BASE_URL's country
            'MYFATOORAH_WEBHOOK_SECRET' => '', // portal -> Integration Settings -> Webhook Settings (V2; mandatory)
            'MYFATOORAH_BASE_URL' => '',       // blank => https://apitest.myfatoorah.com (SANDBOX)
        ];
    }

    /**
     * @return InstallStub[]
     */
    public function stubs(): array
    {
        $dir = dirname(__DIR__, 3).'/stubs/myfatoorah';

        return [
            // The ONE opt-in return-forwarding controller (design §7): the browser
            // redirect is UNSIGNED, so parseReturn() performs the server-side
            // GetPaymentStatus confirmation and routes to the app's own result page.
            new InstallStub(
                source: $dir.'/MyFatoorahReturnController.php.stub',
                destination: 'app/Http/Controllers/Payments/MyFatoorahReturnController.php',
                strategy: MergeStrategy::SkipIfExists,
            ),
            new InstallStub(
                source: $dir.'/routes-myfatoorah-return.php.stub',
                destination: 'routes/web.php',
                strategy: MergeStrategy::AppendMarkers,
                marker: 'gulf/payments:myfatoorah-return-route',
            ),
        ];
    }

    /**
     * @return string[]
     */
    public function postInstallNotes(): array
    {
        $prefix = trim((string) config('payments.webhooks.prefix', 'payments/webhook'), '/');
        $webhookRoute = '/'.$prefix.'/myfatoorah';
        $returnRoute = $webhookRoute.'/return';

        return [
            "ACTIVATE THIS GATEWAY: uncomment the 'myfatoorah' => [...] block in config/payments.php and point at least one flow at it ('gateway' => 'myfatoorah') — the gateway will NOT resolve until you do (an un-activated block yields an undefined-gateway error at runtime).",
            'Set MYFATOORAH_API_TOKEN and MYFATOORAH_WEBHOOK_SECRET in your .env. The API token '.
                'lives in the MyFatoorah portal -> Integration Settings -> API Key (max 5 keys/account).',
            'The API token is COUNTRY-SCOPED and MUST match MYFATOORAH_BASE_URL. Leave MYFATOORAH_BASE_URL '.
                'blank for the SANDBOX (https://apitest.myfatoorah.com), or set a live host: '.
                'KWT/BHR/JOR/OMN https://api.myfatoorah.com, UAE https://api-ae.myfatoorah.com, '.
                'KSA https://api-sa.myfatoorah.com, QAT https://api-qa.myfatoorah.com, '.
                'EGY https://api-eg.myfatoorah.com. Sandbox is a DIFFERENT HOST — test vs live is the token AND the URL.',
            'Enable Webhook V2 in the portal -> Integration Settings -> Webhook Settings, set the secret '.
                'into MYFATOORAH_WEBHOOK_SECRET (mandatory for V2 signing — callbacks are unverifiable without it), '.
                'pick the PAYMENT_STATUS_CHANGED + REFUND_STATUS_CHANGED events, and set retries (max 5 / delay max 180s).',
            'Run: php artisan migrate  (creates the payments ledger tables).',
            'The package sets the per-request WebhookUrl to: POST '.$webhookRoute.
                ' — but the portal Webhook V2 feature must still be ON for events to be signed and delivered.',
            'Point the MyFatoorah CallBackUrl AND ErrorUrl at: GET '.$returnRoute.
                ' — and enable config(\'payments.webhooks.return_url_enabled\') so that route registers. '.
                'These URLs must be <= 254 chars and cannot be localhost (use a tunnel in dev).',
            'Sandbox: self-register a demo merchant at https://registertest.myfatoorah.com/en/ (choose Kuwait, '.
                'skip bank details) for your own test token, or use the shared public sandbox token from the docs.',
            'Refunds have NO idempotency on v2 — MyFatoorah warns "send one refund request each time to avoid '.
                'duplicate partial refunds". The package ledger/dedup layer is the guard; do not retry a refund blindly.',
            'VERIFY the HMAC field order against your MyFatoorah sandbox before production: capture a real signed '.
                'PAYMENT_STATUS_CHANGED delivery (portal test/resend) and confirm it matches '.
                'MyFatoorahHmac::PAYMENT_FIELDS. The docs publish two conflicting lists (Open Decision 1) — the '.
                'per-event 5-field list is the working assumption; pinning it is a one-const change if the sandbox disagrees.',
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

        // 3. migrations — none from MyFatoorah; the payments ledger is core.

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

        // The two REQUIRED keys (base_url is optional — blank => sandbox).
        foreach (['MYFATOORAH_API_TOKEN', 'MYFATOORAH_WEBHOOK_SECRET'] as $key) {
            if (! $this->envHasKey($env, $key)) {
                return false;
            }
        }

        return true;
    }
}
