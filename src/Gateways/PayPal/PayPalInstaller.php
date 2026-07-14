<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\PayPal;

use Gulf\Payments\Installer\AbstractGatewayInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallResult;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;

/**
 * The PayPal (global — Orders v2 hosted approve-redirect) gateway installer (design §9.4),
 * mirroring FawryInstaller / ApsInstaller / TapInstaller.
 *
 * Notable shape:
 *  - composerRequires() is EMPTY — a zero-new-dependency driver. The OAuth token mint, the
 *    business calls, and the RSA webhook verify all ride the Laravel HTTP client + ext-openssl
 *    (guaranteed by the Laravel host) + core crc32(); there is NO PayPal SDK.
 *  - env markers  — the four PAYPAL_* keys appended inside an idempotent block. The credential is
 *    an OAuth client_id/secret exchanged for a cached Bearer token (there is no static key), and
 *    the webhook_id is the anti-replay anchor of BOTH verification paths — the webhook ingress
 *    fails CLOSED without it. base_url defaults to SANDBOX (money-safe).
 *  - opt-in stub  — the ONE return controller + route (design §9.4), published only on `--stubs`.
 *    PayPal's return is a GET carrying ?token={order id}; the stub forwards it to the package GET
 *    return route, where parseReturn() performs the server-side order GET (the return is unsigned;
 *    the token IS the order id, and the retrieve IS the integrity check).
 *  - notes        — create the webhook subscription + copy the Webhook ID, the REQUIRED queue
 *    worker (the approve→capture reactor is queued), the reconcile cadence, the return-route
 *    wiring, sandbox-vs-live hosts, the currency allow-list + HUF/TWD caveat, and the
 *    auto_authorise manual-capture opt-out.
 */
final class PayPalInstaller extends AbstractGatewayInstaller
{
    public function key(): string
    {
        return 'paypal';
    }

    public function label(): string
    {
        return 'PayPal (global — hosted approve-redirect, Orders v2)';
    }

    public function hint(): string
    {
        return 'Hosted approve-redirect on Orders v2 (create → approve → capture); OAuth Bearer token; the FIRST asymmetric (RSA/certificate) webhook verify.';
    }

    /**
     * Zero new composer dependencies — PayPal is HTTP-only (the Laravel HTTP client via
     * Concerns\SendsHttpRequests) + ext-openssl (guaranteed by the Laravel host) + core crc32();
     * there is NO vendor SDK.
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
            'PAYPAL_CLIENT_ID' => '',      // Developer Dashboard app (sandbox app for testing, live app for prod)
            'PAYPAL_CLIENT_SECRET' => '',  // exchanged for a cached ~9h Bearer token — there is NO static key
            'PAYPAL_WEBHOOK_ID' => '',     // the webhook SUBSCRIPTION id — the verify anchor; ingress fails closed without it
            'PAYPAL_BASE_URL' => '',       // blank => https://api-m.sandbox.paypal.com (sandbox); set api-m.paypal.com for live
        ];
    }

    /**
     * @return InstallStub[]
     */
    public function stubs(): array
    {
        $dir = dirname(__DIR__, 3).'/stubs/paypal';

        return [
            // The ONE opt-in return controller (design §9.4): PayPal redirects the browser back
            // with ?token={order id}; this route forwards the query verbatim to the package's GET
            // return route, where parseReturn() performs the server-side order GET (the return is
            // UNSIGNED — the retrieve IS the integrity check; the token IS the order id).
            new InstallStub(
                source: $dir.'/PayPalReturnController.php.stub',
                destination: 'app/Http/Controllers/Payments/PayPalReturnController.php',
                strategy: MergeStrategy::SkipIfExists,
            ),
            new InstallStub(
                source: $dir.'/routes-paypal-return.php.stub',
                destination: 'routes/web.php',
                strategy: MergeStrategy::AppendMarkers,
                marker: 'gulf/payments:paypal-return-route',
            ),
        ];
    }

