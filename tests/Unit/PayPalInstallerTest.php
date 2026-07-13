<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\PayPal\PayPalInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->installer = new PayPalInstaller;
});

it('declares its identity and a zero-dependency footprint', function () {
    expect($this->installer->key())->toBe('paypal')
        ->and($this->installer->label())->toBe('PayPal (global — hosted approve-redirect, Orders v2)')
        // Zero composer dependency (PayPal is HTTP-only + ext-openssl + core crc32, no SDK).
        ->and($this->installer->composerRequires())->toBe([]);
});

it('surfaces the four PAYPAL_* env keys with a sandbox-safe default', function () {
    $keys = $this->installer->envKeys();

    expect(array_keys($keys))->toBe([
        'PAYPAL_CLIENT_ID',
        'PAYPAL_CLIENT_SECRET',
        'PAYPAL_WEBHOOK_ID',
        'PAYPAL_BASE_URL',
    ])
        // Blank base URL → the sandbox host (money-safe) is applied by PayPalConfig.
        ->and($keys['PAYPAL_BASE_URL'])->toBe('');
});

it('publishes the one opt-in return stub + route', function () {
    $stubs = $this->installer->stubs();

    expect($stubs)->toHaveCount(2)
        ->and($stubs[0])->toBeInstanceOf(InstallStub::class)
        ->and($stubs[0]->destination)->toBe('app/Http/Controllers/Payments/PayPalReturnController.php')
        ->and($stubs[0]->strategy)->toBe(MergeStrategy::SkipIfExists)
        ->and($stubs[1]->destination)->toBe('routes/web.php')
        ->and($stubs[1]->strategy)->toBe(MergeStrategy::AppendMarkers)
        ->and($stubs[1]->marker)->toBe('gulf/payments:paypal-return-route');

    // The stub source files exist so `--stubs` never dangles.
    $files = new Filesystem;
    foreach ($stubs as $stub) {
        expect($files->exists($stub->source))->toBeTrue();
    }
});

it('emits the merchant-setup notes the package cannot verify remotely', function () {
    $notes = implode("\n", $this->installer->postInstallNotes());

    expect($notes)->toContain('PAYPAL_CLIENT_ID')
        ->and($notes)->toContain('PAYPAL_CLIENT_SECRET')
        // The webhook subscription id is the verify anchor.
        ->and($notes)->toContain('PAYPAL_WEBHOOK_ID')
        ->and($notes)->toContain('Webhook ID')
        // The asymmetric (non-HMAC) verify.
        ->and($notes)->toContain('NOT HMAC')
        // The queue worker + reconcile backstop.
        ->and($notes)->toContain('QUEUE WORKER')
        ->and($notes)->toContain('ReconcilePendingPayments')
        // Sandbox default + the return wiring + the HUF/TWD caveat.
        ->and($notes)->toContain('SANDBOX BY DEFAULT')
        ->and($notes)->toContain('return_url_enabled')
        ->and($notes)->toContain('HUF and TWD');
});

it('appends the env keys idempotently and records notes on install()', function () {
    $files = new Filesystem;
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-paypal-'.Str::random(10);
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
        ->and($env)->toContain('PAYPAL_CLIENT_ID=')
        ->and($env)->toContain('PAYPAL_CLIENT_SECRET=')
        ->and($env)->toContain('PAYPAL_WEBHOOK_ID=')
        ->and($env)->toContain('PAYPAL_BASE_URL=')
        ->and($result->notes())->not->toBeEmpty();

    // Re-run is a no-op on the env file (idempotent marker block).
    $rerun = $this->installer->install($ctx);
    expect($files->get($envPath))->toBe($env)
        ->and($rerun->changes())->toBeEmpty();

    $files->deleteDirectory($base);
});

it('reports installed only when client_id + client_secret + webhook_id are present', function () {
    $files = new Filesystem;
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-paypal-'.Str::random(10);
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

    // Partial (missing the webhook_id) is NOT installed — the verify anchor is required.
    $files->put($envPath, "PAYPAL_CLIENT_ID=AY\nPAYPAL_CLIENT_SECRET=EL\n");
    expect($this->installer->isInstalled($ctx))->toBeFalse();

    $files->put($envPath, "PAYPAL_CLIENT_ID=AY\nPAYPAL_CLIENT_SECRET=EL\nPAYPAL_WEBHOOK_ID=WH-1\n");
    expect($this->installer->isInstalled($ctx))->toBeTrue();

    $files->deleteDirectory($base);
});
