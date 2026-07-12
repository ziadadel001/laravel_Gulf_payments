<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\MyFatoorah;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * A STANDALONE provider for the MyFatoorah driver, AUTO-REGISTERED by the main
 * PaymentsServiceProvider::registerGatewayProviders() ONLY when the
 * config('payments.gateways.myfatoorah') block is present (config-gated) — an
 * integrator never wires it manually, and an install without the block never
 * loads it (so a Stripe-only, or Stripe+Paymob, install is byte-identical).
 * Mirrors StripeServiceProvider / PaymobServiceProvider.
 *
 * Every binding reads config() at RESOLVE time, so a tenancy package can override
 * credentials per-request before the driver is built. There is NO SDK client to
 * bind — the driver rides Concerns\SendsHttpRequests (Laravel Http client) and
 * attaches `Authorization: Bearer {apiToken}` + base URL + timeout in its own
 * http() override (single-scheme auth, so no token provider is needed).
 */
final class MyFatoorahServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Typed, immutable config VO — built from config() at resolve time.
        $this->app->bind(MyFatoorahConfig::class, static function (Application $app): MyFatoorahConfig {
            $repo = $app->make('config');

            /** @var array<string, mixed> $config */
            $config = $repo->get('payments.gateways.myfatoorah', []);

            return MyFatoorahConfig::fromArray($config);
        });

        // Pure signer/verifier over the portal webhook secret (design §5). The
        // single source of truth for MyFatoorah-Signature integrity; also signs
        // the test-suite fixtures. Dependency-free.
        $this->app->bind(MyFatoorahHmac::class, static function (Application $app): MyFatoorahHmac {
            return new MyFatoorahHmac($app->make(MyFatoorahConfig::class)->webhookSecret);
        });

        // The two-vocabulary status mapper (webhook vs REST; design §3.7). Owned
        // by A1; referenced by FQCN so this binding stays lazy until resolved.
        $this->app->bind(MyFatoorahStatusMapper::class, static fn (): MyFatoorahStatusMapper => new MyFatoorahStatusMapper);

        // HTTP + envelope (2xx IsSuccess=false) -> package-exception mapper
        // (design §3.6), mirroring PaymobErrorMapper's role. Owned by A1.
        $this->app->bind(MyFatoorahErrorMapper::class, static fn (): MyFatoorahErrorMapper => new MyFatoorahErrorMapper);

        // Shared webhook/return parser (design §3.4, §3.5, §5b). It builds its own
        // MyFatoorahHmac from the config's webhook_secret and normalizes via the
        // status mapper — the (config, status) shape the package's make:gateway
        // convention uses; EventDedup is defaulted inside the parser. Owned by A1;
        // referenced by FQCN so this binding is lazy.
        $this->app->bind(MyFatoorahWebhookParser::class, static function (Application $app): MyFatoorahWebhookParser {
            return new MyFatoorahWebhookParser(
                $app->make(MyFatoorahConfig::class),
                $app->make(MyFatoorahStatusMapper::class),
            );
        });

        // The driver itself (design §2, §3). No token provider — single-scheme
        // Bearer auth. Owned by the Gateway phase; referenced by FQCN — the
        // binding never autoloads it until resolved.
        $this->app->bind(MyFatoorahGateway::class, static function (Application $app): MyFatoorahGateway {
            return new MyFatoorahGateway(
                $app->make(MyFatoorahConfig::class),
                $app->make(MyFatoorahStatusMapper::class),
                $app->make(MyFatoorahErrorMapper::class),
                $app->make(MyFatoorahWebhookParser::class),
            );
        });
    }
}
