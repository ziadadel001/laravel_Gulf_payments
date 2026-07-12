<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Stripe;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;

/**
 * A STANDALONE provider for the Stripe driver, auto-registered by the main
 * PaymentsServiceProvider::registerGatewayProviders() ONLY when the
 * config('payments.gateways.stripe') block is present (config-gated) — an
 * integrator never wires it manually, and an install without the block never
 * loads it. Standalone registration remains possible but is not required.
 *
 * Every binding reads from config() at resolve time, so a tenancy package can
 * override credentials per-request before the driver is built.
 */
final class StripeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(StripeConfig::class, static function (Application $app): StripeConfig {
            $repo = $app->make('config');

            /** @var array<string, mixed> $config */
            $config = $repo->get('payments.gateways.stripe', []);

            // The webhook signature tolerance lives under the top-level webhooks
            // block, not the gateway block; fold it in so StripeConfig sees it.
            $config['tolerance'] ??= $repo->get('payments.webhooks.tolerance', 300);

            return StripeConfig::fromArray($config);
        });

        $this->app->bind(StripeClient::class, static function (Application $app): StripeClient {
            $config = $app->make(StripeConfig::class);

            // Apply the configured request timeout to the shared cURL client.
            CurlClient::instance()
                ->setTimeout($config->timeout)
                ->setConnectTimeout($config->timeout);

            return new StripeClient([
                'api_key' => $config->secret,
                'stripe_version' => $config->apiVersion,
            ]);
        });

        $this->app->bind(StripeStatusMapper::class, static fn (): StripeStatusMapper => new StripeStatusMapper);

        $this->app->bind(StripeErrorMapper::class, static fn (): StripeErrorMapper => new StripeErrorMapper);

        $this->app->bind(StripeGateway::class, static function (Application $app): StripeGateway {
            return new StripeGateway(
                $app->make(StripeClient::class),
                $app->make(StripeConfig::class),
                $app->make(StripeStatusMapper::class),
                $app->make(StripeErrorMapper::class),
            );
        });
    }
}
