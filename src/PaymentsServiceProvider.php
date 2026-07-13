<?php

declare(strict_types=1);

namespace Gulf\Payments;

use Gulf\Payments\Console\Commands\BackfillConnectedAccountsCommand;
use Gulf\Payments\Console\Commands\BackfillRefundsCommand;
use Gulf\Payments\Console\Commands\ConfigDiffCommand;
use Gulf\Payments\Console\Commands\DoctorCommand;
use Gulf\Payments\Console\Commands\FlowsCommand;
use Gulf\Payments\Console\Commands\MakeFlowCommand;
use Gulf\Payments\Console\Commands\MakeGatewayCommand;
use Gulf\Payments\Console\Commands\MakeListenerCommand;
use Gulf\Payments\Console\Commands\StatusCommand;
use Gulf\Payments\Console\Commands\WebhookListenCommand;
use Gulf\Payments\Contracts\Metrics;
use Gulf\Payments\Contracts\PaymentRepository;
use Gulf\Payments\Diagnostics\DoctorRuleRegistry;
use Gulf\Payments\Events\PaymentProcessing;
use Gulf\Payments\Exceptions\PaymentException;
use Gulf\Payments\Facades\Payment;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\AuthorizeCaptureFlow;
use Gulf\Payments\Flows\DepositBalanceFlow;
use Gulf\Payments\Flows\HostedCheckoutFlow;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\Flows\RecurringFlow;
use Gulf\Payments\Flows\SaveCardFlow;
use Gulf\Payments\Gateways\Aps\ApsInstaller;
use Gulf\Payments\Gateways\Aps\ApsServiceProvider;
use Gulf\Payments\Gateways\Fawry\FawryInstaller;
use Gulf\Payments\Gateways\Fawry\FawryServiceProvider;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahInstaller;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahServiceProvider;
use Gulf\Payments\Gateways\Paymob\PaymobInstaller;
use Gulf\Payments\Gateways\Paymob\PaymobServiceProvider;
use Gulf\Payments\Gateways\PayPal\PayPalInstaller;
use Gulf\Payments\Gateways\PayPal\PayPalServiceProvider;
use Gulf\Payments\Gateways\PayTabs\PayTabsInstaller;
use Gulf\Payments\Gateways\PayTabs\PayTabsServiceProvider;
use Gulf\Payments\Gateways\Stripe\StripeInstaller;
use Gulf\Payments\Gateways\Stripe\StripeServiceProvider;
use Gulf\Payments\Gateways\Tabby\TabbyInstaller;
use Gulf\Payments\Gateways\Tabby\TabbyServiceProvider;
use Gulf\Payments\Gateways\Tamara\TamaraInstaller;
use Gulf\Payments\Gateways\Tamara\TamaraServiceProvider;
use Gulf\Payments\Gateways\Tap\TapInstaller;
use Gulf\Payments\Gateways\Tap\TapServiceProvider;
use Gulf\Payments\Installer\Console\InstallCommand;
use Gulf\Payments\Installer\GatewayInstallerRegistry;
use Gulf\Payments\Listeners\AuthorizeApprovedOrder;
use Gulf\Payments\Repositories\EloquentPaymentRepository;
use Gulf\Payments\State\PaymentStateMachine;
use Gulf\Payments\State\PaymentTransitioner;
use Gulf\Payments\Support\ConfigValidator;
use Gulf\Payments\Support\NullMetrics;
use Gulf\Payments\Support\PaymentsLogger;
use Gulf\Payments\Support\PresetRegistry;
use Gulf\Payments\Support\Redactor;
use Gulf\Payments\Support\ScheduleRegistrar;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * The package service provider.
 *
 * Milestone 0 established the config merge, translation + migration loading, and
 * publish groups. Milestone 1 EXPANDS it with the container bindings
 * (GatewayManager, PaymentManager, the PaymentRepository seam, the state
 * machine + transitioner, support services), the facade aliases, and a
 * boot-time ConfigValidator run that is guarded so it never fatals a boot that
 * merely lacks credentials (e.g. during `payments:install`).
 *
 * Clearly marked extension points below reserve where M4 (webhook route) and M5
 * (install command) will hook in without conflict.
 */
class PaymentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Config precedence (low→high): package defaults < selected preset < the
        // app's ACTUAL overrides. Presets must beat the package's shipped defaults
        // (else PAYMENTS_PRESET=gulf could never change the currency) while the
        // app's real customizations still win — so we cannot use mergeConfigFrom
        // (which would let every package default beat the preset floor).
        $this->registerPresets();
        $this->loadAndMergeConfig();

        $this->registerCoreServices();
        $this->registerRepository();
        $this->registerManagers();
        $this->registerGatewayProviders();
        $this->registerInstaller();
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'payments');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        // Views for <x-payments::confirm> — always available (opt-in publish below).
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'payments');

        $this->registerFacadeAliases();

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/payments.php' => $this->app->configPath('payments.php'),
            ], 'payments-config');

            $this->publishes([
                __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
            ], 'payments-migrations');

            $this->registerOptionalSchemaPublishGroups();

            // Frontend confirm kit (vanilla JS + the <x-payments::confirm> component).
            $this->publishes([
                __DIR__.'/../resources/js' => public_path('vendor/payments'),
                __DIR__.'/../resources/views/components' => resource_path('views/vendor/payments/components'),
            ], 'payments-frontend');
        }

        // Register the shipped flow strategies (config names them; the classes map
        // strategy name → implementation). Must precede validateConfiguration() so
        // capability checks can resolve them.
        $this->registerFlows();

        // The post-approval merchant-authorise reactor (the webhook-driven capture/authorize
        // seam). Registered here in the CORE provider — the one-time move mandated verbatim by
        // the ratified Tamara design for the SECOND SupportsOrderAuthorization adopter (PayPal,
        // v2.11.0): "a SECOND such gateway would MOVE this registration to the core provider
        // rather than add a second Event::listen". Behaviorally INERT for every gateway without
        // auto_authorise — the listener's dispatch-time shouldQueue() gate is a cheap config
        // read that returns false (zero container resolution, zero queue pushes) for a driver
        // that is not a SupportsOrderAuthorization with the flag on. ONE Event::listen, ever.
        Event::listen(PaymentProcessing::class, AuthorizeApprovedOrder::class);

        // Webhook ingress route (POST {prefix}/{gateway}) — only when enabled.
        if ((bool) $this->app->make(ConfigRepository::class)->get('payments.webhooks.enabled', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/webhooks.php');
        }

        // Client status endpoint (GET {prefix}/{uuid}) — DISABLED by default; the
        // route file itself refuses to load without an auth guard in its middleware.
        if ((bool) $this->app->make(ConfigRepository::class)->get('payments.http.status_endpoint.enabled', false)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/status.php');
        }

        // Return-URL ingress (GET {webhooks.prefix}/{gateway}/return) for redirect-
        // first gateways — DISABLED by default; 404s for drivers that don't
        // implement Contracts\SupportsReturnConfirmation.
        if ((bool) $this->app->make(ConfigRepository::class)->get('payments.webhooks.return_url_enabled', false)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/return.php');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                InstallCommand::class,
                DoctorCommand::class,
                BackfillRefundsCommand::class,
                BackfillConnectedAccountsCommand::class,
                FlowsCommand::class,
                StatusCommand::class,
                WebhookListenCommand::class,
                ConfigDiffCommand::class,
                MakeListenerCommand::class,
                MakeGatewayCommand::class,
                MakeFlowCommand::class,
            ]);
        }

        // Optionally auto-register the three safety-net jobs on the app scheduler
        // (no-op unless config('payments.schedule.auto_register') is true).
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule, $app): void {
            $app->make(ScheduleRegistrar::class)->register($schedule, $app->make(ConfigRepository::class));
        });

        $this->validateConfiguration();
    }

    /**
     * Support services: state machine, transitioner, redactor, config validator.
     */
    private function registerCoreServices(): void
    {
        $this->app->singleton(PaymentStateMachine::class);
        $this->app->singleton(Redactor::class);

        // Optional-schema-module gate: config flag AND memoized Schema::hasTable().
        $this->app->singleton(SchemaFeatures::class, function ($app): SchemaFeatures {
            return new SchemaFeatures(
                $app->make(ConfigRepository::class),
                $app->make('db'),
            );
        });

        // Metrics: the configured driver class, else a zero-overhead no-op.
        $this->app->singleton(Metrics::class, function ($app): Metrics {
            $driver = $app->make(ConfigRepository::class)->get('payments.metrics.driver');

            return is_string($driver) && $driver !== ''
                ? $app->make($driver)
                : new NullMetrics;
        });

        // Redacted, channel-routed payments logger (falls back to the default channel).
        $this->app->singleton(PaymentsLogger::class, function ($app): PaymentsLogger {
            return new PaymentsLogger(
                $app->make('log'),
                $app->make(Redactor::class),
                $app->make(ConfigRepository::class),
            );
        });

        // Diagnostics rules for `payments:doctor` (apps/gateways may register more).
        $this->app->singleton(DoctorRuleRegistry::class, static fn (): DoctorRuleRegistry => DoctorRuleRegistry::withBuiltIns());

        $this->app->singleton(PaymentTransitioner::class, function ($app): PaymentTransitioner {
            return new PaymentTransitioner(
                $app->make(PaymentStateMachine::class),
                $app->make(PaymentRepository::class),
                $app->make('events'),
                $app->make(PaymentsLogger::class),
                $app->make(Metrics::class),
                $app->make(SchemaFeatures::class),
            );
        });

        $this->app->singleton(ConfigValidator::class, function ($app): ConfigValidator {
            return new ConfigValidator(
                $app->make(ConfigRepository::class),
                $app->make(GatewayManager::class),
                $app->make('log'),
            );
        });
    }

    /**
     * Bind the PaymentRepository seam to the configured implementation (default
     * EloquentPaymentRepository).
     */
    private function registerRepository(): void
    {
        $this->app->singleton(PaymentRepository::class, function ($app): PaymentRepository {
            /** @var class-string<PaymentRepository> $class */
            $class = $app->make(ConfigRepository::class)
                ->get('payments.persistence.repository', EloquentPaymentRepository::class);

            /** @var PaymentRepository $repository */
            $repository = $app->make($class);

            return $repository;
        });
    }

    /**
     * The GatewayManager and the public PaymentManager (the facade accessor).
     */
    private function registerManagers(): void
    {
        $this->app->singleton(GatewayManager::class, function ($app): GatewayManager {
            return new GatewayManager(
                $app,
                $app->make(ConfigRepository::class),
            );
        });

        $this->app->singleton(PaymentManager::class, function ($app): PaymentManager {
            return new PaymentManager(
                $app,
                $app->make(ConfigRepository::class),
                $app->make(GatewayManager::class),
                $app->make(PaymentRepository::class),
                $app->make(PaymentTransitioner::class),
                $app->make('events'),
                $app->make(SchemaFeatures::class),
            );
        });
    }

    /**
     * Register each configured gateway's own service provider (its SDK client +
     * driver bindings). Stripe is the Phase-1 gateway; its bindings are lazy, so
     * this is safe even before credentials are set.
     */
    private function registerGatewayProviders(): void
    {
        if ($this->app->make(ConfigRepository::class)->get('payments.gateways.stripe') !== null) {
            $this->app->register(StripeServiceProvider::class);
        }

        // v2.2.0 (Paymob): the standalone Paymob provider (its own config VO +
        // driver bindings), registered ONLY when the additive paymob gateway block
        // is present — mirroring the Stripe guard exactly, so a Stripe-only install
        // is byte-identical.
        if ($this->app->make(ConfigRepository::class)->get('payments.gateways.paymob') !== null) {
            $this->app->register(PaymobServiceProvider::class);
        }

        // v2.3.0 (MyFatoorah): the standalone MyFatoorah provider (its own config VO
        // + parser/mapper/driver bindings), registered ONLY when the additive
        // myfatoorah gateway block is present — mirroring the Stripe/Paymob guards
        // exactly, so a Stripe-only (or Stripe+Paymob) install is byte-identical.
        if ($this->app->make(ConfigRepository::class)->get('payments.gateways.myfatoorah') !== null) {
            $this->app->register(MyFatoorahServiceProvider::class);
        }

        // v2.4.0 (Tabby): the standalone Tabby provider (its own config VO +
        // parser/mapper/verifier/driver bindings), registered ONLY when the additive
        // tabby gateway block is present — mirroring the Stripe/Paymob/MyFatoorah guards
        // exactly, so a Stripe-only (or Stripe+Paymob+MyFatoorah) install is byte-identical.
        if ($this->app->make(ConfigRepository::class)->get('payments.gateways.tabby') !== null) {
            $this->app->register(TabbyServiceProvider::class);
        }

        // v2.5.0 (Tamara): the standalone Tamara provider (its own config VO +
        // parser/mapper/verifier/driver bindings), registered ONLY when the additive
        // tamara gateway block is present — mirroring the Stripe/Paymob/MyFatoorah/Tabby
        // guards exactly, so a Stripe-only (or any non-Tamara) install is byte-identical.
        // This provider is ALSO where the authorise-seam reactor listener is registered
        // (TamaraServiceProvider::boot), so a non-Tamara install registers zero listeners.
        if ($this->app->make(ConfigRepository::class)->get('payments.gateways.tamara') !== null) {
            $this->app->register(TamaraServiceProvider::class);
        }

        // v2.7.0 (Tap): the standalone Tap provider (its own config VO +
        // hashstring/parser/mapper/driver bindings), registered ONLY when the additive
        // tap gateway block is present — mirroring the Stripe/Paymob/MyFatoorah/Tabby/
        // Tamara guards exactly, so a Stripe-only (or any non-Tap) install is byte-identical.
        if ($this->app->make(ConfigRepository::class)->get('payments.gateways.tap') !== null) {
            $this->app->register(TapServiceProvider::class);
        }

        // v2.8.0 (PayTabs): the standalone PayTabs provider (its own config VO +
        // signature/parser/mapper/driver bindings), registered ONLY when the additive
        // paytabs gateway block is present — mirroring the Stripe/Paymob/MyFatoorah/Tabby/
        // Tamara/Tap guards exactly, so a Stripe-only (or any non-PayTabs) install is
        // byte-identical.
        if ($this->app->make(ConfigRepository::class)->get('payments.gateways.paytabs') !== null) {
            $this->app->register(PayTabsServiceProvider::class);
        }

        // v2.9.0 (APS / ex-PayFort): the standalone APS provider (its own config VO +
        // signature/parser/mapper/driver bindings), registered ONLY when the additive aps
        // gateway block is present — mirroring the Stripe/Paymob/MyFatoorah/Tabby/Tamara/Tap/
        // PayTabs guards exactly, so a Stripe-only (or any non-APS) install is byte-identical.
        if ($this->app->make(ConfigRepository::class)->get('payments.gateways.aps') !== null) {
            $this->app->register(ApsServiceProvider::class);
        }

        // v2.10.0 (Fawry / FawryPay): the standalone Fawry provider (its own config VO +
        // signature/parser/mapper/driver bindings), registered ONLY when the additive fawry
        // gateway block is present — mirroring the Stripe/Paymob/MyFatoorah/Tabby/Tamara/Tap/
        // PayTabs/APS guards exactly, so a Stripe-only (or any non-Fawry) install is
        // byte-identical.
        if ($this->app->make(ConfigRepository::class)->get('payments.gateways.fawry') !== null) {
            $this->app->register(FawryServiceProvider::class);
        }

        // v2.11.0 (PayPal): the standalone PayPal provider (its own config VO + OAuth token
        // provider + asymmetric webhook verifier + parser/mapper/driver bindings), registered
        // ONLY when the additive paypal gateway block is present — mirroring the Stripe/Paymob/
        // MyFatoorah/Tabby/Tamara/Tap/PayTabs/APS/Fawry guards exactly, so a Stripe-only (or any
        // non-PayPal) install is byte-identical. The post-approval merchant-authorise reactor
        // (Event::listen(PaymentProcessing → AuthorizeApprovedOrder)) is NOT registered here — it
        // lives ONCE in the CORE provider's boot() (the pre-pinned relocation for the SECOND
        // SupportsOrderAuthorization adopter), and PayPalServiceProvider::boot() is empty.
        if ($this->app->make(ConfigRepository::class)->get('payments.gateways.paypal') !== null) {
            $this->app->register(PayPalServiceProvider::class);
        }
    }

    /**
     * Bind the installer registry, seeded with the built-in gateway installers.
     * Third-party packages may add more via callAfterResolving(...).
     */
    private function registerInstaller(): void
    {
        $this->app->singleton(GatewayInstallerRegistry::class, function ($app): GatewayInstallerRegistry {
            $registry = new GatewayInstallerRegistry;

            if ($app->make(ConfigRepository::class)->get('payments.gateways.stripe') !== null) {
                $registry->register($app->make(StripeInstaller::class));
            }

            // v2.2.0 (Paymob): registered UNCONDITIONALLY so
            // `payments:install --gateway=paymob` works even before the commented
            // gateway block is uncommented (the installer is what writes the env
            // keys + prints the setup notes; it has no runtime driver dependency).
            $registry->register($app->make(PaymobInstaller::class));

            // v2.3.0 (MyFatoorah): registered UNCONDITIONALLY for the same reason —
            // `payments:install --gateway=myfatoorah` writes the MYFATOORAH_* env
            // keys + prints the portal/webhook/base-URL setup notes before the
            // commented gateway block is uncommented (no runtime driver dependency).
            $registry->register($app->make(MyFatoorahInstaller::class));

            // v2.4.0 (Tabby): registered UNCONDITIONALLY for the same reason —
            // `payments:install --gateway=tabby` writes the TABBY_* env keys + prints the
            // API-webhook-registration / base-URL / test-credential setup notes before the
            // commented gateway block is uncommented (no runtime driver dependency).
            $registry->register($app->make(TabbyInstaller::class));

            // v2.5.0 (Tamara): registered UNCONDITIONALLY for the same reason —
            // `payments:install --gateway=tamara` writes the TAMARA_* env keys + prints
            // the webhook / queue-worker / Authorization-header / reconcile setup notes
            // before the commented gateway block is uncommented (no runtime driver
            // dependency).
            $registry->register($app->make(TamaraInstaller::class));

            // v2.7.0 (Tap): registered UNCONDITIONALLY for the same reason —
            // `payments:install --gateway=tap` writes the TAP_* env keys + prints the
            // webhook post.url / single-sk_-key / single-host / test-card / return-route
            // setup notes before the commented gateway block is uncommented (no runtime
            // driver dependency).
            $registry->register($app->make(TapInstaller::class));

            // v2.8.0 (PayTabs): registered UNCONDITIONALLY for the same reason —
            // `payments:install --gateway=paytabs` writes the PAYTABS_* env keys + prints
            // the region-host / raw-auth / dual-scheme-verify / HTTPS-callback / return-
            // route setup notes before the commented gateway block is uncommented (no
            // runtime driver dependency).
            $registry->register($app->make(PayTabsInstaller::class));

            // v2.9.0 (APS): registered UNCONDITIONALLY for the same reason —
            // `payments:install --gateway=aps` writes the APS_* env keys + prints the
            // two-phrase / crossed-phrase-008 / SHA-Type / dashboard-Feedback-URL /
            // post-redirect / minor-unit / return-route setup notes before the commented
            // gateway block is uncommented (no runtime driver dependency).
            $registry->register($app->make(ApsInstaller::class));

            // v2.10.0 (Fawry): registered UNCONDITIONALLY for the same reason —
            // `payments:install --gateway=fawry` writes the FAWRY_* env keys + prints the
            // plain-SHA-not-HMAC / PayAtFawry-pending-model / staging-default-host / EGP-only /
            // return-route setup notes before the commented gateway block is uncommented (no
            // runtime driver dependency).
            $registry->register($app->make(FawryInstaller::class));

            // v2.11.0 (PayPal): registered UNCONDITIONALLY for the same reason —
            // `payments:install --gateway=paypal` writes the PAYPAL_* env keys + prints the
            // OAuth-credential / webhook-subscription-id / queue-worker / reconcile / sandbox-vs-
            // live-host / currency-allow-list / return-route setup notes before the commented
            // gateway block is uncommented (no runtime driver dependency).
            $registry->register($app->make(PayPalInstaller::class));

            return $registry;
        });
    }

    /**
     * Register the shipped flow strategy classes with the manager's registry. The
     * config's flows.*.strategy strings resolve to these classes.
     */
    private function registerFlows(): void
    {
        $manager = $this->app->make(PaymentManager::class);

        $manager->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class);
        $manager->registerFlow(AuthorizeCaptureFlow::name(), AuthorizeCaptureFlow::class);
        $manager->registerFlow(DepositBalanceFlow::name(), DepositBalanceFlow::class);
        $manager->registerFlow(HostedCheckoutFlow::name(), HostedCheckoutFlow::class);
        $manager->registerFlow(RecurringFlow::name(), RecurringFlow::class);
        $manager->registerFlow(SaveCardFlow::name(), SaveCardFlow::class);
    }

    /**
     * Bind the ConfigPreset registry (built-in business presets). Apps/packages
     * may add more via callAfterResolving(PresetRegistry::class, ...).
     */
    private function registerPresets(): void
    {
        $this->app->singleton(PresetRegistry::class, static fn (): PresetRegistry => PresetRegistry::withBuiltIns());
    }

    /**
     * Load config('payments') as a 3-layer floor merge: the package's shipped
     * defaults (floor), then the selected ConfigPreset's defaults, then ONLY the
     * app's actual overrides (values in the app's published config that DIFFER
     * from the package reference). This makes a preset override the package's
     * generic defaults (GulfPreset → KWD) while the app's real customizations
     * still win. Replaces mergeConfigFrom for the 'payments' key.
     */
    private function loadAndMergeConfig(): void
    {
        $config = $this->app->make(ConfigRepository::class);

        /** @var array<string, mixed> $reference */
        $reference = require __DIR__.'/../config/payments.php';

        /** @var array<string, mixed> $appPublished */
        $appPublished = (array) $config->get('payments', []);

        $presetKey = $appPublished['preset'] ?? $reference['preset'] ?? null;
        $presetDefaults = [];

        if (is_string($presetKey) && $presetKey !== '') {
            $preset = $this->app->make(PresetRegistry::class)->get($presetKey);
            $presetDefaults = $preset?->defaults() ?? [];
        }

        $overrides = $this->configOverrides($appPublished, $reference);

        $config->set('payments', array_replace_recursive($reference, $presetDefaults, $overrides));
    }

    /**
     * The subset of $app whose leaves DIFFER from $reference — i.e. the values the
     * app genuinely customized (so they win over a preset). Keys the app added and
     * leaves the app changed are kept; leaves equal to the reference are dropped.
     *
     * @param  array<string, mixed>  $app
     * @param  array<string, mixed>  $reference
     * @return array<string, mixed>
     */
    private function configOverrides(array $app, array $reference): array
    {
        $overrides = [];

        foreach ($app as $key => $value) {
            if (! array_key_exists($key, $reference)) {
                $overrides[$key] = $value;
            } elseif (is_array($value) && is_array($reference[$key])) {
                $nested = $this->configOverrides($value, $reference[$key]);

                if ($nested !== []) {
                    $overrides[$key] = $nested;
                }
            } elseif ($value !== $reference[$key]) {
                $overrides[$key] = $value;
            }
        }

        return $overrides;
    }

    /**
     * Publishable groups for the opt-in universal-schema module migrations. Each
     * module can be published on its own (payments-<module>-migrations) or all at
     * once (payments-full-migrations). These live under database/migrations/optional
     * and are NEVER auto-loaded — only published (by these tags or payments:install
     * --with=). With no module published the base install stays two tables.
     */
    private function registerOptionalSchemaPublishGroups(): void
    {
        $base = __DIR__.'/../database/migrations/optional';
        $target = $this->app->databasePath('migrations');

        $all = [];

        foreach (array_keys(SchemaFeatures::MODULE_TABLES) as $module) {
            $dir = $base.'/'.$module;
            $this->publishes([$dir => $target], 'payments-'.str_replace('_', '-', $module).'-migrations');
            $all[$dir] = $target;
        }

        $this->publishes($all, 'payments-full-migrations');
    }

    /**
     * Register the Payments (canonical) and Payment (singular) facade aliases so
     * both `Payments::flow()` and `Payment::flow()` work verbatim.
     */
    private function registerFacadeAliases(): void
    {
        if (! class_exists(AliasLoader::class)) {
            return;
        }

        $loader = AliasLoader::getInstance();
        $loader->alias('Payments', Payments::class);
        $loader->alias('Payment', Payment::class);
    }

    /**
     * Run boot-time config validation, but only when it is safe: skip entirely
     * during console runs where credentials may not yet be present (install), and
     * swallow any resolution failure so a credential-less boot never fatals. Hard
     * structural errors (undefined gateway/flow) still surface — those are always
     * fixable at deploy time regardless of credentials.
     */
    private function validateConfiguration(): void
    {
        // During `payments:install` and other console bootstrapping, env/config
        // may be incomplete; defer hard failures to first resolve.
        if ($this->app->runningInConsole()) {
            return;
        }

        try {
            $this->app->make(ConfigValidator::class)->validate();
        } catch (PaymentException $e) {
            // Structural misconfiguration — rethrow so it fails fast on deploy.
            throw $e;
        } catch (\Throwable) {
            // Non-structural (unresolvable driver / missing SDK at boot) — the
            // GatewayManager will surface an actionable error at first resolve.
        }
    }
}
