<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Fawry;

use Gulf\Payments\Installer\AbstractGatewayInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallResult;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;

/**
 * The Fawry / FawryPay (Egypt) gateway installer (design §8.3), mirroring ApsInstaller /
 * TapInstaller / PayTabsInstaller.
 *
 * Notable shape:
 *  - composerRequires() is EMPTY — a zero-new-dependency driver (Fawry is HTTP-only; it rides
 *    Concerns\SendsHttpRequests and has NO SDK), so the SDK-check step is a no-op.
 *  - env markers  — the three FAWRY_* keys appended inside an idempotent block. THE SIGNATURE
 *    IS THE AUTH: there is NO bearer token — the secure_key SUFFIXES every request/webhook
 *    signature (a PLAIN SHA-256, NOT HMAC), and the base URL defaults to STAGING (money-safe).
 *  - opt-in stub  — the ONE POST-forwarding return controller + route (design §8.3), published
 *    only on `--stubs`. Fawry redirects the browser back with a ChargeResponse; the stub route
 *    is POST (CSRF-exempt) and forwards the fields to the package's GET return route, where
 *    parseReturn() retrieve-confirms (the redirect signature layout is unpublished).
 *  - notes        — the plain-SHA-not-HMAC verify, the PayAtFawry pending model, the
 *    staging-default host, EGP-only, the webhook + return wiring, and test data.
 *
 * (The gateway-agnostic `payments::post-redirect` view ships in the PACKAGE, not as a stub — it
 * renders the CARD branch's RedirectPost next-action and is always available, design §0.2.)
 */
final class FawryInstaller extends AbstractGatewayInstaller
{
    public function key(): string
    {
        return 'fawry';
    }

    public function label(): string
    {
        return 'Fawry / FawryPay (Egypt — cards, wallets, PayAtFawry cash)';
    }

    public function hint(): string
    {
        return 'Hosted card page + mobile wallets + the PayAtFawry reference-code cash model; plain-SHA (not HMAC) signed webhook + retrieve-confirmed return.';
    }

    /**
     * Zero new composer dependencies — Fawry is HTTP-only (the Laravel HTTP client via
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
            'FAWRY_MERCHANT_CODE' => '',   // your merchant account code (a body field, never a header)
            'FAWRY_SECURE_KEY' => '',      // the merchant secure hash key — server-side only, SUFFIXES every signature
            'FAWRY_BASE_URL' => '',        // blank => staging (atfawry.fawrystaging.com); prod = https://www.atfawry.com
        ];
    }

    /**
     * @return InstallStub[]
     */
    public function stubs(): array
    {
        $dir = dirname(__DIR__, 3).'/stubs/fawry';

        return [
            // The ONE opt-in POST-forwarding return controller (design §8.3): Fawry redirects
            // the browser back with the ChargeResponse fields; this CSRF-exempt POST route
            // forwards them verbatim to the package's GET return route, where parseReturn()
            // retrieve-confirms via Status V2 (the redirect signature layout is unpublished).
            new InstallStub(
                source: $dir.'/FawryReturnController.php.stub',
                destination: 'app/Http/Controllers/Payments/FawryReturnController.php',
                strategy: MergeStrategy::SkipIfExists,
            ),
            new InstallStub(
                source: $dir.'/routes-fawry-return.php.stub',
                destination: 'routes/web.php',
                strategy: MergeStrategy::AppendMarkers,
                marker: 'gulf/payments:fawry-return-route',
            ),
        ];
    }

