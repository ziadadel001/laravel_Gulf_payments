<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\Tabby\TabbyInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->installer = new TabbyInstaller;
});

it('declares its identity and a zero-dependency footprint', function () {
    expect($this->installer->key())->toBe('tabby')
        ->and($this->installer->label())->toBe('Tabby (BNPL — KSA / UAE / Kuwait)')
        // Zero composer dependency (rides SendsHttpRequests), like Paymob / MyFatoorah.
        ->and($this->installer->composerRequires())->toBe([]);
});

it('surfaces the five TABBY_* env keys', function () {
    expect(array_keys($this->installer->envKeys()))->toBe([
        'TABBY_SECRET_KEY',
        'TABBY_MERCHANT_CODE',
        'TABBY_WEBHOOK_SECRET',
        'TABBY_WEBHOOK_SECRET_HEADER',
        'TABBY_BASE_URL',
    ]);
});

it('publishes the one opt-in return-forwarding stub + route', function () {
    $stubs = $this->installer->stubs();

    expect($stubs)->toHaveCount(2)
        ->and($stubs[0])->toBeInstanceOf(InstallStub::class)
        ->and($stubs[0]->destination)->toBe('app/Http/Controllers/Payments/TabbyReturnController.php')
        ->and($stubs[0]->strategy)->toBe(MergeStrategy::SkipIfExists)
        ->and($stubs[1]->destination)->toBe('routes/web.php')
        ->and($stubs[1]->strategy)->toBe(MergeStrategy::AppendMarkers)
        ->and($stubs[1]->marker)->toBe('gulf/payments:tabby-return-route');

    // The stub source files exist so `--stubs` never dangles.
    $files = new Filesystem;
    foreach ($stubs as $stub) {
        expect($files->exists($stub->source))->toBeTrue();
    }
});

it('emits the merchant-setup notes the package cannot verify remotely', function () {
    $notes = implode("\n", $this->installer->postInstallNotes());

    expect($notes)->toContain('TABBY_SECRET_KEY')
        ->and($notes)->toContain('TABBY_MERCHANT_CODE')
        // API webhook registration (static header, not HMAC) + X-Merchant-Code.
        ->and($notes)->toContain('/api/v1/webhooks')
        ->and($notes)->toContain('X-Merchant-Code')
        ->and($notes)->toContain('shared-secret header')
        // Region base URLs + route wiring.
        ->and($notes)->toContain('api.tabby.ai')
        ->and($notes)->toContain('api.tabby.sa')
        ->and($notes)->toContain('payments/webhook/tabby')
        ->and($notes)->toContain('return_url_enabled')
        // Test credentials + the zero-code defaults guidance + Open Decision 1.
        ->and($notes)->toContain('otp.rejected@tabby.ai')
        ->and($notes)->toContain('defaults')
        ->and($notes)->toContain('tabby_ref');
});

it('appends the env keys idempotently and records notes on install()', function () {
    $files = new Filesystem;
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-tabby-'.Str::random(10);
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
        ->and($env)->toContain('TABBY_SECRET_KEY=')
        ->and($env)->toContain('TABBY_MERCHANT_CODE=')
        ->and($env)->toContain('TABBY_WEBHOOK_SECRET=')
        ->and($result->notes())->not->toBeEmpty();

    // Re-run is a no-op on the env file (idempotent marker block).
    $rerun = $this->installer->install($ctx);
    expect($files->get($envPath))->toBe($env)
        ->and($rerun->changes())->toBeEmpty();

    $files->deleteDirectory($base);
});

it('reports installed only when the three required env keys are present', function () {
    $files = new Filesystem;
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-tabby-'.Str::random(10);
    $files->ensureDirectoryExists($base);
    $envPath = $base.DIRECTORY_SEPARATOR.'.env';

    $ctx = new InstallContext(
        files: $files,
        basePath: $base,
        envPath: $envPath,
        envExamplePath: $base.DIRECTORY_SEPARATOR.'.env.example',
        interactive: false,
    );

    $files->put($envPath, "TABBY_SECRET_KEY=sk_test_x\nTABBY_MERCHANT_CODE=ae\n");
    expect($this->installer->isInstalled($ctx))->toBeFalse();

    $files->put($envPath, "TABBY_SECRET_KEY=sk_test_x\nTABBY_MERCHANT_CODE=ae\nTABBY_WEBHOOK_SECRET=whsec\n");
    expect($this->installer->isInstalled($ctx))->toBeTrue();

    $files->deleteDirectory($base);
});
