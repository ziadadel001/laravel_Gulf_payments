<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\PayTabs;

use Gulf\Payments\Installer\AbstractGatewayInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallResult;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;

/**
 * The PayTabs gateway installer (design §8.3), mirroring TapInstaller / TamaraInstaller.
 *
 * Notable shape:
 *  - composerRequires() is EMPTY — a zero-new-dependency driver (PayTabs is HTTP-only,
 *    it rides Concerns\SendsHttpRequests), so there is no SDK to install and the
 *    SDK-check step is a no-op.
 *  - env markers  — the four PAYTABS_* keys appended inside an idempotent block.
 *  - opt-in stub  — the ONE POST-forwarding return controller + route (design §8.3),
 *    published only on `--stubs`. PayTabs POSTs the browser back (form-encoded), so the
 *    stub route is POST (CSRF-exempt) and 302-forwards ALL posted fields verbatim (incl.
 *    `signature`) to the package's GET return route — lossless for the sorted-query
 *    signature (the pre-image is field-based).
 *  - notes        — the region-host / profile / key three-way pairing, the HTTPS-callback
 *    rule, the IPN 5× retries, the return-route wiring, and the dashboard-gated test
 *    cards — things the package cannot verify or configure remotely.
 *
 * Every step records onto the InstallResult and short-circuits under --dry-run.
 */
final class PayTabsInstaller extends AbstractGatewayInstaller
{
    public function key(): string
    {
        return 'paytabs';
    }

    public function label(): string
    {
        return 'PayTabs (mada / cards — KSA / UAE / Egypt / GCC)';
    }

    public function hint(): string
    {
        return 'Hosted card checkout — real auth-then-capture(partial), void, refunds, card 3DS, webhook + return confirmation.';
    }

    /**
     * Zero new composer dependencies — PayTabs is HTTP-only (the Laravel HTTP client via
     * Concerns\SendsHttpRequests), not a vendor SDK.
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
            'PAYTABS_PROFILE_ID' => '', // body field on every call (a test profile => sandbox; SAME host)
            'PAYTABS_SERVER_KEY' => '', // RAW authorization header + signs BOTH verification channels
            'PAYTABS_CLIENT_KEY' => '', // OPTIONAL — client-side SDKs only; never used by this driver
            'PAYTABS_BASE_URL' => '',   // REQUIRED — region host, NO default (secure.paytabs.sa | .com | secure-egypt.paytabs.com | secure-global.paytabs.com)
        ];
    }

    /**
     * @return InstallStub[]
     */
    public function stubs(): array
    {
        $dir = dirname(__DIR__, 3).'/stubs/paytabs';

        return [
            // The ONE opt-in POST-forwarding return controller (design §8.3): PayTabs
            // POSTs the browser back (form-encoded), so this CSRF-exempt POST route
            // 302-forwards every posted field verbatim (incl. `signature`) to the
            // package's GET return route, where parseReturn() verifies + retrieve-confirms.
            new InstallStub(
                source: $dir.'/PayTabsReturnController.php.stub',
                destination: 'app/Http/Controllers/Payments/PayTabsReturnController.php',
                strategy: MergeStrategy::SkipIfExists,
            ),
            new InstallStub(
                source: $dir.'/routes-paytabs-return.php.stub',
                destination: 'routes/web.php',
                strategy: MergeStrategy::AppendMarkers,
                marker: 'gulf/payments:paytabs-return-route',
            ),
        ];
    }