    /**
     * @return string[]
     */
    public function postInstallNotes(): array
    {
        $prefix = trim((string) config('payments.webhooks.prefix', 'payments/webhook'), '/');
        $webhookRoute = '/'.$prefix.'/fawry';
        $returnRoute = $webhookRoute.'/return';

        return [
            "ACTIVATE THIS GATEWAY: uncomment the 'fawry' => [...] block in config/payments.php and point at least one flow at it ('gateway' => 'fawry') — the gateway will NOT resolve until you do (an un-activated block yields an undefined-gateway error at runtime).",
            'Set FAWRY_MERCHANT_CODE + FAWRY_SECURE_KEY in your .env (from your Fawry onboarding pack). '.
                'THE SIGNATURE IS THE AUTH — there is NO bearer token / auth header: the merchant_code rides '.
                'in every body and the secure_key (the "merchant secure hash key") SUFFIXES every request and '.
                'the webhook signature.',
            'THE WEBHOOK VERIFY IS PLAIN SHA-256, NOT HMAC: Fawry concatenates the secure_key INTO the hashed '.
                'string — hash(\'sha256\', field-concatenation . secure_key) — it does NOT key an HMAC. Reaching '.
                'for hash_hmac rejects every real webhook. The Notification V2 messageSignature is a BODY FIELD '.
                '(not a header). An empty FAWRY_SECURE_KEY fails every signature and the webhook CLOSED.',
            'THE PayAtFawry PENDING MODEL: a PayAtFawry checkout returns NO redirect — the row sits at '.
                '`processing` (legitimately, for DAYS) and the customer pays cash against '.
                '$pending->result()->raw->get(\'referenceNumber\') at any Fawry outlet/ATM/app; the Notification '.
                'V2 webhook flips it to PAID. Show the referenceNumber to the customer and schedule '.
                'ReconcilePendingPayments (it polls Status V2 and NEVER abandons the pending row).',
            'Run: php artisan migrate  (creates the payments ledger tables).',
            'STAGING BY DEFAULT (money-safe): a blank FAWRY_BASE_URL uses the staging host '.
                '(https://atfawry.fawrystaging.com). Going live REQUIRES an explicit '.
                'FAWRY_BASE_URL=https://www.atfawry.com (confirm the production host against your onboarding '.
                'pack). Staging credentials only work on the staging host.',
            'Register your callback (Notification V2) URL in the Fawry dashboard → POST '.$webhookRoute.
                ' (or rely on the per-order orderWebHookUrl the driver sends). The webhook is verified with '.
                'the SAME secure_key via plain SHA-256.',
            'For the browser RETURN (the hosted CARD page), enable config(\'payments.webhooks.return_url_enabled\') '.
                'so GET '.$returnRoute.' registers, and publish the opt-in POST-forwarding stub '.
                '(`payments:install --gateway=fawry --stubs`). The redirect signature layout is unpublished, so '.
                'parseReturn() retrieve-confirms via Status V2 and collapses onto the webhook dedupe slot.',
            'THE CARD PAGE IS A FORM-POST: a CARD checkout returns a RedirectPost action, not a GET URL — render '.
                'the shipped `payments::post-redirect` view with $pending->action() (redirectUrl() alone is NOT '.
                'enough). For an SPA, POST action->parameters to action->url client-side.',
            'Currency: EGP only (Fawry is Egypt-domestic) — gateways.fawry.currencies is config DATA enforced as '.
                'a fast-fail before any build. Amounts are MAJOR-unit 2dp EGP strings ("250.00"), never piasters.',
            'Sandbox credentials and the PayAtFawry pay-simulation come from Fawry onboarding, not the public '.
                'portal. The entire package test suite is Http::fake()-driven (no live Fawry).',
        ];
    }

    public function install(InstallContext $ctx): InstallResult
    {
        $result = new InstallResult;

        // 1. env markers (idempotent, --dry-run aware).
        $this->appendEnvKeys($ctx, $result);

        // 2. SDK check — none: composerRequires() is empty, so this is a no-op that simply
        //    confirms there is nothing to install.
        $this->ensureComposerPackages($ctx, $result);

        // 3. migrations — none from Fawry; the payments ledger is core.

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

        // The two REQUIRED keys — the merchant code + the secure_key (an empty secure_key fails
        // every signature and the webhook verify CLOSED).
        return $this->envHasKey($env, 'FAWRY_MERCHANT_CODE')
            && $this->envHasKey($env, 'FAWRY_SECURE_KEY');
    }
}
