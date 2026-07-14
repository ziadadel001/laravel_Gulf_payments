<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Aps;

use Gulf\Payments\Installer\AbstractGatewayInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallResult;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;

/**
 * The Amazon Payment Services (APS / ex-PayFort) gateway installer (design §10.3),
 * mirroring PayTabsInstaller / TapInstaller / TamaraInstaller.
 *
 * Notable shape:
 *  - composerRequires() is EMPTY — a zero-new-dependency driver (APS is HTTP-only; it rides
 *    Concerns\SendsHttpRequests and has NO SDK), so the SDK-check step is a no-op.
 *  - env markers  — the seven APS_* keys appended inside an idempotent block. The TWO
 *    phrases are the make-or-break: the REQUEST phrase signs OUTBOUND, the RESPONSE phrase
 *    verifies INBOUND — never swap them (the crossed-phrase symptom is message code 008).
 *  - opt-in stub  — the ONE POST-forwarding return controller + route (design §10.3),
 *    published only on `--stubs`. APS form-POSTs the browser back, so the stub route is POST
 *    (CSRF-exempt) and 302-forwards ALL posted fields verbatim (incl. `signature`) to the
 *    package's GET return route — lossless for the field-based signature.
 *  - notes        — the two-phrase pairing, the crossed-phrase 008 symptom, the SHA-Type
 *    match, the dashboard Feedback URLs, the post-redirect render caveat, minor-unit amounts,
 *    the full-only void, and the dashboard-gated test cards.
 *
 * (The gateway-agnostic `payments::post-redirect` view ships in the PACKAGE, not as a stub —
 * it renders any RedirectPost next-action and is always available, design §3.3.)
 */
final class ApsInstaller extends AbstractGatewayInstaller
{
    public function key(): string
    {
        return 'aps';
    }

    public function label(): string
    {
        return 'Amazon Payment Services (ex-PayFort — cards/mada, Egypt/UAE/KSA/GCC)';
    }

    public function hint(): string
    {
        return 'Form-POST hosted checkout — real auth-then-capture(partial), void(full), refunds, card 3DS, signed return + webhook.';
    }

    /**
     * Zero new composer dependencies — APS is HTTP-only (the Laravel HTTP client via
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
            'APS_ACCESS_CODE' => '',          // per-channel API access token (a BODY field, never a header)
            'APS_MERCHANT_IDENTIFIER' => '',  // merchant account id (a BODY field)
            'APS_SHA_REQUEST_PHRASE' => '',   // signs OUTBOUND (redirect fields + API bodies) — never swap with response
            'APS_SHA_RESPONSE_PHRASE' => '',  // verifies INBOUND (return + webhook)
            'APS_SHA_TYPE' => 'sha256',       // sha256 (default) | sha512 — MUST match the dashboard Security Settings
            'APS_TEST_MODE' => 'true',        // selects the sb… vs prod host pair
            'APS_DEFAULT_CUSTOMER_EMAIL' => '', // zero-code fallback (APS REQUIRES customer_email)
        ];
    }

    /**
     * @return InstallStub[]
     */
    public function stubs(): array
    {
        $dir = dirname(__DIR__, 3).'/stubs/aps';

        return [
            // The ONE opt-in POST-forwarding return controller (design §10.3): APS form-POSTs
            // the browser back, so this CSRF-exempt POST route 302-forwards every posted field
            // verbatim (incl. `signature`) to the package's GET return route, where
            // parseReturn() verifies + normalizes directly.
            new InstallStub(
                source: $dir.'/ApsReturnController.php.stub',
                destination: 'app/Http/Controllers/Payments/ApsReturnController.php',
                strategy: MergeStrategy::SkipIfExists,
            ),
            new InstallStub(
                source: $dir.'/routes-aps-return.php.stub',
                destination: 'routes/web.php',
                strategy: MergeStrategy::AppendMarkers,
                marker: 'gulf/payments:aps-return-route',
            ),
        ];
    }

