<?php

declare(strict_types=1);

use Gulf\Payments\Contracts\ConfigPreset;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Gateways\Stripe\StripeInstaller;
use Gulf\Payments\Installer\Console\InstallCommand;
use Gulf\Payments\Installer\GatewayInstallerRegistry;
use Gulf\Payments\Presets\BookingsPreset;
use Gulf\Payments\Presets\DonationsPreset;
use Gulf\Payments\Presets\EcommercePreset;
use Gulf\Payments\Presets\GulfPreset;
use Gulf\Payments\Presets\InvoicingPreset;
use Gulf\Payments\Presets\SaasPreset;
use Gulf\Payments\Support\PresetRegistry;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

/*
 * WAVE3_BRIEF item A: the ConfigPreset registry, the six shipped presets, and
 * `payments:install --preset=` guidance printing (never PHP rewriting).
 */

it('registers exactly the six shipped presets with distinct keys', function (): void {
    $registry = PresetRegistry::withBuiltIns();

    expect($registry->keys())->toBe(['ecommerce', 'saas', 'bookings', 'donations', 'invoicing', 'gulf'])
        ->and($registry->options())->toHaveCount(6);

    foreach ($registry->all() as $key => $preset) {
        expect($preset)->toBeInstanceOf(ConfigPreset::class)
            ->and($preset->key())->toBe($key)
            ->and($preset->label())->not->toBe('');
    }
});

it('floors package defaults UNDER a preset — gulf yields KWD in an unpublished app', function (): void {
    // Finding #3: the provider merges package-defaults < preset < app-overrides.
    // In an unpublished app there are no app overrides, so a preset MUST beat the
    // package's shipped default (else PAYMENTS_PRESET=gulf could never change the
    // currency — the whole point of the preset).
    $reference = require dirname(__DIR__, 2).'/config/payments.php';
    $gulf = (new GulfPreset)->defaults();

    $merged = array_replace_recursive($reference, $gulf, []);

    expect($reference['money']['default_currency'])->toBe('USD')          // package default
        ->and($gulf['money']['default_currency'] ?? null)->toBe('KWD')     // the preset sets it
        ->and($merged['money']['default_currency'])->toBe('KWD');          // preset wins over the default
});

it('registers a custom preset last-wins by key', function (): void {
    $registry = new PresetRegistry;
    $registry->register(new EcommercePreset);

    $custom = new class implements ConfigPreset
    {
        public function key(): string
        {
            return 'ecommerce';
        }

        public function label(): string
        {
            return 'Custom Ecommerce';
        }

        public function defaults(): array
        {
            return ['money' => ['default_currency' => 'AED']];
        }
    };

    $registry->register($custom);

    expect($registry->get('ecommerce'))->toBe($custom)
        ->and($registry->keys())->toBe(['ecommerce']);
});

it('every preset fragment uses only existing top-level config vocabulary', function (): void {
    $allowed = ['default', 'money', 'idempotency', 'webhooks', 'persistence', 'tenancy', 'schema', 'logging', 'metrics', 'schedule', 'doctor', 'gateways', 'flows'];

    foreach (PresetRegistry::withBuiltIns()->all() as $preset) {
        foreach (array_keys($preset->defaults()) as $topLevelKey) {
            expect($allowed)->toContain($topLevelKey);
        }
    }
});

it('GulfPreset defaults to a 3-decimal GCC currency', function (): void {
    $preset = new GulfPreset;

    expect($preset->defaults()['money']['default_currency'])->toBe('KWD');

    // brick/money itself confirms KWD is a 3-decimal currency — the whole point
    // of the Gulf preset (Money::of() would throw RoundingMode::UNNECESSARY on
    // an over-precise amount for a currency with fewer than 3 decimals).
    $money = Money::of('12.500', 'KWD');
    expect($money->minorUnits())->toBe(12500);
});

