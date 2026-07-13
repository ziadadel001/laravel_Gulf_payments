<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\PayPal;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * A STANDALONE provider for the PayPal (global — Orders v2) driver, AUTO-REGISTERED by the main
 * PaymentsServiceProvider ONLY when the config('payments.gateways.paypal') block is present
 * (config-gated) — an integrator never wires it manually, and an install without the block never
 * loads it (so a Stripe-only, or any non-PayPal, install is byte-identical). Mirrors
 * FawryServiceProvider / ApsServiceProvider / TapServiceProvider.
 *
 * Every binding reads config() at RESOLVE time, so a tenancy package can override credentials
 * per-request before the driver is built. Unlike the HMAC drivers, PayPal has TWO pieces of
 * infrastructure to bind: the OAuth token provider (PayPalTokenProvider — the package's first
 * cached Bearer credential) and the asymmetric webhook verifier (PayPalWebhookVerifier — offline
 * RSA-cert self-verify with a verify-webhook-signature fallback), both driven off the app cache.
 *
 * boot() is EMPTY on purpose: the post-approval merchant-authorise REACTOR
 * (Event::listen(PaymentProcessing → AuthorizeApprovedOrder)) is registered ONCE in the CORE
 * PaymentsServiceProvider::boot() — the pre-pinned relocation the ratified Tamara design mandated
 * for the SECOND SupportsOrderAuthorization adopter. There is deliberately NO Event::listen here.
 */
final class PayPalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Typed, immutable config VO — built from config() at resolve time (SANDBOX-default base
        // URL, the currency allow-list, auto_authorise default TRUE). The TabbyConfig template.
        $this->app->bind(PayPalConfig::class, static function (Application $app): PayPalConfig {
            $repo = $app->make('config');

            /** @var array<string, mixed> $config */
            $config = $repo->get('payments.gateways.paypal', []);

            return PayPalConfig::fromArray($config);
        });

        // The OAuth Bearer token provider (design §1.2) — the Paymob-shaped cached-token slot.
        // Injected the app cache at resolve time (a cache outage degrades to mint-per-request).
        $this->app->bind(PayPalTokenProvider::class, static function (Application $app): PayPalTokenProvider {
            return new PayPalTokenProvider(
                $app->make(PayPalConfig::class),
                $app->make(CacheRepository::class),
            );
        });

        // The asymmetric webhook verifier (design §3) — offline CRC32+RSA primary, the
        // authenticated verify-webhook-signature fallback. It owns I/O (the host-pinned cert
        // cache + the postback), so it is provider-bound and injected into the driver.
        $this->app->bind(PayPalWebhookVerifier::class, static function (Application $app): PayPalWebhookVerifier {
            return new PayPalWebhookVerifier(
                $app->make(PayPalConfig::class),
                $app->make(CacheRepository::class),
                $app->make(PayPalTokenProvider::class),
            );
        });

        // The composite ORDER → PaymentStatus mapper (design §7). Dependency-free.
        $this->app->bind(PayPalStatusMapper::class, static fn (): PayPalStatusMapper => new PayPalStatusMapper);

        // HTTP 4xx → package-exception mapper (design §8). Dependency-free.
        $this->app->bind(PayPalErrorMapper::class, static fn (): PayPalErrorMapper => new PayPalErrorMapper);

        // The single normalize owner (design §4.2/§4.3). It builds off the status mapper (PayPal's
        // verification lives in the separate verifier, so the parser needs no config); the
        // EventDedup helper is defaulted inside.
        $this->app->bind(PayPalWebhookParser::class, static function (Application $app): PayPalWebhookParser {
            return new PayPalWebhookParser(
                $app->make(PayPalStatusMapper::class),
            );
        });

        // The driver itself (design §2, §5, §6). NO PaymentRepository (the return carries the
        // order id on its query, §4.4). Referenced by FQCN — never autoloaded until resolved.
        $this->app->bind(PayPalGateway::class, static function (Application $app): PayPalGateway {
            return new PayPalGateway(
                $app->make(PayPalConfig::class),
                $app->make(PayPalTokenProvider::class),
                $app->make(PayPalStatusMapper::class),
                $app->make(PayPalErrorMapper::class),
                $app->make(PayPalWebhookParser::class),
                $app->make(PayPalWebhookVerifier::class),
            );
        });
    }
}
