<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->installer = new MyFatoorahInstaller;
});

it('declares its identity and a zero-dependency footprint', function () {
    expect($this->installer->key())->toBe('myfatoorah')
        ->and($this->installer->label())->toBe('MyFatoorah (Kuwait / GCC / MENA)')
        // A zero-new-dependency driver (rides SendsHttpRequests), like Paymob.
        ->and($this->installer->composerRequires())->toBe([]);
});

it('surfaces the three MYFATOORAH_* env keys', function () {
    expect(array_keys($this->installer->envKeys()))->toBe([
        'MYFATOORAH_API_TOKEN',
        'MYFATOORAH_WEBHOOK_SECRET',
        'MYFATOORAH_BASE_URL',
    ]);
});

it('publishes the one opt-in return-forwarding stub + route', function () {
    $stubs = $this->installer->stubs();

    expect($stubs)->toHaveCount(2)
        ->and($stubs[0])->toBeInstanceOf(InstallStub::class)
        ->and($stubs[0]->destination)->toBe('app/Http/Controllers/Payments/MyFatoorahReturnController.php')
        ->and($stubs[0]->strategy)->toBe(MergeStrategy::SkipIfExists)
        ->and($stubs[1]->destination)->toBe('routes/web.php')
        ->and($stubs[1]->strategy)->toBe(MergeStrategy::AppendMarkers)
        ->and($stubs[1]->marker)->toBe('gulf/payments:myfatoorah-return-route');

    // The stub source files exist so `--stubs` never dangles.
    $files = new Filesystem;
    foreach ($stubs as $stub) {
        expect($files->exists($stub->source))->toBeTrue();
    }
});

it('emits the merchant-setup notes the package cannot verify remotely', function () {
    $notes = implode("\n", $this->installer->postInstallNotes());

    expect($notes)->toContain('MYFATOORAH_API_TOKEN')
        ->and($notes)->toContain('MYFATOORAH_WEBHOOK_SECRET')
        // Webhook V2 + the two events.
        ->and($notes)->toContain('Webhook V2')
        ->and($notes)->toContain('PAYMENT_STATUS_CHANGED')
        ->and($notes)->toContain('REFUND_STATUS_CHANGED')
        // Callback + return route wiring.
        ->and($notes)->toContain('payments/webhook/myfatoorah')
        ->and($notes)->toContain('/return')
        ->and($notes)->toContain('return_url_enabled')
        // Country-scoped token + the per-country base URLs (sandbox default + live hosts).
        ->and($notes)->toContain('COUNTRY-SCOPED')
        ->and($notes)->toContain('apitest.myfatoorah.com')
        ->and($notes)->toContain('api-ae.myfatoorah.com')
        ->and($notes)->toContain('api-sa.myfatoorah.com')
        ->and($notes)->toContain('api-qa.myfatoorah.com')
        ->and($notes)->toContain('api-eg.myfatoorah.com')
        // The no-idempotency refund warning + the Open-Decision-1 HMAC caveat.
        ->and($notes)->toContain('one refund request')
        ->and($notes)->toContain('HMAC field order');
});

it('appends the env keys idempotently and records notes on install()', function () {
    $files = new Filesystem;
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-myfatoorah-'.Str::random(10);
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
        ->and($env)->toContain('MYFATOORAH_API_TOKEN=')
        ->and($env)->toContain('MYFATOORAH_WEBHOOK_SECRET=')
        ->and($env)->toContain('MYFATOORAH_BASE_URL=')
        ->and($result->notes())->not->toBeEmpty();

    // Re-run is a no-op on the env file (idempotent marker block).
    $rerun = $this->installer->install($ctx);
    expect($files->get($envPath))->toBe($env)
        ->and($rerun->changes())->toBeEmpty();

    $files->deleteDirectory($base);
});

it('reports installed only once both required keys are present', function () {
    $files = new Filesystem;
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-myfatoorah-'.Str::random(10);
    $files->ensureDirectoryExists($base);
    $envPath = $base.DIRECTORY_SEPARATOR.'.env';
    $ctx = new InstallContext(
        files: $files,
        basePath: $base,
        envPath: $envPath,
        envExamplePath: $base.DIRECTORY_SEPARATOR.'.env.example',
        interactive: false,
    );

    // Only the token — not yet installed (webhook secret is also required).
    $files->put($envPath, "MYFATOORAH_API_TOKEN=SK_KWT_x\n");
    expect($this->installer->isInstalled($ctx))->toBeFalse();

    // Both required keys present — installed. (base_url stays optional.)
    $files->put($envPath, "MYFATOORAH_API_TOKEN=SK_KWT_x\nMYFATOORAH_WEBHOOK_SECRET=wh_y\n");
    expect($this->installer->isInstalled($ctx))->toBeTrue();

    $files->deleteDirectory($base);
});
