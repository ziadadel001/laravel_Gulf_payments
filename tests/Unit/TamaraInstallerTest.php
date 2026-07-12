<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\Tamara\TamaraInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallStub;
use Gulf\Payments\Installer\MergeStrategy;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->installer = new TamaraInstaller;
});

it('declares its identity and a zero-dependency footprint', function () {
    expect($this->installer->key())->toBe('tamara')
        ->and($this->installer->label())->toBe('Tamara (BNPL — KSA / UAE / Bahrain / Kuwait / Oman)')
        // Zero composer dependency (rides SendsHttpRequests; hand-rolled JWT verify).
        ->and($this->installer->composerRequires())->toBe([]);
});

it('surfaces the four TAMARA_* env keys', function () {
    expect(array_keys($this->installer->envKeys()))->toBe([
        'TAMARA_API_TOKEN',
        'TAMARA_NOTIFICATION_TOKEN',
        'TAMARA_BASE_URL',
        'TAMARA_AUTO_AUTHORISE',
    ]);
});

it('publishes the one opt-in return-forwarding stub + route', function () {
    $stubs = $this->installer->stubs();

    expect($stubs)->toHaveCount(2)
        ->and($stubs[0])->toBeInstanceOf(InstallStub::class)
        ->and($stubs[0]->destination)->toBe('app/Http/Controllers/Payments/TamaraReturnController.php')
        ->and($stubs[0]->strategy)->toBe(MergeStrategy::SkipIfExists)
        ->and($stubs[1]->destination)->toBe('routes/web.php')
        ->and($stubs[1]->strategy)->toBe(MergeStrategy::AppendMarkers)
        ->and($stubs[1]->marker)->toBe('gulf/payments:tamara-return-route');

    // The stub source files exist so `--stubs` never dangles.
    $files = new Filesystem;
    foreach ($stubs as $stub) {
        expect($files->exists($stub->source))->toBeTrue();
    }
});

it('emits the operational setup notes the package cannot verify remotely', function () {
    $notes = implode("\n", $this->installer->postInstallNotes());

    expect($notes)->toContain('TAMARA_API_TOKEN')
        ->and($notes)->toContain('TAMARA_NOTIFICATION_TOKEN')
        // The authorise seam operational requirements — the two load-bearing notes.
        ->and($notes)->toContain('QUEUE WORKER')
        ->and($notes)->toContain('queue:work')
        ->and($notes)->toContain('Authorization')
        ->and($notes)->toContain('CGIPassAuth')
        // Webhook registration (order_approved MANDATORY) + reconcile cadence.
        ->and($notes)->toContain('order_approved')
        ->and($notes)->toContain('payments/webhook/tamara')
        ->and($notes)->toContain('ReconcilePendingPayments')
        ->and($notes)->toContain('return_url_enabled')
        // Environment / auto_authorise / test identity.
        ->and($notes)->toContain('api-sandbox.tamara.co')
        ->and($notes)->toContain('api.tamara.co')
        ->and($notes)->toContain('auto_authorise')
        ->and($notes)->toContain('otp.success@tamara.ai')
        ->and($notes)->toContain('tamara_ref');
});

it('appends the env keys idempotently and records notes on install()', function () {
    $files = new Filesystem;
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-tamara-'.Str::random(10);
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
        ->and($env)->toContain('TAMARA_API_TOKEN=')
        ->and($env)->toContain('TAMARA_NOTIFICATION_TOKEN=')
        ->and($env)->toContain('TAMARA_BASE_URL=')
        // Written EXPLICITLY as =true (not blank): env('TAMARA_AUTO_AUTHORISE', true)
        // returns '' for a present-but-blank key and (bool)'' silently disabled the seam.
        ->and($env)->toContain('TAMARA_AUTO_AUTHORISE=true')
        ->and($result->notes())->not->toBeEmpty();

    // Re-run is a no-op on the env file (idempotent marker block).
    $rerun = $this->installer->install($ctx);
    expect($files->get($envPath))->toBe($env)
        ->and($rerun->changes())->toBeEmpty();

    $files->deleteDirectory($base);
});

it('reports installed only when the two required env keys are present', function () {
    $files = new Filesystem;
    $base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-tamara-'.Str::random(10);
    $files->ensureDirectoryExists($base);
    $envPath = $base.DIRECTORY_SEPARATOR.'.env';

    $ctx = new InstallContext(
        files: $files,
        basePath: $base,
        envPath: $envPath,
        envExamplePath: $base.DIRECTORY_SEPARATOR.'.env.example',
        interactive: false,
    );

    // api_token alone is not enough — the notification_token is required to verify webhooks.
    $files->put($envPath, "TAMARA_API_TOKEN=tamara_api_x\n");
    expect($this->installer->isInstalled($ctx))->toBeFalse();

    $files->put($envPath, "TAMARA_API_TOKEN=tamara_api_x\nTAMARA_NOTIFICATION_TOKEN=notif_x\n");
    expect($this->installer->isInstalled($ctx))->toBeTrue();

    $files->deleteDirectory($base);
});