    /**
     * @return string[]
     */
    public function postInstallNotes(): array
    {
        $prefix = trim((string) config('payments.webhooks.prefix', 'payments/webhook'), '/');
        $webhookRoute = '/'.$prefix.'/paytabs';
        $returnRoute = $webhookRoute.'/return';

        return [
            "ACTIVATE THIS GATEWAY: uncomment the 'paytabs' => [...] block in config/payments.php and point at least one flow at it ('gateway' => 'paytabs') — the gateway will NOT resolve until you do (an un-activated block yields an undefined-gateway error at runtime).",
            'Set PAYTABS_PROFILE_ID + PAYTABS_SERVER_KEY + PAYTABS_BASE_URL in your .env. The '.
                'profile_id, the server_key, AND the region base_url must ALL belong to the SAME profile — '.
                'a region mismatch surfaces as PayTabs\' opaque "(E): Authentication failed. Check profile ID '.
                'and authentication header". Test-vs-live is the PROFILE (a test profile_id + its Server Key) '.
                'on the SAME host — there is no sandbox subdomain and no test_mode flag.',
            'PAYTABS_BASE_URL is REQUIRED (no default): https://secure.paytabs.sa (KSA) | '.
                'https://secure.paytabs.com (UAE) | https://secure-egypt.paytabs.com (Egypt) | '.
                'https://secure-global.paytabs.com (Global). The profile_id + server_key are SCOPED to it. '.
                'PAYTABS_CLIENT_KEY is OPTIONAL (client-side SDKs only) — this server-to-server driver never uses it.',
            'Auth is the RAW Server Key in the `authorization` header (NOT Bearer) + profile_id in every body. '.
                'The SAME Server Key signs BOTH verification channels — the raw-body `Signature` header on the '.
                'IPN and the sorted-querystring `signature` field on the browser return — there is deliberately '.
                'NO separate webhook secret (an empty server_key fails BOTH channels CLOSED).',
            'Run: php artisan migrate  (creates the payments ledger tables).',
            'The package receives PayTabs IPNs at: POST '.$webhookRoute.' (verified by the `Signature` header). '.
                'The driver sets this per-charge as the `callback` on every /payment/request, OR configure it '.
                'once in the dashboard (Developers → Payment Notification). The callback URL MUST be HTTPS or '.
                'PayTabs sends an EMPTY body; PayTabs retries the IPN up to 5× until it gets a 200.',
            'For the browser RETURN, PayTabs POSTs the customer back (form-encoded, camelCase fields incl. '.
                '`signature`) to your `return` URL. Enable config(\'payments.webhooks.return_url_enabled\') so '.
                'GET '.$returnRoute.' registers, and publish the opt-in POST-forwarding stub '.
                '(`payments:install --gateway=paytabs --stubs`) — it 302-forwards the POST to that GET route '.
                'verbatim. parseReturn() verifies the sorted-query signature THEN retrieve-confirms via '.
                'POST /payment/query, collapsing onto the webhook\'s one dedupe slot.',
            'Currency allow-list: gateways.paytabs.currencies is CONFIG DATA (SAR/AED/EGP/USD default) enforced '.
                'as a fast-fail before any HTTP; it must match your profile\'s region (mada↔SAR / KNET↔KWD locks '.
                'are acquirer-enforced and gated here, never hardcoded).',
            'Test cards live in the merchant DASHBOARD (Developers → Testing → Test Cards) — PayTabs gates the '.
                'exact PANs behind login (no Amex test cards); the test hosted page also offers authorize/reject '.
                'simulation buttons. The entire package test suite is Http::fake()-driven (no live PayTabs).',
            'Zero-code: PayTabs\' create body is the LIGHTEST of the seven drivers (customer_details is OPTIONAL '.
                '— the hosted page collects what it needs). Fill the one-time gateways.paytabs.defaults block '.
                '(customer_email, cart_description, paypage_lang, callback_url, hide_shipping, tran_class) ONCE, '.
                'and pass real per-charge data via ->withGatewayOptions([...]).',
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

        // 3. migrations — none from PayTabs; the payments ledger is core.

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

        // The three REQUIRED keys (client_key is optional).
        return $this->envHasKey($env, 'PAYTABS_PROFILE_ID')
            && $this->envHasKey($env, 'PAYTABS_SERVER_KEY')
            && $this->envHasKey($env, 'PAYTABS_BASE_URL');
    }
}
