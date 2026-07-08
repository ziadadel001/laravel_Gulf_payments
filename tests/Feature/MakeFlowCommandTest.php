<?php

declare(strict_types=1);

use Gulf\Payments\Console\Commands\MakeFlowCommand;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

/*
 * WAVE4_BRIEF.md item B: `payments:make:flow` — emits a PaymentFlow skeleton
 * and PRINTS (never auto-writes) the flows config block + registerFlow() line.
 */

beforeEach(function (): void {
    $files = new Filesystem;

    $this->tmpBase = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-make-flow-'.Str::random(12);
    $files->ensureDirectoryExists($this->tmpBase);

    $this->app->setBasePath($this->tmpBase);

    $this->app->singleton(MakeFlowCommand::class);
    /** @var Kernel $kernel */
    $kernel = $this->app->make(Kernel::class);
    $kernel->registerCommand($this->app->make(MakeFlowCommand::class));

    $this->tmpFiles = $files;
});

afterEach(function (): void {
    if (isset($this->tmpBase) && is_dir($this->tmpBase)) {
        (new Filesystem)->deleteDirectory($this->tmpBase);
    }
});

it('emits a PaymentFlow skeleton and prints the flows block + registerFlow() line', function (): void {
    $this->artisan('payments:make:flow', ['name' => 'InstallmentFlow', '--strategy' => 'installment'])
        ->expectsOutputToContain('Flow created')
        ->expectsOutputToContain("'strategy' => 'installment'")
        ->expectsOutputToContain("Payments::registerFlow('installment', \\App\\Payments\\Flows\\InstallmentFlow::class);")
        ->assertExitCode(0);

    $path = $this->tmpBase.'/app/Payments/Flows/InstallmentFlow.php';
    expect($this->tmpFiles->exists($path))->toBeTrue();

    $contents = $this->tmpFiles->get($path);
    expect($contents)->toContain('namespace App\\Payments\\Flows;')
        ->toContain('implements PaymentFlow')
        ->toContain("return 'installment';")
        ->toContain('class InstallmentFlow');

    expect((static function () use ($path): bool {
        require_once $path;

        return class_exists('App\\Payments\\Flows\\InstallmentFlow');
    })())->toBeTrue();
});

it('derives a snake_case strategy name when --strategy is omitted', function (): void {
    $this->artisan('payments:make:flow', ['name' => 'PayByLinkFlow'])
        ->expectsOutputToContain("'strategy' => 'pay_by_link_flow'")
        ->assertExitCode(0);

    $contents = $this->tmpFiles->get($this->tmpBase.'/app/Payments/Flows/PayByLinkFlow.php');
    expect($contents)->toContain("return 'pay_by_link_flow';");
});

it('refuses to overwrite without --force', function (): void {
    $this->artisan('payments:make:flow', ['name' => 'DupFlow'])->assertExitCode(0);

    $this->artisan('payments:make:flow', ['name' => 'DupFlow'])
        ->expectsOutputToContain('already exists')
        ->assertExitCode(1);

    $this->artisan('payments:make:flow', ['name' => 'DupFlow', '--force' => true])
        ->assertExitCode(0);
});

it('requires a flow name', function (): void {
    $this->artisan('payments:make:flow', [])
        ->expectsOutputToContain('A flow name is required')
        ->assertExitCode(1);
});