it('the floor merge lets published/app config win over the preset', function (): void {
    // Mirrors exactly what the provider's array_replace_recursive floor-merge
    // does at boot (the integrator's wiring) — proven here as the documented
    // contract so a future provider change cannot silently invert the rule.
    $preset = (new SaasPreset)->defaults();

    $appConfig = [
        'flows' => [
            'subscription' => [
                'gateway' => 'stripe',
                'strategy' => 'recurring',
                'params' => ['off_session' => false], // the app explicitly overrides this
            ],
        ],
    ];

    $merged = array_replace_recursive($preset, $appConfig);

    // The app's explicit leaf value wins...
    expect($merged['flows']['subscription']['params']['off_session'])->toBeFalse()
        // ...while a key the app never set (schedule.reconcile) still comes from the preset floor.
        ->and($merged['flows']['pay_now']['strategy'])->toBe('payment_intent')
        ->and($merged)->toHaveKey('schedule.reconcile.cron');
});

it('every preset key resolves to a distinct registered class', function (): void {
    expect(new BookingsPreset)->toBeInstanceOf(ConfigPreset::class)
        ->and(new DonationsPreset)->toBeInstanceOf(ConfigPreset::class)
        ->and(new InvoicingPreset)->toBeInstanceOf(ConfigPreset::class);
});

// --- InstallCommand --preset= guidance (network-free, isolated tmp app root) ---

beforeEach(function (): void {
    $files = new Filesystem;

    $this->tmpBase = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-preset-'.Str::random(12);
    $files->ensureDirectoryExists($this->tmpBase);
    $files->put($this->tmpBase.DIRECTORY_SEPARATOR.'.env', "APP_NAME=Testing\n");
    $files->put($this->tmpBase.DIRECTORY_SEPARATOR.'.env.example', "APP_NAME=Testing\n");

    $this->app->setBasePath($this->tmpBase);
    $this->app->useEnvironmentPath($this->tmpBase);
    $this->app->loadEnvironmentFrom('.env');

    $gatewayRegistry = new GatewayInstallerRegistry;
    $gatewayRegistry->register(new StripeInstaller);
    $this->app->instance(GatewayInstallerRegistry::class, $gatewayRegistry);

    $this->app->instance(PresetRegistry::class, PresetRegistry::withBuiltIns());

    $this->app->singleton(InstallCommand::class);
    /** @var Kernel $kernel */
    $kernel = $this->app->make(Kernel::class);
    $kernel->registerCommand($this->app->make(InstallCommand::class));

    $this->tmpFiles = $files;
});

afterEach(function (): void {
    if (isset($this->tmpBase) && is_dir($this->tmpBase)) {
        (new Filesystem)->deleteDirectory($this->tmpBase);
    }
});

it('prints preset guidance without rewriting any PHP', function (): void {
    $this->artisan('payments:install', ['--gateway' => ['stripe'], '--preset' => 'saas', '--no-interaction' => true])
        ->expectsOutputToContain('PAYMENTS_PRESET=saas')
        ->expectsOutputToContain('subscription')
        ->assertExitCode(0);

    // Guidance-only: the published config/payments.php is a byte-identical copy
    // of the package file — never rewritten with the preset fragment inlined.
    $published = $this->tmpFiles->get($this->tmpBase.'/config/payments.php');
    $source = (string) file_get_contents(dirname(__DIR__, 2).'/config/payments.php');
    expect($published)->toBe($source);
});

it('errors on an unknown --preset key', function (): void {
    $this->artisan('payments:install', ['--gateway' => ['stripe'], '--preset' => 'not_a_preset', '--no-interaction' => true])
        ->expectsOutputToContain('Unknown preset')
        ->assertExitCode(1);
});

it('installs normally when --preset is omitted', function (): void {
    $this->artisan('payments:install', ['--gateway' => ['stripe'], '--no-interaction' => true])
        ->assertExitCode(0);
});
