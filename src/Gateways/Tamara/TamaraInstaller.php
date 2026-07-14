<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tamara;

use Gulf\Payments\Installer\AbstractGatewayInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallResult;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;

/**
 * The Tamara gateway installer (design §8.3), mirroring TabbyInstaller /
 * MyFatoorahInstaller / PaymobInstaller.
 *
 * Notable shape:
 *  - composerRequires() is EMPTY — a zero-new-dependency driver (the HS256 JWT
 *    verify is hand-rolled); the driver rides Concerns\SendsHttpRequests, so there
 *    is no SDK to install and the SDK-check step is a no-op.
 *  - env markers  — the four TAMARA_* keys appended inside an idempotent block.
 *  - opt-in stub  — the ONE retrieve-confirmed return-forwarding controller + route
 *    (design §6.3), published only on `--stubs`; never scattered by a bare install.
 *  - notes        — the things the package cannot verify or configure remotely: the
 *    webhook registration (order_approved MANDATORY), the QUEUE WORKER requirement
 *    (the authorise reactor is queued), the Authorization-header deployment caveat
 *    (the tamaraToken JWT is header-only), the ≤10-minute reconcile scheduler cadence,
 *    the per-region base URL + sandbox default, the auto_authorise choice, and the
 *    test identity / approval-rate / amount-format sandbox-verify notes.
 *
 * Every step records onto the InstallResult and short-circuits under --dry-run.
 */
final class TamaraInstaller extends AbstractGatewayInstaller
{
    public function key(): string
    {
        return 'tamara';
    }

    public function label(): string
    {
        return 'Tamara (BNPL — KSA / UAE / Bahrain / Kuwait / Oman)';
    }

    public function hint(): string
    {
        return 'Buy-now-pay-later — hosted checkout, webhook-driven authorise, manual capture, cancel-as-void, post-capture refund.';
    }

    /**
     * Zero new composer dependencies — the driver uses the Laravel HTTP client via
     * Concerns\SendsHttpRequests, and the HS256 JWT verify is hand-rolled (no
     * firebase/php-jwt).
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
            'TAMARA_API_TOKEN' => '',            // Bearer on every call — Partners Portal → API Token
            'TAMARA_NOTIFICATION_TOKEN' => '',   // the HS256 secret Tamara signs the webhook tamaraToken JWT with
            'TAMARA_BASE_URL' => '',             // blank => https://api-sandbox.tamara.co (prod: https://api.tamara.co)
            'TAMARA_AUTO_AUTHORISE' => 'true',   // the DEFAULT — react to order_approved by calling POST /orders/{id}/authorise (needs a queue worker). Set false to disable.
        ];
    }

    /**
     * @return InstallStub[]
     */
    public function stubs(): array
    {
        $dir = dirname(__DIR__, 3).'/stubs/tamara';

        return [
            // The ONE opt-in return-forwarding controller (design §6.3): the browser
            // redirect is UNSIGNED, so parseReturn() performs the server-side
            // GET /orders/{id} confirmation and routes to the app's own result page.
            new InstallStub(
                source: $dir.'/TamaraReturnController.php.stub',
                destination: 'app/Http/Controllers/Payments/TamaraReturnController.php',
                strategy: MergeStrategy::SkipIfExists,
            ),
            new InstallStub(
                source: $dir.'/routes-tamara-return.php.stub',
                destination: 'routes/web.php',
                strategy: MergeStrategy::AppendMarkers,
                marker: 'gulf/payments:tamara-return-route',
            ),
        ];
    }

