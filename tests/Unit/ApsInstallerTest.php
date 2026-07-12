<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\Aps\ApsInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->installer = new ApsInstaller;
});

it('declares its identity and a zero-dependency footprint', function () {
    expect($this->installer->key())->toBe('aps')
        ->and($this->installer->label())->toBe('Amazon Payment Services (ex-PayFort — cards/mada, Egypt/UAE/KSA/GCC)')
        // Zero composer dependency (APS is HTTP-only, rides SendsHttpRequests).
        ->and($this->installer->composerRequires())->toBe([]);
});

it('surfaces the seven APS_* env keys with sane defaults', function () {
    $keys = $this->installer->envKeys();

    expect(array_keys($keys))->toBe([
        'APS_ACCESS_CODE',
        'APS_MERCHANT_IDENTIFIER',
        'APS_SHA_REQUEST_PHRASE',
        'APS_SHA_RESPONSE_PHRASE',
        'APS_SHA_TYPE',
        'APS_TEST_MODE',
        'APS_DEFAULT_CUSTOMER_EMAIL',
    ])
        ->and($keys['APS_SHA_TYPE'])->toBe('sha256')
        ->and($keys['APS_TEST_MODE'])->toBe('true');
});

it('publishes the one opt-in POST-forwarding return stub + route', function () {
    $stubs = $this->installer->stubs();

    expect($stubs)->toHaveCount(2)
        ->and($stubs[0])->toBeInstanceOf(InstallStub::class)
        ->and($stubs[0]->destination)->toBe('app/Http/Controllers/Payments/ApsReturnController.php')
        ->and($stubs[0]->strategy)->toBe(MergeStrategy::SkipIfExists)
        ->and($stubs[1]->destination)->toBe('routes/web.php')
        ->and($stubs[1]->strategy)->toBe(MergeStrategy::AppendMarkers)
        ->and($stubs[1]->marker)->toBe('gulf/payments:aps-return-route');

    // The stub source files exist so `--stubs` never dangles.
    $files = new Filesystem;
    foreach ($stubs as $stub) {
        expect($files->exists($stub->source))->toBeTrue();
    }
});

it('emits the merchant-setup notes the package cannot verify remotely', function () {
    $notes = implode("\n", $this->installer->postInstallNotes());

    expect($notes)->toContain('APS_SHA_REQUEST_PHRASE')
        ->and($notes)->toContain('APS_SHA_RESPONSE_PHRASE')
        // The two-phrase pairing + the crossed-phrase 008 symptom + the SHA-Type match.
        ->and($notes)->toContain('message code 008')
        ->and($notes)->toContain('NEVER swap them')
        ->and($notes)->toContain('APS_SHA_TYPE')
        // The form-POST redirect caveat.
        ->and($notes)->toContain('payments::post-redirect')
        ->and($notes)->toContain('redirectUrl() alone is NOT enough')
        // The dashboard Feedback URLs + minor-unit amounts + full-only void + return route.
        ->and($notes)->toContain('Direct Transaction Feedback')
        ->and($notes)->toContain('MINOR-UNIT')
        ->and($notes)->toContain('FULL-ONLY')
        ->and($notes)->toContain('return_url_enabled');
});

it('appends the env keys idempotently and records notes on install()', function () {
    $files = new Filesystem;
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-aps-'.Str::random(10);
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
        ->and($env)->toContain('APS_ACCESS_CODE=')
        ->and($env)->toContain('APS_SHA_REQUEST_PHRASE=')
        ->and($env)->toContain('APS_SHA_RESPONSE_PHRASE=')
        ->and($env)->toContain('APS_SHA_TYPE=sha256')
        ->and($result->notes())->not->toBeEmpty();

    // Re-run is a no-op on the env file (idempotent marker block).
    $rerun = $this->installer->install($ctx);
    expect($files->get($envPath))->toBe($env)
        ->and($rerun->changes())->toBeEmpty();

    $files->deleteDirectory($base);
});

it('reports installed only when access_code + merchant_identifier + BOTH phrases are present', function () {
    $files = new Filesystem;
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-aps-'.Str::random(10);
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

    // Partial (missing the RESPONSE phrase) is NOT installed.
    $files->put($envPath, "APS_ACCESS_CODE=AC\nAPS_MERCHANT_IDENTIFIER=MID\nAPS_SHA_REQUEST_PHRASE=req\n");
    expect($this->installer->isInstalled($ctx))->toBeFalse();

    $files->put($envPath, "APS_ACCESS_CODE=AC\nAPS_MERCHANT_IDENTIFIER=MID\nAPS_SHA_REQUEST_PHRASE=req\nAPS_SHA_RESPONSE_PHRASE=resp\n");
    expect($this->installer->isInstalled($ctx))->toBeTrue();

    $files->deleteDirectory($base);
});
