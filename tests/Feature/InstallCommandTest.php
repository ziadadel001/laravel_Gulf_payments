<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\Stripe\StripeInstaller;
use Gulf\Payments\Installer\Console\InstallCommand;
use Gulf\Payments\Installer\GatewayInstallerRegistry;
use Gulf\Payments\Tests\Support\MissingSdkInstaller;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

/*
 * Network-free installer tests. Each test runs against a throwaway temp base
 * path so nothing touches the real skeleton app; the command + registry are
 * registered in the test app, not the shared provider.
 */

beforeEach(function (): void {
    $files = new Filesystem;

    // A fresh, isolated app root for this test.
    $this->tmpBase = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-install-'.Str::random(12);
    $files->ensureDirectoryExists($this->tmpBase);
    $files->put($this->tmpBase.DIRECTORY_SEPARATOR.'.env', "APP_NAME=Testing\n");
    $files->put($this->tmpBase.DIRECTORY_SEPARATOR.'.env.example', "APP_NAME=Testing\n");

    // Point the app at the temp root + env file so the command writes there.
    $this->app->setBasePath($this->tmpBase);
    $this->app->useEnvironmentPath($this->tmpBase);
    $this->app->loadEnvironmentFrom('.env');

    // Register the installer registry + command in the TEST app (not the
    // shared provider). Stripe is a real installer; a fake gateway exercises
    // the missing-SDK instruct path.
    $registry = new GatewayInstallerRegistry;
    $registry->register(new StripeInstaller);
    $this->app->instance(GatewayInstallerRegistry::class, $registry);

    $this->registry = $registry;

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

it('installs stripe non-interactively via --gateway', function (): void {
    $this->artisan('payments:install', ['--gateway' => ['stripe'], '--no-interaction' => true])
        ->assertExitCode(0);

    $env = $this->tmpFiles->get($this->tmpBase.'/.env');

    expect($env)->toContain('STRIPE_SECRET=')
        ->and($env)->toContain('STRIPE_WEBHOOK_SECRET=')
        ->and($this->tmpFiles->exists($this->tmpBase.'/config/payments.php'))->toBeTrue();
});

it('installs every gateway with --all', function (): void {
    $this->registry->register(new MissingSdkInstaller);

    $this->artisan('payments:install', ['--all' => true, '--no-interaction' => true])
        ->assertExitCode(0);

    $env = $this->tmpFiles->get($this->tmpBase.'/.env');

    expect($env)->toContain('STRIPE_SECRET=')
        ->and($env)->toContain('FAKEGW_SECRET=');
});

it('writes nothing under --dry-run', function (): void {
    $this->artisan('payments:install', ['--gateway' => ['stripe'], '--dry-run' => true, '--no-interaction' => true])
        ->assertExitCode(0);

    $env = $this->tmpFiles->get($this->tmpBase.'/.env');

    expect($env)->not->toContain('STRIPE_SECRET')
        ->and($this->tmpFiles->exists($this->tmpBase.'/config/payments.php'))->toBeFalse();
});

it('is idempotent on a second run', function (): void {
    $this->artisan('payments:install', ['--gateway' => ['stripe'], '--no-interaction' => true])
        ->assertExitCode(0);

    $envAfterFirst = $this->tmpFiles->get($this->tmpBase.'/.env');

    $this->artisan('payments:install', ['--gateway' => ['stripe'], '--no-interaction' => true])
        ->expectsOutputToContain('no changes')
        ->assertExitCode(0);

    $envAfterSecond = $this->tmpFiles->get($this->tmpBase.'/.env');

    // The env file is byte-identical after the second run — the STRIPE_ keys
    // were not duplicated.
    expect($envAfterSecond)->toBe($envAfterFirst)
        ->and(substr_count($envAfterSecond, 'STRIPE_SECRET='))->toBe(1);
});

it('errors non-interactively when neither --gateway nor --all is given', function (): void {
    $this->artisan('payments:install', ['--no-interaction' => true])
        ->assertExitCode(1);
});

it('instructs (does not shell out) when a gateway SDK is missing in CI', function (): void {
    $this->registry->register(new MissingSdkInstaller);

    $this->artisan('payments:install', ['--gateway' => ['fakegw'], '--no-interaction' => true])
        ->expectsOutputToContain('composer require vendor/definitely-not-installed:^1.0')
        ->assertExitCode(0);
});

it('publishes an optional schema module via --with', function (): void {
    $this->artisan('payments:install', ['--gateway' => ['stripe'], '--with' => ['refunds'], '--no-interaction' => true])
        ->expectsOutputToContain('PAYMENTS_SCHEMA_REFUNDS')
        ->assertExitCode(0);

    $published = collect($this->tmpFiles->files($this->tmpBase.'/database/migrations'))
        ->map(fn ($f): string => $f->getFilename())
        ->filter(fn (string $n): bool => str_ends_with($n, 'create_payment_refunds_table.php'));

    expect($published)->toHaveCount(1);
});

it('publishes every module with --full and is idempotent', function (): void {
    $this->artisan('payments:install', ['--full' => true, '--no-interaction' => true])
        ->assertExitCode(0);

    $names = collect($this->tmpFiles->files($this->tmpBase.'/database/migrations'))
        ->map(fn ($f): string => $f->getFilename());

    foreach (['payment_customers', 'payment_methods', 'payment_refunds', 'payment_disputes',
        'payment_line_items', 'payment_transactions', 'payment_status_transitions',
        'payment_payouts', 'payment_fees', 'payment_transfers'] as $table) {
        // Match the base create migration specifically — the fees/payouts modules
        // ALSO ship additive Wave-5 ALTER migrations (add_refunded_amount_to_payment_fees,
        // add_connected_account_id_to_payment_payouts) whose filenames also contain
        // the table name, so a bare str_contains would over-count them.
        expect($names->filter(fn (string $n): bool => str_contains($n, 'create_'.$table.'_table')))->toHaveCount(1);
    }

    // A second --full run publishes nothing new (idempotent base-name matcher).
    $this->artisan('payments:install', ['--full' => true, '--no-interaction' => true])
        ->assertExitCode(0);

    $after = collect($this->tmpFiles->files($this->tmpBase.'/database/migrations'))->count();

    expect($after)->toBe($names->count());
});

it('installs modules only (no gateway) non-interactively via --with', function (): void {
    $this->artisan('payments:install', ['--with' => ['ledger'], '--no-interaction' => true])
        ->assertExitCode(0);

    $published = collect($this->tmpFiles->files($this->tmpBase.'/database/migrations'))
        ->filter(fn ($f): bool => str_ends_with($f->getFilename(), 'create_payment_transactions_table.php'));

    expect($published)->toHaveCount(1);
});

it('errors on an unknown --with module', function (): void {
    $this->artisan('payments:install', ['--with' => ['not_a_module'], '--no-interaction' => true])
        ->expectsOutputToContain('Unknown schema module')
        ->assertExitCode(1);
});

it('installs stripe via the interactive multiselect', function (): void {
    // The Laravel Prompts multiselect falls back to the framework's choice
    // component under the test harness (and on Windows), which the Artisan tester
    // drives via expectsChoice. The answer is the array of selected gateway keys.
    $this->artisan('payments:install')
        ->expectsChoice('Which payment gateways would you like to install?', ['stripe'], $this->registry->options())
        ->assertExitCode(0);

    $env = $this->tmpFiles->get($this->tmpBase.'/.env');

    expect($env)->toContain('STRIPE_SECRET=');
});
