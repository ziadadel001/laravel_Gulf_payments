<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Fawry;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * A STANDALONE provider for the Fawry / FawryPay (Egypt) driver, AUTO-REGISTERED by the main
 * PaymentsServiceProvider ONLY when the config('payments.gateways.fawry') block is present
 * (config-gated) — an integrator never wires it manually, and an install without the block
 * never loads it (so a Stripe-only, or any non-Fawry, install is byte-identical). Mirrors
 * ApsServiceProvider / TapServiceProvider / PayTabsServiceProvider.
 *
 * Every binding reads config() at RESOLVE time, so a tenancy package can override credentials
 * per-request before the driver is built. There is NO SDK client and NO token provider to bind
 * — THE SIGNATURE IS THE AUTH (no bearer token): the driver rides Concerns\SendsHttpRequests
 * and attaches only the base URL + timeout in its http() override, and the plain
 * secret-suffixed SHA-256 signature (FawrySignature) proves possession of the secure_key.
 * Unlike Tabby, there is NO PaymentRepository dependency — the browser return carries the
 * merchantRefNumber on its query and parseReturn() retrieve-confirms directly (§3.6).
 */
final class FawryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Typed, immutable config VO — built from config() at resolve time (staging-default
        // base URL, EGP allow-list). The TabbyConfig template.
        $this->app->bind(FawryConfig::class, static function (Application $app): FawryConfig {
            $repo = $app->make('config');

            /** @var array<string, mixed> $config */
            $config = $repo->get('payments.gateways.fawry', []);

            return FawryConfig::fromArray($config);
        });

        // The single orderStatus → PaymentStatus mapper (channel-aware NEW/PENDING, design
        // §3.3). Dependency-free; referenced by FQCN so this binding is lazy.
        $this->app->bind(FawryStatusMapper::class, static fn (): FawryStatusMapper => new FawryStatusMapper);

        // HTTP 4xx / 200-body-failure → package-exception mapper (design §3.7). Dependency-free.
        $this->app->bind(FawryErrorMapper::class, static fn (): FawryErrorMapper => new FawryErrorMapper);

        // Pure PLAIN secret-suffixed SHA-256 signer/verifier over the config secure_key (design
        // §5) — the TapHashstring / ApsSignature slot. Bound for symmetry/testability; the parser
        // and the driver also build their own from the same config.
        $this->app->bind(FawrySignature::class, static function (Application $app): FawrySignature {
            return new FawrySignature($app->make(FawryConfig::class)->secureKey);
        });

        // Shared webhook/return parser (design §3.4/§3.6). It builds its own FawrySignature from
        // config->secureKey and normalizes via the status mapper — the (config, status) shape the
        // package's make:gateway convention uses; EventDedup is defaulted inside the parser.
        $this->app->bind(FawryWebhookParser::class, static function (Application $app): FawryWebhookParser {
            return new FawryWebhookParser(
                $app->make(FawryConfig::class),
                $app->make(FawryStatusMapper::class),
            );
        });

        // The driver itself (design §2, §4). No token provider (no auth header at all), NO
        // PaymentRepository (the return carries the merchantRefNumber, §3.6). Referenced by FQCN
        // — the binding never autoloads it until resolved.
        $this->app->bind(FawryGateway::class, static function (Application $app): FawryGateway {
            return new FawryGateway(
                $app->make(FawryConfig::class),
                $app->make(FawryStatusMapper::class),
                $app->make(FawryErrorMapper::class),
                $app->make(FawryWebhookParser::class),
            );
        });
    }
}
