<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\Fawry\FawryInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->installer = new FawryInstaller;
});

it('declares its identity and a zero-dependency footprint', function () {
    expect($this->installer->key())->toBe('fawry')
        ->and($this->installer->label())->toBe('Fawry / FawryPay (Egypt — cards, wallets, PayAtFawry cash)')
        // Zero composer dependency (Fawry is HTTP-only, rides SendsHttpRequests).
        ->and($this->installer->composerRequires())->toBe([]);
});

it('surfaces the three FAWRY_* env keys with a staging-safe default', function () {
    $keys = $this->installer->envKeys();

    expect(array_keys($keys))->toBe([
        'FAWRY_MERCHANT_CODE',
        'FAWRY_SECURE_KEY',
        'FAWRY_BASE_URL',
    ])
        // Blank base URL → the staging host (money-safe) is applied by FawryConfig.
        ->and($keys['FAWRY_BASE_URL'])->toBe('');
});

it('publishes the one opt-in POST-forwarding return stub + route', function () {
    $stubs = $this->installer->stubs();

    expect($stubs)->toHaveCount(2)
        ->and($stubs[0])->toBeInstanceOf(InstallStub::class)
        ->and($stubs[0]->destination)->toBe('app/Http/Controllers/Payments/FawryReturnController.php')
        ->and($stubs[0]->strategy)->toBe(MergeStrategy::SkipIfExists)
        ->and($stubs[1]->destination)->toBe('routes/web.php')
        ->and($stubs[1]->strategy)->toBe(MergeStrategy::AppendMarkers)
        ->and($stubs[1]->marker)->toBe('gulf/payments:fawry-return-route');

    // The stub source files exist so `--stubs` never dangles.
    $files = new Filesystem;
    foreach ($stubs as $stub) {
        expect($files->exists($stub->source))->toBeTrue();
    }
});

it('emits the merchant-setup notes the package cannot verify remotely', function () {
    $notes = implode("\n", $this->installer->postInstallNotes());

    expect($notes)->toContain('FAWRY_MERCHANT_CODE')
        ->and($notes)->toContain('FAWRY_SECURE_KEY')
        // The plain-SHA-not-HMAC verify.
        ->and($notes)->toContain('NOT HMAC')
        // The PayAtFawry pending model.
        ->and($notes)->toContain('PayAtFawry')
        ->and($notes)->toContain('referenceNumber')
        // The staging-default host + EGP-only.
        ->and($notes)->toContain('STAGING BY DEFAULT')
        ->and($notes)->toContain('EGP only')
        // The webhook + return wiring + the form-POST render caveat.
        ->and($notes)->toContain('return_url_enabled')
        ->and($notes)->toContain('payments::post-redirect');
});

it('appends the env keys idempotently and records notes on install()', function () {
    $files = new Filesystem;
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-fawry-'.Str::random(10);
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
        ->and($env)->toContain('FAWRY_MERCHANT_CODE=')
        ->and($env)->toContain('FAWRY_SECURE_KEY=')
        ->and($env)->toContain('FAWRY_BASE_URL=')
        ->and($result->notes())->not->toBeEmpty();

    // Re-run is a no-op on the env file (idempotent marker block).
    $rerun = $this->installer->install($ctx);
    expect($files->get($envPath))->toBe($env)
        ->and($rerun->changes())->toBeEmpty();

    $files->deleteDirectory($base);
});

it('reports installed only when merchant_code + secure_key are present', function () {
    $files = new Filesystem;
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-fawry-'.Str::random(10);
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

    // Partial (missing the secure_key) is NOT installed.
    $files->put($envPath, "FAWRY_MERCHANT_CODE=770000017462\n");
    expect($this->installer->isInstalled($ctx))->toBeFalse();

    $files->put($envPath, "FAWRY_MERCHANT_CODE=770000017462\nFAWRY_SECURE_KEY=secret\n");
    expect($this->installer->isInstalled($ctx))->toBeTrue();

    $files->deleteDirectory($base);
});
