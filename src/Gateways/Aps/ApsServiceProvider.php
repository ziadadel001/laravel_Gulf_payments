<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Aps;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * A STANDALONE provider for the Amazon Payment Services (APS / ex-PayFort) driver,
 * AUTO-REGISTERED by the main PaymentsServiceProvider ONLY when the
 * config('payments.gateways.aps') block is present (config-gated) — an integrator never
 * wires it manually, and an install without the block never loads it (so a Stripe-only, or
 * any non-APS, install is byte-identical). Mirrors PayTabsServiceProvider /
 * TapServiceProvider / TamaraServiceProvider.
 *
 * Every binding reads config() at RESOLVE time, so a tenancy package can override
 * credentials per-request before the driver is built. There is NO SDK client and NO token
 * provider to bind — APS authenticates PER-MESSAGE (no auth header): the driver rides
 * Concerns\SendsHttpRequests and attaches only the API base URL + timeout in its http()
 * override, and the signature (SHA REQUEST/RESPONSE phrases, via ApsSignature) proves
 * possession. Unlike Tabby, there is NO PaymentRepository dependency — the browser return
 * carries both gateway-side ids on its query, so parseReturn() normalizes directly (§4.5).
 */
final class ApsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Typed, immutable config VO — built from config() at resolve time. fromArray()
        // validates sha_type and derives the sandbox/prod host pair from test_mode.
        $this->app->bind(ApsConfig::class, static function (Application $app): ApsConfig {
            $repo = $app->make('config');

            /** @var array<string, mixed> $config */
            $config = $repo->get('payments.gateways.aps', []);

            return ApsConfig::fromArray($config);
        });

        // The single 2-digit → PaymentStatus mapper (response_code prefix wins, design §4.7).
        // Dependency-free; referenced by FQCN so this binding is lazy.
        $this->app->bind(ApsStatusMapper::class, static fn (): ApsStatusMapper => new ApsStatusMapper);

        // HTTP 4xx / 200-body-failure → package-exception mapper (design §8), incl. the
        // crossed-phrase 008 diagnosis. Dependency-free.
        $this->app->bind(ApsErrorMapper::class, static fn (): ApsErrorMapper => new ApsErrorMapper);

        // Pure TWO-PHRASE SHA signer/verifier over the config phrases (design §5) — the
        // PaymobHmac / PayTabsSignature slot. Bound for symmetry/testability; the parser and
        // the driver also build their own from the same config.
        $this->app->bind(ApsSignature::class, static function (Application $app): ApsSignature {
            $config = $app->make(ApsConfig::class);

            return new ApsSignature($config->shaRequestPhrase, $config->shaResponsePhrase, $config->shaType);
        });

        // Shared webhook/return parser (design §4.4/§4.5). It builds its own ApsSignature
        // from the config phrases and normalizes via the status mapper — the (config, status)
        // shape the package's make:gateway convention uses; EventDedup is defaulted inside
        // the parser. Referenced by FQCN so this is lazy.
        $this->app->bind(ApsWebhookParser::class, static function (Application $app): ApsWebhookParser {
            return new ApsWebhookParser(
                $app->make(ApsConfig::class),
                $app->make(ApsStatusMapper::class),
            );
        });

        // The driver itself (design §2, §3). No token provider (no auth header at all), NO
        // PaymentRepository (the return carries both gateway-side ids, §4.5). Referenced by
        // FQCN — the binding never autoloads it until resolved.
        $this->app->bind(ApsGateway::class, static function (Application $app): ApsGateway {
            return new ApsGateway(
                $app->make(ApsConfig::class),
                $app->make(ApsStatusMapper::class),
                $app->make(ApsErrorMapper::class),
                $app->make(ApsWebhookParser::class),
            );
        });
    }
}