    /**
     * @return string[]
     */
    public function postInstallNotes(): array
    {
        $prefix = trim((string) config('payments.webhooks.prefix', 'payments/webhook'), '/');
        $webhookRoute = '/'.$prefix.'/aps';
        $returnRoute = $webhookRoute.'/return';

        return [
            "ACTIVATE THIS GATEWAY: uncomment the 'aps' => [...] block in config/payments.php and point at least one flow at it ('gateway' => 'aps') — the gateway will NOT resolve until you do (an un-activated block yields an undefined-gateway error at runtime).",
            'Set APS_ACCESS_CODE + APS_MERCHANT_IDENTIFIER + APS_SHA_REQUEST_PHRASE + '.
                'APS_SHA_RESPONSE_PHRASE in your .env (dashboard → Merchant Management → Security Settings). '.
                'APS authenticates PER-MESSAGE — there is NO bearer token / auth header: the access_code + '.
                'merchant_identifier ride in every body and the signature proves possession of the phrase.',
            'THE TWO PHRASES ARE THE MAKE-OR-BREAK: the SHA REQUEST phrase signs everything you SEND (the '.
                'redirect field set + every maintenance body); the SHA RESPONSE phrase verifies everything APS '.
                'sends BACK (the browser return + the server notification). NEVER swap them — a crossed pairing '.
                'surfaces as APS message code 008 ("Signature mismatch") on the first call. APS_SHA_TYPE '.
                '(sha256 default | sha512) MUST match the dashboard Security Settings selection — a mismatch '.
                'rejects every message. This is plain SHA, NOT HMAC.',
            'Test-vs-live is the HOST PAIR, derived from APS_TEST_MODE (true → sbcheckout/sbpaymentservices; '.
                'false → checkout/paymentservices .payfort.com) plus your test-account credentials — there is no '.
                'key prefix and no flag param. APS_DEFAULT_CUSTOMER_EMAIL is the zero-code fallback APS requires '.
                'when a charge has no customer email.',
            'Run: php artisan migrate  (creates the payments ledger tables).',
            'THE FORM-POST REDIRECT: APS initiation returns NO GET URL — it returns a signed field set the '.
                'browser must FORM-POST to …/FortAPI/paymentPage. redirectUrl() alone is NOT enough. Render the '.
                'shipped `payments::post-redirect` view with $pending->action() (see docs/gateways/aps.md); it '.
                'auto-submits the hidden-input form. For an SPA, return {redirect_url, redirect_method, '.
                'redirect_params} from action->url/method/parameters and POST it client-side.',
            'Configure the dashboard Feedback URLs (Technical Settings): Direct Transaction Feedback → your '.
                'return stub URL (POST); Notification (server-to-server) → POST '.$webhookRoute.'. Both are '.
                'verified with the SHA RESPONSE phrase and collapse onto ONE dedupe slot.',
            'For the browser RETURN, enable config(\'payments.webhooks.return_url_enabled\') so GET '.$returnRoute.
                ' registers, and publish the opt-in POST-forwarding stub (`payments:install --gateway=aps '.
                '--stubs`) — APS form-POSTs the feedback, and the stub 302-forwards every field verbatim to that '.
                'GET route, where parseReturn() verifies + normalizes directly (the return is signed over its full '.
                'param set — no retrieve needed).',
            'Amounts are MINOR-UNIT integers (USD 10.00 → "1000", KWD 1.500 → "1500") — the OPPOSITE of the '.
                'aggregator drivers. Void is FULL-ONLY (VOID_AUTHORIZATION takes no amount; pre-capture, 7-day '.
                'window); reverse a captured charge via refund(). Captures are within 7 days of the authorization.',
            'Currency allow-list: gateways.aps.currencies is CONFIG DATA (AED/SAR/EGP/USD default) enforced as a '.
                'fast-fail before any build; it must match your APS account/channel (mada↔SAR etc. are '.
                'acquirer-enforced and gated here, never hardcoded).',
            'Test cards live in the APS docs / your test account (Visa 4005550000000001, 3DS Visa '.
                '4557012345678902, declined 4916783391760242, mada 5297410000000002, + KNET/NAPS/Benefit/STC '.
                'sets). The entire package test suite is Http::fake()-driven (no live APS).',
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

        // 3. migrations — none from APS; the payments ledger is core.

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

        // The four REQUIRED keys — the credentials + BOTH phrases (an empty phrase fails
        // the outbound build / the inbound verify CLOSED).
        return $this->envHasKey($env, 'APS_ACCESS_CODE')
            && $this->envHasKey($env, 'APS_MERCHANT_IDENTIFIER')
            && $this->envHasKey($env, 'APS_SHA_REQUEST_PHRASE')
            && $this->envHasKey($env, 'APS_SHA_RESPONSE_PHRASE');
    }
}
