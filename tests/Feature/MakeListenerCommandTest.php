<?php

declare(strict_types=1);

use Gulf\Payments\Console\Commands\MakeListenerCommand;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

/*
 * WAVE3_BRIEF item E: `payments:make:listener` — emits a
 * Listeners\ScopedPaymentListener subclass and PRINTS the registration line;
 * it never edits any provider.
 */

beforeEach(function (): void {
    $files = new Filesystem;

    $this->tmpBase = sys_get_temp_dir().DIRECTORY_SEPARATOR.'gulf-make-listener-'.Str::random(12);
    $files->ensureDirectoryExists($this->tmpBase);

    $this->app->setBasePath($this->tmpBase);

    $this->app->singleton(MakeListenerCommand::class);
    /** @var Kernel $kernel */
    $kernel = $this->app->make(Kernel::class);
    $kernel->registerCommand($this->app->make(MakeListenerCommand::class));

    $this->tmpFiles = $files;
});

afterEach(function (): void {
    if (isset($this->tmpBase) && is_dir($this->tmpBase)) {
        (new Filesystem)->deleteDirectory($this->tmpBase);
    }
});

it('emits a ScopedPaymentListener subclass and prints the registration line', function (): void {
    $this->artisan('payments:make:listener', ['name' => 'SendReceiptEmail', '--event' => 'PaymentCaptured'])
        ->expectsOutputToContain('Listener created')
        ->expectsOutputToContain('PaymentCaptured::class => [')
        ->expectsOutputToContain('SendReceiptEmail::class')
        ->assertExitCode(0);

    $path = $this->tmpBase.'/app/Listeners/SendReceiptEmail.php';
    expect($this->tmpFiles->exists($path))->toBeTrue();

    $contents = $this->tmpFiles->get($path);

    expect($contents)->toContain('extends ScopedPaymentListener')
        ->toContain('use Gulf\\Payments\\Events\\PaymentCaptured;')
        ->toContain('class SendReceiptEmail');

    expect((static function () use ($path): bool {
        require_once $path;

        return class_exists('App\\Listeners\\SendReceiptEmail');
    })())->toBeTrue();
});

it('requires --event', function (): void {
    $this->artisan('payments:make:listener', ['name' => 'NoEvent'])
        ->expectsOutputToContain('--event is required')
        ->assertExitCode(1);
});

it('refuses to overwrite without --force', function (): void {
    $this->artisan('payments:make:listener', ['name' => 'Dup', '--event' => 'PaymentCaptured'])->assertExitCode(0);

    $this->artisan('payments:make:listener', ['name' => 'Dup', '--event' => 'PaymentCaptured'])
        ->expectsOutputToContain('already exists')
        ->assertExitCode(1);

    $this->artisan('payments:make:listener', ['name' => 'Dup', '--event' => 'PaymentCaptured', '--force' => true])
        ->assertExitCode(0);
});

it('accepts a fully-qualified event class name', function (): void {
    $this->artisan('payments:make:listener', ['name' => 'FqcnListener', '--event' => 'Gulf\\Payments\\Events\\PaymentRefunded'])
        ->assertExitCode(0);

    $contents = $this->tmpFiles->get($this->tmpBase.'/app/Listeners/FqcnListener.php');
    expect($contents)->toContain('use Gulf\\Payments\\Events\\PaymentRefunded;');
});
