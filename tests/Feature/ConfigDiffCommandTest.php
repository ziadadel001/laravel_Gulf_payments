<?php

declare(strict_types=1);

use Gulf\Payments\Console\Commands\ConfigDiffCommand;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

/*
 * WAVE3_BRIEF item G: `payments:config:diff` — report-only; never writes to
 * the app's published config file.
 */

beforeEach(function (): void {
    $this->tmpConfigDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-config-diff-'.Str::random(12);
    (new Filesystem)->ensureDirectoryExists($this->tmpConfigDir);

    /** @var Kernel $kernel */
    $kernel = $this->app->make(Kernel::class);
    $kernel->registerCommand($this->app->make(ConfigDiffCommand::class));
});

afterEach(function (): void {
    if (isset($this->tmpConfigDir) && is_dir($this->tmpConfigDir)) {
        (new Filesystem)->deleteDirectory($this->tmpConfigDir);
    }
});

it('reports nothing to diff when no config file is published', function (): void {
    $this->app->useConfigPath($this->tmpConfigDir);

    $this->artisan('payments:config:diff')
        ->expectsOutputToContain('nothing')
        ->assertExitCode(0);
});

it('reports a missing top-level key', function (): void {
    $this->app->useConfigPath($this->tmpConfigDir);

    // A stale app config missing entire sections the package now ships
    // ('schedule', 'doctor', 'metrics', ...) — write a deliberately truncated copy.
    $stale = <<<'PHP'
    <?php
    return [
        'default' => 'pay_now',
        'money' => ['default_currency' => 'USD'],
        'gateways' => [
            'stripe' => ['driver' => \Gulf\Payments\Gateways\Stripe\StripeGateway::class],
        ],
        'flows' => [
            'pay_now' => ['gateway' => 'stripe', 'strategy' => 'payment_intent', 'params' => []],
        ],
    ];
    PHP;

    file_put_contents($this->tmpConfigDir.'/payments.php', $stale);

    $this->artisan('payments:config:diff')
        ->expectsOutputToContain("Missing top-level key: 'schedule'")
        ->assertExitCode(1);
});

it('reports a missing nested flow/gateway entry', function (): void {
    $this->app->useConfigPath($this->tmpConfigDir);

    $reference = require dirname(__DIR__, 2).'/config/payments.php';

    // A "published" config that has every top-level key but predates the
    // 'deposit_balance' flow entry.
    $stale = $reference;
    unset($stale['flows']['deposit_balance']);

    file_put_contents($this->tmpConfigDir.'/payments.php', '<?php return '.var_export($stale, true).';');

    $this->artisan('payments:config:diff')
        ->expectsOutputToContain("Missing 'flows.deposit_balance' entry")
        ->assertExitCode(1);
});

it('reports up to date when the published file matches the reference', function (): void {
    $this->app->useConfigPath($this->tmpConfigDir);

    $reference = require dirname(__DIR__, 2).'/config/payments.php';
    file_put_contents($this->tmpConfigDir.'/payments.php', '<?php return '.var_export($reference, true).';');

    $this->artisan('payments:config:diff')
        ->expectsOutputToContain('up to date')
        ->assertExitCode(0);
});
