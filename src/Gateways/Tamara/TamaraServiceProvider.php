<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tamara;

use Gulf\Payments\Events\PaymentProcessing;
use Gulf\Payments\Listeners\AuthorizeApprovedOrder;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * A STANDALONE provider for the Tamara driver, AUTO-REGISTERED by the main
 * PaymentsServiceProvider::registerGatewayProviders() ONLY when the
 * config('payments.gateways.tamara') block is present (config-gated) — an integrator
 * never wires it manually, and an install without the block never loads it (so a
 * Stripe-only, or Stripe+Paymob+MyFatoorah+Tabby, install is byte-identical). Mirrors
 * StripeServiceProvider / PaymobServiceProvider / MyFatoorahServiceProvider /
 * TabbyServiceProvider.
 *
 * Every binding reads config() at RESOLVE time, so a tenancy package can override
 * credentials per-request before the driver is built. There is NO SDK client to bind —
 * the driver rides Concerns\SendsHttpRequests (Laravel HTTP client) and attaches
 * `Authorization: Bearer {apiToken}` + base URL + timeout in its own http() override
 * (single-scheme auth, so no token provider is needed).
 *
 * ── The ONE structural addition vs the other gateway providers (design §3.2) ──
 * boot() registers the package's FIRST self-listener — the config-gated, post-commit,
 * queued authorise reactor Listeners\AuthorizeApprovedOrder on the EXISTING
 * PaymentProcessing event. Because THIS provider only loads when the tamara config
 * block exists, a non-Tamara install registers NOTHING and stays byte-identical; the
 * listener self-gates per-gateway via shouldQueue()'s auto_authorise read + an
 * instanceof check, so any future SupportsOrderAuthorization driver reuses it unchanged
 * (a SECOND such gateway would MOVE this registration to the core provider rather than
 * add a second Event::listen).
 */
final class TamaraServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Typed, immutable config VO — built from config() at resolve time.
        $this->app->bind(TamaraConfig::class, static function (Application $app): TamaraConfig {
            $repo = $app->make('config');

            /** @var array<string, mixed> $config */
            $config = $repo->get('payments.gateways.tamara', []);

            return TamaraConfig::fromArray($config);
        });

        // The case-folded status mapper (fails LOUD on the unknown; design §4.1).
        // Dependency-free; referenced by FQCN so this binding is lazy.
        $this->app->bind(TamaraStatusMapper::class, static fn (): TamaraStatusMapper => new TamaraStatusMapper);

        // HTTP 4xx / order-state-conflict → package-exception mapper (design §10),
        // mirroring TabbyErrorMapper / PaymobErrorMapper / MyFatoorahErrorMapper.
        // Dependency-free.
        $this->app->bind(TamaraErrorMapper::class, static fn (): TamaraErrorMapper => new TamaraErrorMapper);

        // Pure, dependency-free HS256 JWT verifier over the config notification_token
        // (design §5) — the PaymobHmac / TabbyWebhookVerifier slot. Bound for
        // symmetry/testability; the parser also builds its own from the same config.
        $this->app->bind(TamaraJwtVerifier::class, static function (Application $app): TamaraJwtVerifier {
            $config = $app->make(TamaraConfig::class);

            return new TamaraJwtVerifier($config->notificationToken);
        });

        // Shared webhook/return parser (design §6). It owns verification (building its
        // own TamaraJwtVerifier from the config's notification_token) and the single
        // normalize owner; EventDedup is defaulted inside the parser so the provider's
        // (config, status) binding stays a two-argument call. Referenced by FQCN so
        // this is lazy.
        $this->app->bind(TamaraWebhookParser::class, static function (Application $app): TamaraWebhookParser {
            return new TamaraWebhookParser(
                $app->make(TamaraConfig::class),
                $app->make(TamaraStatusMapper::class),
            );
        });

        // The driver itself (design §2, §3). No token provider — single-scheme Bearer
        // auth; NO PaymentRepository coupling (Tamara has a first-class by-reference
        // GET, so parseReturn()'s recovery is gateway-side, design §6.3). Referenced by
        // FQCN — the binding never autoloads it until resolved.
        $this->app->bind(TamaraGateway::class, static function (Application $app): TamaraGateway {
            return new TamaraGateway(
                $app->make(TamaraConfig::class),
                $app->make(TamaraStatusMapper::class),
                $app->make(TamaraErrorMapper::class),
                $app->make(TamaraWebhookParser::class),
            );
        });
    }

    public function boot(): void
    {
        // The package's FIRST self-listener — the webhook-driven merchant-authorise
        // reactor (design §3.2). Sanctioned HERE because this provider only loads when
        // the tamara config block exists (the PaymentsServiceProvider guard), so a
        // Stripe/Paymob/MyFatoorah/Tabby-only install registers NOTHING and stays
        // byte-identical. The listener self-gates per-gateway via shouldQueue()'s
        // auto_authorise read + an instanceof SupportsOrderAuthorization check.
        Event::listen(PaymentProcessing::class, AuthorizeApprovedOrder::class);
    }
}
