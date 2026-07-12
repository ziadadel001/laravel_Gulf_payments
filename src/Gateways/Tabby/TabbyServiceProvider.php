<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tabby;

use Gulf\Payments\Contracts\PaymentRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * A STANDALONE provider for the Tabby driver, AUTO-REGISTERED by the main
 * PaymentsServiceProvider::registerGatewayProviders() ONLY when the
 * config('payments.gateways.tabby') block is present (config-gated) — an integrator
 * never wires it manually, and an install without the block never loads it (so a
 * Stripe-only, or Stripe+Paymob+MyFatoorah, install is byte-identical). Mirrors
 * StripeServiceProvider / PaymobServiceProvider / MyFatoorahServiceProvider.
 *
 * Every binding reads config() at RESOLVE time, so a tenancy package can override
 * credentials per-request before the driver is built. There is NO SDK client to bind —
 * the driver rides Concerns\SendsHttpRequests (Laravel HTTP client) and attaches
 * `Authorization: Bearer {secretKey}` + base URL + timeout in its own http() override
 * (single-scheme auth, so no token provider is needed).
 */
final class TabbyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Typed, immutable config VO — built from config() at resolve time.
        $this->app->bind(TabbyConfig::class, static function (Application $app): TabbyConfig {
            $repo = $app->make('config');

            /** @var array<string, mixed> $config */
            $config = $repo->get('payments.gateways.tabby', []);

            return TabbyConfig::fromArray($config);
        });

        // The single case-folded status mapper (webhook lowercase vs REST UPPERCASE;
        // design §3.8). Dependency-free; referenced by FQCN so this binding is lazy.
        $this->app->bind(TabbyStatusMapper::class, static fn (): TabbyStatusMapper => new TabbyStatusMapper);

        // HTTP 4xx / business-error → package-exception mapper (design §3.6), mirroring
        // PaymobErrorMapper / MyFatoorahErrorMapper. Dependency-free.
        $this->app->bind(TabbyErrorMapper::class, static fn (): TabbyErrorMapper => new TabbyErrorMapper);

        // Pure static shared-secret header verifier over the config webhook pair (design
        // §5) — NOT an HMAC. Bound for symmetry/testability; the parser also builds its
        // own from the same config (the MyFatoorahHmac precedent).
        $this->app->bind(TabbyWebhookVerifier::class, static function (Application $app): TabbyWebhookVerifier {
            $config = $app->make(TabbyConfig::class);

            return new TabbyWebhookVerifier($config->webhookSecretHeader, $config->webhookSecret);
        });

        // Shared webhook/return parser (design §3.9, §5b). It builds its own
        // TabbyWebhookVerifier from the config and normalizes via the status mapper —
        // the (config, status) shape the package's make:gateway convention uses;
        // EventDedup is defaulted inside the parser. Referenced by FQCN so this is lazy.
        $this->app->bind(TabbyWebhookParser::class, static function (Application $app): TabbyWebhookParser {
            return new TabbyWebhookParser(
                $app->make(TabbyConfig::class),
                $app->make(TabbyStatusMapper::class),
            );
        });

        // The driver itself (design §2, §3). No token provider — single-scheme Bearer
        // auth. The PaymentRepository is container-resolved for the §3.7 Design A
        // return-channel ledger lookup (a read-only, driver-internal coupling).
        // Referenced by FQCN — the binding never autoloads it until resolved.
        $this->app->bind(TabbyGateway::class, static function (Application $app): TabbyGateway {
            return new TabbyGateway(
                $app->make(TabbyConfig::class),
                $app->make(TabbyStatusMapper::class),
                $app->make(TabbyErrorMapper::class),
                $app->make(TabbyWebhookParser::class),
                $app->make(PaymentRepository::class),
            );
        });
    }
}