    /**
     * @return string[]
     */
    public function postInstallNotes(): array
    {
        $prefix = trim((string) config('payments.webhooks.prefix', 'payments/webhook'), '/');
        $webhookRoute = '/'.$prefix.'/paypal';
        $returnRoute = $webhookRoute.'/return';

        return [
            "ACTIVATE THIS GATEWAY: uncomment the 'paypal' => [...] block in config/payments.php and point at least one flow at it ('gateway' => 'paypal') — the gateway will NOT resolve until you do (an un-activated block yields an undefined-gateway error at runtime).",
            'Set PAYPAL_CLIENT_ID + PAYPAL_CLIENT_SECRET in your .env (Developer Dashboard → your app → '.
                'API credentials). These are the OAuth client_credentials pair — the package exchanges them for '.
                'a cached, short-lived Bearer access token (there is NO static key, and the id/secret NEVER '.
                'travel on a business call). Sandbox and live are DISTINCT apps (there is no test_mode flag).',
            'CREATE THE WEBHOOK SUBSCRIPTION and copy its Webhook ID into PAYPAL_WEBHOOK_ID: Developer '.
                'Dashboard → your app → Webhooks → Add, point it at '.$webhookRoute.' and subscribe '.
                'CHECKOUT.ORDER.APPROVED, CHECKOUT.ORDER.COMPLETED, PAYMENT.CAPTURE.* and PAYMENT.AUTHORIZATION.*. '.
                'The Webhook ID is the anti-replay anchor of BOTH verification paths (it is INSIDE the signed '.
                'message AND the verify-webhook-signature body) — the webhook ingress fails CLOSED without it.',
            'THE WEBHOOK VERIFY IS ASYMMETRIC (RSA/certificate), NOT HMAC — there is no shared secret. The '.
                'driver self-verifies offline (CRC32 of the raw body + SHA256withRSA against the cert at the '.
                'host-pinned PAYPAL-CERT-URL, cached) and falls back to the authenticated '.
                'POST /v1/notifications/verify-webhook-signature when it cannot produce a confident local verdict. '.
                'Zero new Composer dependencies (ext-openssl + core crc32()).',
            'RUN A QUEUE WORKER (php artisan queue:work) — the approve→capture step is a QUEUED reactor: an '.
                'approved PayPal order is NEVER captured by PayPal on its own; the package reacts to '.
                'CHECKOUT.ORDER.APPROVED by calling POST /v2/checkout/orders/{id}/capture (or /authorize, per the '.
                'order intent). Without a worker, capture waits for the reconcile sweep.',
            'Run: php artisan migrate  (creates the payments ledger tables).',
            'Schedule ReconcilePendingPayments (≤ every 10 minutes) — the capture / lost-webhook backstop: a '.
                'CREATED PayPal order lives only ~3h before approval expires, so a stuck row must be re-polled.',
            'SANDBOX BY DEFAULT (money-safe): a blank PAYPAL_BASE_URL uses https://api-m.sandbox.paypal.com. '.
                'Going live REQUIRES an explicit PAYPAL_BASE_URL=https://api-m.paypal.com with LIVE-app credentials '.
                '(sandbox credentials only work on the sandbox host). A developer account ships a Personal buyer + '.
                'Business seller pair (Testing Tools → Sandbox Accounts) — use the buyer to drive the approval page.',
            'For the browser RETURN, enable config(\'payments.webhooks.return_url_enabled\') so GET '.$returnRoute.
                ' registers, and publish the opt-in return stub (`payments:install --gateway=paypal --stubs`). '.
                'PayPal redirects with ?token={order id}; the return is UNSIGNED, so parseReturn() performs a '.
                'server-side GET /v2/checkout/orders/{token} (the retrieve IS the integrity check) and collapses '.
                'onto the webhook dedupe slot. PayerID is never trusted.',
            'Currency: the allow-list defaults to USD/EUR/GBP/CAD/AUD/JPY (config DATA, fast-fail before any '.
                'HTTP). HUF and TWD are deliberately EXCLUDED — PayPal treats them as zero-decimal while ISO-4217 '.
                'says 2dp; if you enable one, the driver rejects a sub-unit amount LOUD (it never silently rounds). '.
                'Amounts are MAJOR-unit decimal strings ("100.00" USD, "500" JPY).',
            'Manual capture: set PAYPAL_AUTO_AUTHORISE=false ONLY if you capture yourself — the default (on) is '.
                'what makes the zero-code hosted flow work; an approved order left un-captured wedges at APPROVED.',
        ];
    }

    public function install(InstallContext $ctx): InstallResult
    {
        $result = new InstallResult;

        // 1. env markers (idempotent, --dry-run aware).
        $this->appendEnvKeys($ctx, $result);

        // 2. SDK check — none: composerRequires() is empty, so this is a no-op.
        $this->ensureComposerPackages($ctx, $result);

        // 3. migrations — none from PayPal; the payments ledger is core.

        // 4. Stubs are OPT-IN and are NOT published by default install(); the command publishes
        //    them only when explicitly requested (--stubs).

        foreach ($this->postInstallNotes() as $note) {
            $result->addNote($note);
        }

        return $result;
    }

    public function isInstalled(InstallContext $ctx): bool
    {
        $env = $ctx->files->exists($ctx->envPath) ? $ctx->files->get($ctx->envPath) : '';

        // The three REQUIRED keys — the OAuth pair + the webhook subscription id (an empty
        // webhook_id fails the webhook verify CLOSED).
        return $this->envHasKey($env, 'PAYPAL_CLIENT_ID')
            && $this->envHasKey($env, 'PAYPAL_CLIENT_SECRET')
            && $this->envHasKey($env, 'PAYPAL_WEBHOOK_ID');
    }
}
