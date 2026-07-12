<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\Tap\TapInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->installer = new TapInstaller;
});

it('declares its identity and a zero-dependency footprint', function () {
    expect($this->installer->key())->toBe('tap')
        ->and($this->installer->label())->toBe('Tap Payments (KNET / mada / GCC cards / Apple Pay)')
        // Zero composer dependency (Tap is HTTP-only, rides SendsHttpRequests).
        ->and($this->installer->composerRequires())->toBe([]);
});

it('surfaces the four TAP_* env keys', function () {
    expect(array_keys($this->installer->envKeys()))->toBe([
        'TAP_SECRET_KEY',
        'TAP_BASE_URL',
        'TAP_MERCHANT_ID',
        'TAP_LANG_CODE',
    ]);
});

it('publishes the one opt-in return-forwarding stub + route', function () {
    $stubs = $this->installer->stubs();

    expect($stubs)->toHaveCount(2)
        ->and($stubs[0])->toBeInstanceOf(InstallStub::class)
        ->and($stubs[0]->destination)->toBe('app/Http/Controllers/Payments/TapReturnController.php')
        ->and($stubs[0]->strategy)->toBe(MergeStrategy::SkipIfExists)
        ->and($stubs[1]->destination)->toBe('routes/web.php')
        ->and($stubs[1]->strategy)->toBe(MergeStrategy::AppendMarkers)
        ->and($stubs[1]->marker)->toBe('gulf/payments:tap-return-route');

    // The stub source files exist so `--stubs` never dangles.
    $files = new Filesystem;
    foreach ($stubs as $stub) {
        expect($files->exists($stub->source))->toBeTrue();
    }
});

it('emits the merchant-setup notes the package cannot verify remotely', function () {
    $notes = implode("\n", $this->installer->postInstallNotes());

    expect($notes)->toContain('TAP_SECRET_KEY')
        // The single sk_ key both bearers AND signs the hashstring.
        ->and($notes)->toContain('hashstring')
        ->and($notes)->toContain('NO separate webhook secret')
        // Single host / key-prefix environment model.
        ->and($notes)->toContain('api.tap.company')
        ->and($notes)->toContain('sk_test_')
        // Route wiring.
        ->and($notes)->toContain('payments/webhook/tap')
        ->and($notes)->toContain('return_url_enabled')
        // Sandbox test cards + zero-code defaults + amount-format Open Decision.
        ->and($notes)->toContain('8888880000000001')
        ->and($notes)->toContain('defaults')
        ->and($notes)->toContain('x_amount3.000');
});

it('appends the env keys idempotently and records notes on install()', function () {
    $files = new Filesystem;
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-tap-'.Str::random(10);
    $files->ensureDirectoryExists($base);
    $envPath = $base.DIRECTORY_SEPARATOR.'.env';
    $envExamplePath = $base.DIRECTORY_SEPARATOR.'.env.example';
    $files->put($envPath, "APP_NAME=Testing\n");
    $files->put($envExamplePath, "APP_NAME=Testing\n");

    $ctx = new InstallContext(
        files: $files,
        basePath: $base,
        envPath: $envPath,
        envExamplePath: $envExamplePath,
        interactive: false,
    );

    $result = $this->installer->install($ctx);
    $env = $files->get($envPath);

    expect($result->ok())->toBeTrue()
        ->and($env)->toContain('TAP_SECRET_KEY=')
        ->and($env)->toContain('TAP_BASE_URL=')
        ->and($result->notes())->not->toBeEmpty();

    // Re-run is a no-op on the env file (idempotent marker block).
    $rerun = $this->installer->install($ctx);
    expect($files->get($envPath))->toBe($env)
        ->and($rerun->changes())->toBeEmpty();

    $files->deleteDirectory($base);
});

it('reports installed only when TAP_SECRET_KEY is present', function () {
    $files = new Filesystem;
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-tap-'.Str::random(10);
    $files->ensureDirectoryExists($base);
    $envPath = $base.DIRECTORY_SEPARATOR.'.env';

    $ctx = new InstallContext(
        files: $files,
        basePath: $base,
        envPath: $envPath,
        envExamplePath: $base.DIRECTORY_SEPARATOR.'.env.example',
        interactive: false,
    );

    $files->put($envPath, "APP_NAME=Testing\n");
    expect($this->installer->isInstalled($ctx))->toBeFalse();

    $files->put($envPath, "TAP_SECRET_KEY=sk_test_x\n");
    expect($this->installer->isInstalled($ctx))->toBeTrue();

    $files->deleteDirectory($base);
});