    /**
     * @return string[]
     */
    public function postInstallNotes(): array
    {
        $prefix = trim((string) config('payments.webhooks.prefix', 'payments/webhook'), '/');
        $webhookRoute = '/'.$prefix.'/tamara';
        $returnRoute = $webhookRoute.'/return';

        return [
            "ACTIVATE THIS GATEWAY: uncomment the 'tamara' => [...] block in config/payments.php and point at least one flow at it ('gateway' => 'tamara') — the gateway will NOT resolve until you do (an un-activated block yields an undefined-gateway error at runtime).",
            'Set TAMARA_API_TOKEN and TAMARA_NOTIFICATION_TOKEN in your .env. Both are issued in '.
                'the Tamara Partners Portal: the API Token is the Bearer on every REST call; the '.
                'Notification Token is the HS256 secret Tamara signs every webhook\'s tamaraToken JWT with.',
            'Environment IS the host (there is deliberately NO test_mode flag). Leave TAMARA_BASE_URL '.
                'blank for the SANDBOX default (https://api-sandbox.tamara.co); set it to '.
                'https://api.tamara.co CONSCIOUSLY for production. Tamara serves all 5 GCC markets '.
                '(SAR / AED / BHD / KWD / OMR) from the one host.',
            'REGISTER the webhook (Partners Portal, or POST /webhooks) pointing at: POST '.$webhookRoute.
                ' — and subscribe the order lifecycle events. order_approved is MANDATORY: it is what '.
                'drives the merchant-authorise reactor; without it an order wedges at "approved" and '.
                'EXPIRES after 72h, uncapturable. Verification is a hand-rolled HS256 JWT (the '.
                'tamaraToken) signed with your Notification Token — NOT a flat HMAC.',
            'A QUEUE WORKER is REQUIRED. The post-approval authorise step (POST /orders/{id}/authorise) '.
                'runs from a QUEUED listener (Listeners\\AuthorizeApprovedOrder) in reaction to the '.
                'order_approved webhook. Without a running worker (php artisan queue:work) the authorise '.
                'is deferred to the reconcile sweep — run a worker in production so orders authorise in '.
                'seconds, not on the next sweep.',
            'PRESERVE THE Authorization HEADER at your web server. The tamaraToken JWT arrives ONLY in '.
                '`Authorization: Bearer <jwt>` (the query-param copy never reaches the parser). Apache '.
                'strips Authorization by default under CGI/FastCGI — set `CGIPassAuth On` (or '.
                '`SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1`) so verification does not '.
                'fail-closed on a missing signature.',
            'SCHEDULE ReconcilePendingPayments at most every 10 minutes '.
                '($schedule->job(new \\Gulf\\Payments\\Jobs\\ReconcilePendingPayments)->everyTenMinutes()). '.
                'It is the authorise / decline / expire backstop: it re-triggers a stuck authorise, '.
                'detects the 72h approved→expired deadline (the one new state-machine edge), and picks up '.
                'declined/expired checkouts (order_declined / order_expired webhooks are unconfirmed — '.
                'never rely on them).',
            'auto_authorise defaults TRUE (the installer writes TAMARA_AUTO_AUTHORISE=true; a blank value also resolves true) — the package reacts to '.
                'order_approved by calling POST /orders/{id}/authorise for you. Set it false ONLY if you '.
                'enabled Tamara\'s merchant-side auto-authorisation, or you authorise manually — remember '.
                'an un-authorised order expires at 72h.',
            'Run: php artisan migrate  (creates the payments ledger tables).',
            'The package receives Tamara webhooks at: POST '.$webhookRoute.' (verified by the tamaraToken JWT).',
            'For the browser return, point Tamara\'s merchant_url success/failure/cancel at: GET '.$returnRoute.
                ' — and enable config(\'payments.webhooks.return_url_enabled\') so that route registers. The '.
                'return is UNSIGNED; parseReturn() confirms it with a server-side GET /orders/{id} retrieve '.
                '(recovering the order by ?order_id or the baked ?tamara_ref). The webhook stays authoritative.',
            'Sandbox test identity: consumer email otp.success@tamara.ai, phone 500000001 (per the Tamara '.
                'test-credentials docs). Fill the one-time gateways.tamara.defaults block (phone_number is '.
                'REQUIRED by Tamara and the FlowContext carries none; consumer_email, shipping_address, '.
                'locale, item_name, ...) ONCE, and pass real per-charge buyer/address data via '.
                '->withGatewayOptions([...]) — placeholder data raises Tamara\'s decline rate.',
            'VERIFY against your sandbox before production (Open Decisions §15): the amount wire format '.
                '(the driver emits the exact-scale string "300.00"/"12.500"; Tamara documents a JSON '.
                'number), the capture shipping_info shape, and whether Tamara appends order_id to the '.
                'merchant_url redirects (the driver bakes tamara_ref= as a belt-and-braces fallback).',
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

        // 3. migrations — none from Tamara; the payments ledger is core.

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

        // The two REQUIRED keys (base_url + auto_authorise are optional — blank => defaults).
        foreach (['TAMARA_API_TOKEN', 'TAMARA_NOTIFICATION_TOKEN'] as $key) {
            if (! $this->envHasKey($env, $key)) {
                return false;
            }
        }

        return true;
    }
}
