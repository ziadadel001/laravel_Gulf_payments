<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tap;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * A STANDALONE provider for the Tap driver, AUTO-REGISTERED by the main
 * PaymentsServiceProvider::registerGatewayProviders() ONLY when the
 * config('payments.gateways.tap') block is present (config-gated) — an integrator
 * never wires it manually, and an install without the block never loads it (so a
 * Stripe-only, or any non-Tap, install is byte-identical). Mirrors
 * StripeServiceProvider / PaymobServiceProvider / TabbyServiceProvider.
 *
 * Every binding reads config() at RESOLVE time, so a tenancy package can override
 * credentials per-request before the driver is built. There is NO SDK client and NO
 * token provider to bind — the driver rides Concerns\SendsHttpRequests (Laravel HTTP
 * client) and attaches `Authorization: Bearer {secretKey}` + base URL + timeout in
 * its own http() override (single-scheme auth). Unlike Tabby, there is NO
 * PaymentRepository dependency — the browser return carries the gateway-side `tap_id`
 * on its query, so parseReturn() retrieves directly (design §3.6).
 */
final class TapServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Typed, immutable config VO — built from config() at resolve time.
        $this->app->bind(TapConfig::class, static function (Application $app): TapConfig {
            $repo = $app->make('config');

            /** @var array<string, mixed> $config */
            $config = $repo->get('payments.gateways.tap', []);

            return TapConfig::fromArray($config);
        });

        // The single case-folded status mapper (charge/authorize UPPERCASE enum,
        // design §3.5). Dependency-free; referenced by FQCN so this binding is lazy.
        $this->app->bind(TapStatusMapper::class, static fn (): TapStatusMapper => new TapStatusMapper);

        // HTTP 4xx / business-error → package-exception mapper (design §4/§8),
        // mirroring TabbyErrorMapper / PaymobErrorMapper. Dependency-free.
        $this->app->bind(TapErrorMapper::class, static fn (): TapErrorMapper => new TapErrorMapper);

        // Pure HMAC-SHA256 `hashstring` calculator over the config secret key (design
        // §5) — the PaymobHmac slot. Bound for symmetry/testability; the parser also
        // builds its own from the same config.
        $this->app->bind(TapHashstring::class, static function (Application $app): TapHashstring {
            return new TapHashstring($app->make(TapConfig::class)->secretKey);
        });

        // Shared webhook/return parser (design §5.4). It builds its own TapHashstring
        // from the config and normalizes via the status mapper — the (config, status)
        // shape the package's make:gateway convention uses; EventDedup is defaulted
        // inside the parser. Referenced by FQCN so this is lazy.
        $this->app->bind(TapWebhookParser::class, static function (Application $app): TapWebhookParser {
            return new TapWebhookParser(
                $app->make(TapConfig::class),
                $app->make(TapStatusMapper::class),
            );
        });

        // The driver itself (design §2, §3). No token provider (single-scheme Bearer),
        // NO PaymentRepository (the return carries the gateway-side tap_id, §3.6).
        // Referenced by FQCN — the binding never autoloads it until resolved.
        $this->app->bind(TapGateway::class, static function (Application $app): TapGateway {
            return new TapGateway(
                $app->make(TapConfig::class),
                $app->make(TapStatusMapper::class),
                $app->make(TapErrorMapper::class),
                $app->make(TapWebhookParser::class),
            );
        });
    }
}
