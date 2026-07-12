<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\PayTabs\PayTabsInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->installer = new PayTabsInstaller;
});

it('declares its identity and a zero-dependency footprint', function () {
    expect($this->installer->key())->toBe('paytabs')
        ->and($this->installer->label())->toBe('PayTabs (mada / cards — KSA / UAE / Egypt / GCC)')
        // Zero composer dependency (PayTabs is HTTP-only, rides SendsHttpRequests).
        ->and($this->installer->composerRequires())->toBe([]);
});

it('surfaces the four PAYTABS_* env keys', function () {
    expect(array_keys($this->installer->envKeys()))->toBe([
        'PAYTABS_PROFILE_ID',
        'PAYTABS_SERVER_KEY',
        'PAYTABS_CLIENT_KEY',
        'PAYTABS_BASE_URL',
    ]);
});

it('publishes the one opt-in POST-forwarding return stub + route', function () {
    $stubs = $this->installer->stubs();

    expect($stubs)->toHaveCount(2)
        ->and($stubs[0])->toBeInstanceOf(InstallStub::class)
        ->and($stubs[0]->destination)->toBe('app/Http/Controllers/Payments/PayTabsReturnController.php')
        ->and($stubs[0]->strategy)->toBe(MergeStrategy::SkipIfExists)
        ->and($stubs[1]->destination)->toBe('routes/web.php')
        ->and($stubs[1]->strategy)->toBe(MergeStrategy::AppendMarkers)
        ->and($stubs[1]->marker)->toBe('gulf/payments:paytabs-return-route');

    // The stub source files exist so `--stubs` never dangles.
    $files = new Filesystem;
    foreach ($stubs as $stub) {
        expect($files->exists($stub->source))->toBeTrue();
    }
});

it('emits the merchant-setup notes the package cannot verify remotely', function () {
    $notes = implode("\n", $this->installer->postInstallNotes());

    expect($notes)->toContain('PAYTABS_PROFILE_ID')
        ->and($notes)->toContain('PAYTABS_SERVER_KEY')
        // The region/profile/key three-way pairing + the auth-failed symptom.
        ->and($notes)->toContain('(E): Authentication failed')
        ->and($notes)->toContain('https://secure.paytabs.sa')
        // NO separate webhook secret; RAW (non-Bearer) auth; dual-scheme verify.
        ->and($notes)->toContain('NO separate webhook secret')
        ->and($notes)->toContain('NOT Bearer')
        // The HTTPS-callback rule + 5x IPN retries.
        ->and($notes)->toContain('EMPTY body')
        ->and($notes)->toContain('5×')
        // Route wiring + dashboard-gated test cards.
        ->and($notes)->toContain('return_url_enabled')
        ->and($notes)->toContain('Test cards live in the merchant DASHBOARD');
});

it('appends the env keys idempotently and records notes on install()', function () {
    $files = new Filesystem;
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-paytabs-'.Str::random(10);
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
        ->and($env)->toContain('PAYTABS_PROFILE_ID=')
        ->and($env)->toContain('PAYTABS_SERVER_KEY=')
        ->and($env)->toContain('PAYTABS_BASE_URL=')
        ->and($result->notes())->not->toBeEmpty();

    // Re-run is a no-op on the env file (idempotent marker block).
    $rerun = $this->installer->install($ctx);
    expect($files->get($envPath))->toBe($env)
        ->and($rerun->changes())->toBeEmpty();

    $files->deleteDirectory($base);
});

it('reports installed only when profile_id + server_key + base_url are all present', function () {
    $files = new Filesystem;
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-paytabs-'.Str::random(10);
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

    // Partial (missing base_url) is NOT installed.
    $files->put($envPath, "PAYTABS_PROFILE_ID=83061\nPAYTABS_SERVER_KEY=SJ_x\n");
    expect($this->installer->isInstalled($ctx))->toBeFalse();

    $files->put($envPath, "PAYTABS_PROFILE_ID=83061\nPAYTABS_SERVER_KEY=SJ_x\nPAYTABS_BASE_URL=https://secure.paytabs.sa\n");
    expect($this->installer->isInstalled($ctx))->toBeTrue();

    $files->deleteDirectory($base);
});
