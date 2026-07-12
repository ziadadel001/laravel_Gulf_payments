<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\PayTabs;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * A STANDALONE provider for the PayTabs driver, AUTO-REGISTERED by the main
 * PaymentsServiceProvider::registerGatewayProviders() ONLY when the
 * config('payments.gateways.paytabs') block is present (config-gated) — an
 * integrator never wires it manually, and an install without the block never loads
 * it (so a Stripe-only, or any non-PayTabs, install is byte-identical). Mirrors
 * TapServiceProvider / TamaraServiceProvider / TabbyServiceProvider.
 *
 * Every binding reads config() at RESOLVE time, so a tenancy package can override
 * credentials per-request before the driver is built. There is NO SDK client and NO
 * token provider to bind — the driver rides Concerns\SendsHttpRequests (Laravel HTTP
 * client) and attaches the RAW `authorization` header (the Server Key, NOT Bearer) +
 * base URL + timeout in its own http() override. Unlike Tabby, there is NO
 * PaymentRepository dependency — the browser return carries the gateway-side tranRef
 * on its query, so parseReturn() retrieves directly (design §3.6).
 */
final class PayTabsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Typed, immutable config VO — built from config() at resolve time.
        $this->app->bind(PayTabsConfig::class, static function (Application $app): PayTabsConfig {
            $repo = $app->make('config');

            /** @var array<string, mixed> $config */
            $config = $repo->get('payments.gateways.paytabs', []);

            return PayTabsConfig::fromArray($config);
        });

        // The single case-folded status mapper (response_status × tran_type, design
        // §3.7). Dependency-free; referenced by FQCN so this binding is lazy.
        $this->app->bind(PayTabsStatusMapper::class, static fn (): PayTabsStatusMapper => new PayTabsStatusMapper);

        // HTTP 4xx / 200-body-decline → package-exception mapper (design §3.8),
        // mirroring TapErrorMapper / TabbyErrorMapper. Dependency-free.
        $this->app->bind(PayTabsErrorMapper::class, static fn (): PayTabsErrorMapper => new PayTabsErrorMapper);

        // Pure TWO-scheme HMAC-SHA256 verifier over the config Server Key (design §5) —
        // the PaymobHmac slot. Bound for symmetry/testability; the parser also builds
        // its own from the same config.
        $this->app->bind(PayTabsSignature::class, static function (Application $app): PayTabsSignature {
            return new PayTabsSignature($app->make(PayTabsConfig::class)->serverKey);
        });

        // Shared webhook/return parser (design §5.4). It builds its own PayTabsSignature
        // from config->serverKey and normalizes via the status mapper — the
        // (config, status) shape the package's make:gateway convention uses; EventDedup
        // is defaulted inside the parser. Referenced by FQCN so this is lazy.
        $this->app->bind(PayTabsWebhookParser::class, static function (Application $app): PayTabsWebhookParser {
            return new PayTabsWebhookParser(
                $app->make(PayTabsConfig::class),
                $app->make(PayTabsStatusMapper::class),
            );
        });

        // The driver itself (design §2, §3). No token provider (RAW authorization
        // header), NO PaymentRepository (the return carries the gateway-side tranRef,
        // §3.6). Referenced by FQCN — the binding never autoloads it until resolved.
        $this->app->bind(PayTabsGateway::class, static function (Application $app): PayTabsGateway {
            return new PayTabsGateway(
                $app->make(PayTabsConfig::class),
                $app->make(PayTabsStatusMapper::class),
                $app->make(PayTabsErrorMapper::class),
                $app->make(PayTabsWebhookParser::class),
            );
        });
    }
}
