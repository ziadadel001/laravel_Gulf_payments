<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Paymob;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * A STANDALONE provider for the Paymob driver, auto-registered by the main
 * PaymentsServiceProvider::registerGatewayProviders() ONLY when the
 * config('payments.gateways.paymob') block is present (config-gated) — an
 * integrator never wires it manually, and an install without the block never
 * loads it. Standalone registration remains possible but is not required.
 * Mirrors StripeServiceProvider exactly.
 *
 * Every binding reads config() at RESOLVE time, so a tenancy package can override
 * credentials per-request before the driver is built. There is NO SDK client to
 * bind — the driver rides Concerns\SendsHttpRequests (Laravel Http client) and
 * attaches `Authorization: Token {secret}` + base URL + timeout in its own http()
 * override.
 */
final class PaymobServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Typed, immutable config VO — built from config() at resolve time.
        $this->app->bind(PaymobConfig::class, static function (Application $app): PaymobConfig {
            $repo = $app->make('config');

            /** @var array<string, mixed> $config */
            $config = $repo->get('payments.gateways.paymob', []);

            return PaymobConfig::fromArray($config);
        });

        // Pure tuple -> PaymentStatus mapper (design §3). Owned by A1/Gateway
        // phase; referenced by FQCN so this binding stays lazy until resolved.
        $this->app->bind(PaymobStatusMapper::class, static fn (): PaymobStatusMapper => new PaymobStatusMapper);

        // HTTP-body -> package-exception mapper (design §3), mirroring
        // StripeErrorMapper's role.
        $this->app->bind(PaymobErrorMapper::class, static fn (): PaymobErrorMapper => new PaymobErrorMapper);

        // Legacy auth-token minter/cache — retrieve()/inquiry only (design §1a).
        $this->app->bind(PaymobAuthTokenProvider::class, static function (Application $app): PaymobAuthTokenProvider {
            return new PaymobAuthTokenProvider(
                $app->make(PaymobConfig::class),
                $app->make(CacheRepository::class),
            );
        });

        // Shared webhook/return parser (design §5). It verifies the HMAC (built
        // from the config's hmac_secret) and normalizes via the status mapper —
        // the (config, status) shape the package's make:gateway convention uses.
        // Owned by A1; referenced by FQCN so this binding is lazy.
        $this->app->bind(PaymobWebhookParser::class, static function (Application $app): PaymobWebhookParser {
            return new PaymobWebhookParser(
                $app->make(PaymobConfig::class),
                $app->make(PaymobStatusMapper::class),
            );
        });

        // The driver itself (design §3, §10). Owned by the Gateway phase;
        // referenced by FQCN — the binding never autoloads it until resolved.
        $this->app->bind(PaymobGateway::class, static function (Application $app): PaymobGateway {
            return new PaymobGateway(
                $app->make(PaymobConfig::class),
                $app->make(PaymobStatusMapper::class),
                $app->make(PaymobErrorMapper::class),
                $app->make(PaymobWebhookParser::class),
                $app->make(PaymobAuthTokenProvider::class),
            );
        });
    }
}
