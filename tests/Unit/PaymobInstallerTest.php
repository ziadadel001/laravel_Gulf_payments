<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\Paymob\PaymobInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->installer = new PaymobInstaller;
});

it('declares its identity and a zero-dependency footprint', function () {
    expect($this->installer->key())->toBe('paymob')
        ->and($this->installer->label())->toBe('Paymob (Egypt / KSA / UAE / Oman)')
        // The first driver with NO composer dependency (rides SendsHttpRequests).
        ->and($this->installer->composerRequires())->toBe([]);
});

it('surfaces the six PAYMOB_* env keys', function () {
    expect(array_keys($this->installer->envKeys()))->toBe([
        'PAYMOB_SECRET_KEY',
        'PAYMOB_PUBLIC_KEY',
        'PAYMOB_API_KEY',
        'PAYMOB_HMAC_SECRET',
        'PAYMOB_INTEGRATION_CARD',
        'PAYMOB_INTEGRATION_WALLET',
        'PAYMOB_BASE_URL',
    ]);
});

it('publishes the one opt-in return-forwarding stub + route', function () {
    $stubs = $this->installer->stubs();

    expect($stubs)->toHaveCount(2)
        ->and($stubs[0])->toBeInstanceOf(InstallStub::class)
        ->and($stubs[0]->destination)->toBe('app/Http/Controllers/Payments/PaymobReturnController.php')
        ->and($stubs[0]->strategy)->toBe(MergeStrategy::SkipIfExists)
        ->and($stubs[1]->destination)->toBe('routes/web.php')
        ->and($stubs[1]->strategy)->toBe(MergeStrategy::AppendMarkers);

    // The stub source files exist so `--stubs` never dangles.
    $files = new Filesystem;
    foreach ($stubs as $stub) {
        expect($files->exists($stub->source))->toBeTrue();
    }
});

it('emits the merchant-setup notes the package cannot verify remotely', function () {
    $notes = implode("\n", $this->installer->postInstallNotes());

    expect($notes)->toContain('PAYMOB_SECRET_KEY')
        ->and($notes)->toContain('PAYMOB_HMAC_SECRET')
        ->and($notes)->toContain('Developers -> Webhooks')
        // Callback + return route wiring.
        ->and($notes)->toContain('payments/webhook/paymob')
        ->and($notes)->toContain('/return')
        ->and($notes)->toContain('return_url_enabled')
        // The dashboard-only requirements + region base URLs.
        ->and($notes)->toContain('Auth/Cap')
        ->and($notes)->toContain('ksa.paymob.com')
        ->and($notes)->toContain('uae.paymob.com')
        ->and($notes)->toContain('oman.paymob.com');
});

it('appends the env keys idempotently and records notes on install()', function () {
    $files = new Filesystem;
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-paymob-'.Str::random(10);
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
        ->and($env)->toContain('PAYMOB_SECRET_KEY=')
        ->and($env)->toContain('PAYMOB_HMAC_SECRET=')
        ->and($env)->toContain('PAYMOB_INTEGRATION_CARD=')
        ->and($result->notes())->not->toBeEmpty();

    // Re-run is a no-op on the env file (idempotent marker block).
    $rerun = $this->installer->install($ctx);
    expect($files->get($envPath))->toBe($env)
        ->and($rerun->changes())->toBeEmpty();

    $files->deleteDirectory($base);
});
