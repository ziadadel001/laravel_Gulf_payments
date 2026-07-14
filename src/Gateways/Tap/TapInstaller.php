<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tap;

use Gulf\Payments\Installer\AbstractGatewayInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallResult;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;

/**
 * The Tap gateway installer (design §8.3), mirroring TabbyInstaller / TamaraInstaller.
 *
 * Notable shape:
 *  - composerRequires() is EMPTY — a zero-new-dependency driver (Tap is HTTP-only,
 *    it rides Concerns\SendsHttpRequests), so there is no SDK to install and the
 *    SDK-check step is a no-op.
 *  - env markers  — the four TAP_* keys appended inside an idempotent block.
 *  - opt-in stub  — the ONE retrieve-confirmed return-forwarding controller + route
 *    (design §8.3), published only on `--stubs`; never scattered by a bare install.
 *  - notes        — the webhook post.url registration (per-charge OR global in the
 *    dashboard), the single sk_ key that both bearers AND signs the hashstring, the
 *    single-host / key-prefix environment model, the sandbox test cards, the return-
 *    route wiring, and the fill-the-defaults / amount-format Open Decisions — things
 *    the package cannot verify or configure remotely.
 *
 * Every step records onto the InstallResult and short-circuits under --dry-run.
 */
final class TapInstaller extends AbstractGatewayInstaller
{
    public function key(): string
    {
        return 'tap';
    }

    public function label(): string
    {
        return 'Tap Payments (KNET / mada / GCC cards / Apple Pay)';
    }

    public function hint(): string
    {
        return 'Hosted card checkout — real auth-then-capture, card 3DS, refunds, native idempotency, webhook + return confirmation.';
    }

    /**
     * Zero new composer dependencies — Tap is HTTP-only (the Laravel HTTP client via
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
            'TAP_SECRET_KEY' => '',   // sk_test_... (test) / sk_live_... (live) — same host, also signs the webhook hashstring
            'TAP_BASE_URL' => '',     // blank => https://api.tap.company (single host)
            'TAP_MERCHANT_ID' => '',  // OPTIONAL — marketplace/sub-merchant only
            'TAP_LANG_CODE' => '',    // blank => en (hosted-page language en|ar)
        ];
    }

    /**
     * @return InstallStub[]
     */
    public function stubs(): array
    {
        $dir = dirname(__DIR__, 3).'/stubs/tap';

        return [
            // The ONE opt-in return-forwarding controller (design §8.3): the browser
            // redirect is UNSIGNED, so parseReturn() performs the server-side
            // GET /v2/charges|/v2/authorize/{tap_id} confirmation and routes to the
            // app's own result page.
            new InstallStub(
                source: $dir.'/TapReturnController.php.stub',
                destination: 'app/Http/Controllers/Payments/TapReturnController.php',
                strategy: MergeStrategy::SkipIfExists,
            ),
            new InstallStub(
                source: $dir.'/routes-tap-return.php.stub',
                destination: 'routes/web.php',
                strategy: MergeStrategy::AppendMarkers,
                marker: 'gulf/payments:tap-return-route',
            ),
        ];
    }

    /**
     * @return string[]
     */
    public function postInstallNotes(): array
    {
        $prefix = trim((string) config('payments.webhooks.prefix', 'payments/webhook'), '/');
        $webhookRoute = '/'.$prefix.'/tap';
        $returnRoute = $webhookRoute.'/return';

        return [
            "ACTIVATE THIS GATEWAY: uncomment the 'tap' => [...] block in config/payments.php and point at least one flow at it ('gateway' => 'tap') — the gateway will NOT resolve until you do (an un-activated block yields an undefined-gateway error at runtime).",
            'Set TAP_SECRET_KEY in your .env. The SAME secret key (sk_test_... test / sk_live_... live) '.
                'both authenticates (Authorization: Bearer) AND signs the webhook hashstring — there is '.
                'deliberately NO separate webhook secret. Environment is the KEY PREFIX, not a flag: '.
                'sk_test_ selects sandbox, sk_live_ selects production, on the SINGLE host either way.',
            'Leave TAP_BASE_URL blank for the single Tap host (https://api.tap.company) — Tap has no '.
                'separate sandbox host; override only for a proxy/mock. TAP_MERCHANT_ID is OPTIONAL '.
                '(marketplace/sub-merchant only); TAP_LANG_CODE blank => en (the hosted-page language, en|ar).',
            'Run: php artisan migrate  (creates the payments ledger tables).',
            'Register the webhook post.url: the package sets it per-charge to '.
                'https://your-app'.$webhookRoute.' on every /v2/charges|/v2/authorize call, OR configure '.
                'it once globally in the Tap dashboard (Webhooks) to point at that URL. The hashstring is '.
                'verified with the SAME secret key (HMAC-SHA256 over an x_-labelled field concatenation, '.
                'per-currency decimal-formatted amount — an empty secret fails the webhook CLOSED).',
            'The package receives Tap webhooks at: POST '.$webhookRoute.' (verified by the hashstring header).',
            'For the browser return, Tap appends ?tap_id=... to your redirect.url; point it at: GET '.
                $returnRoute.' — and enable config(\'payments.webhooks.return_url_enabled\') so that route '.
                'registers. The return is UNSIGNED; parseReturn() confirms it with a server-side '.
                'GET /v2/charges|/v2/authorize/{tap_id} retrieve, collapsing onto the webhook\'s one dedupe slot.',
            'Currency allow-list + source: gateways.tap.currencies is CONFIG DATA (KWD/SAR/AED/BHD/OMR/QAR/'.
                'EGP/USD default) enforced as a fast-fail before any HTTP; the hosted page offers every enabled '.
                'method via source.id = src_all (KNET<->KWD, mada<->SAR locks are gated by the allow-list, never '.
                'hardcoded). Override source per-charge via ->withGatewayOptions([\'source\' => [...]]).',
            'Test credentials (sandbox sk_test_): KNET 8888880000000001 exp 09/30 PIN 1234; Visa '.
                '4508750015741019 (3DS); mada 4464040000000007; CVV 100 = MATCH. A card DECLINE is a 200 '.
                'charge with status DECLINED/FAILED (a clean decline), never a 4xx.',
            'Zero-code: fill the one-time gateways.tap.defaults block (customer_email, customer_phone, '.
                'source_id, three_d_secure, description, lang, post_url, auto) ONCE — the /v2/charges body needs '.
                'a customer phone + source the package\'s FlowContext does not carry — and pass real per-charge '.
                'data via ->withGatewayOptions([...]).',
            'Open Decisions to sandbox-verify before going live: the amount hashes at the currency\'s '.
                'ISO-4217 scale (KWD => x_amount3.000, SAR => x_amount2.00 — the empty gateway_reference LABEL is '.
                'kept); the GET /v2/authorize/{id} shape (cumulative captured + child charge id for multi-partial '.
                'capture); and transaction.created is Unix-milliseconds. See docs/gateways/tap.md.',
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

        // 3. migrations — none from Tap; the payments ledger is core.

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

        // The one REQUIRED key (base_url/merchant_id/lang_code are optional — blank => defaults).
        return $this->envHasKey($env, 'TAP_SECRET_KEY');
    }
}
