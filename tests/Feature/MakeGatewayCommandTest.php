<?php

declare(strict_types=1);

use Gulf\Payments\Console\Commands\MakeGatewayCommand;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

/*
 * WAVE4_BRIEF.md item B: `payments:make:gateway` — emits a Gateway (extending
 * AbstractGateway), Installer, StatusMapper, WebhookParser + a
 * conformance-test skeleton; PRINTS (never auto-writes) the config block +
 * registry registration.
 */

beforeEach(function (): void {
    $files = new Filesystem;

    $this->tmpBase = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-make-gateway-'.Str::random(12);
    $files->ensureDirectoryExists($this->tmpBase);

    $this->app->setBasePath($this->tmpBase);

    $this->app->singleton(MakeGatewayCommand::class);
    /** @var Kernel $kernel */
    $kernel = $this->app->make(Kernel::class);
    $kernel->registerCommand($this->app->make(MakeGatewayCommand::class));

    $this->tmpFiles = $files;
});

afterEach(function (): void {
    if (isset($this->tmpBase) && is_dir($this->tmpBase)) {
        (new Filesystem)->deleteDirectory($this->tmpBase);
    }
});

it('emits all four gateway files + a conformance-test skeleton and prints the registration lines', function (): void {
    $this->artisan('payments:make:gateway', ['name' => 'Tap', '--key' => 'tap', '--label' => 'Tap Payments'])
        ->expectsOutputToContain('Created:')
        ->expectsOutputToContain("'tap' => [")
        ->expectsOutputToContain('TapGateway::class')
        ->expectsOutputToContain('GatewayInstallerRegistry')
        ->expectsOutputToContain('TapInstaller')
        ->expectsOutputToContain('TapGatewayConformanceTest.php')
        ->assertExitCode(0);

    $gatewayDir = $this->tmpBase.'/app/Payments/Gateways/Tap';

    foreach (['TapGateway.php', 'TapInstaller.php', 'TapStatusMapper.php', 'TapWebhookParser.php'] as $file) {
        expect($this->tmpFiles->exists($gatewayDir.'/'.$file))->toBeTrue("Expected {$file} to exist.");
    }

    $conformancePath = $this->tmpBase.'/tests/Feature/Gateways/TapGatewayConformanceTest.php';
    expect($this->tmpFiles->exists($conformancePath))->toBeTrue();

    $gatewayContents = $this->tmpFiles->get($gatewayDir.'/TapGateway.php');
    expect($gatewayContents)->toContain('namespace App\\Payments\\Gateways\\Tap;')
        ->toContain('extends AbstractGateway')
        ->toContain("return 'tap';")
        ->toContain('class TapGateway');

    $installerContents = $this->tmpFiles->get($gatewayDir.'/TapInstaller.php');
    expect($installerContents)->toContain('extends AbstractGatewayInstaller')
        ->toContain("return 'Tap Payments';");

    $conformanceContents = $this->tmpFiles->get($conformancePath);
    expect($conformanceContents)->toContain('extends DriverConformanceTest')
        ->toContain('use App\\Payments\\Gateways\\Tap\\TapGateway;');

    // Every generated file is valid, loadable PHP.
    expect((static function () use ($gatewayDir, $conformancePath): bool {
        require_once $gatewayDir.'/TapStatusMapper.php';
        require_once $gatewayDir.'/TapWebhookParser.php';
        require_once $gatewayDir.'/TapGateway.php';
        require_once $gatewayDir.'/TapInstaller.php';
        require_once $conformancePath;

        return class_exists('App\\Payments\\Gateways\\Tap\\TapGateway')
            && class_exists('App\\Payments\\Gateways\\Tap\\TapInstaller')
            && class_exists('App\\Payments\\Gateways\\Tap\\TapStatusMapper')
            && class_exists('App\\Payments\\Gateways\\Tap\\TapWebhookParser')
            && class_exists('Tests\\Feature\\Gateways\\TapGatewayConformanceTest');
    })())->toBeTrue();
});

it('derives a snake_case key and a headline label when neither option is given', function (): void {
    $this->artisan('payments:make:gateway', ['name' => 'PayTabs'])
        ->expectsOutputToContain("'pay_tabs' => [")
        ->assertExitCode(0);

    $contents = $this->tmpFiles->get($this->tmpBase.'/app/Payments/Gateways/PayTabs/PayTabsGateway.php');
    expect($contents)->toContain("return 'pay_tabs';");
});

it('refuses to overwrite without --force', function (): void {
    $this->artisan('payments:make:gateway', ['name' => 'Dup'])->assertExitCode(0);

    $this->artisan('payments:make:gateway', ['name' => 'Dup'])
        ->expectsOutputToContain('already exists')
        ->assertExitCode(1);

    $this->artisan('payments:make:gateway', ['name' => 'Dup', '--force' => true])
        ->assertExitCode(0);
});

it('requires a gateway name', function (): void {
    $this->artisan('payments:make:gateway', [])
        ->expectsOutputToContain('A gateway name is required')
        ->assertExitCode(1);
});
