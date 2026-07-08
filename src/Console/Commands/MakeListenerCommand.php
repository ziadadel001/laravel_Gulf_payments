<?php

declare(strict_types=1);

namespace Gulf\Payments\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

/**
 * `php artisan payments:make:listener {name} --event=PaymentCaptured`
 * (WAVE3_BRIEF item E) — emits a Listeners\ScopedPaymentListener subclass into
 * the app and PRINTS the EventServiceProvider registration line. It NEVER
 * edits the app's EventServiceProvider (mirrors the installer's
 * "instruct, never silently rewrite" philosophy).
 */
final class MakeListenerCommand extends Command
{
    /** @var string */
    protected $signature = 'payments:make:listener
        {name : The class name, e.g. SendReceiptEmail}
        {--event= : The domain event to listen for — a short name resolved against Gulf\\Payments\\Events, or a fully qualified class name}
        {--force : Overwrite the file if it already exists}';

    /** @var string */
    protected $description = 'Generate a durable Gulf\\Payments\\Listeners\\ScopedPaymentListener subclass.';

    public function handle(Filesystem $files): int
    {
        $nameArgument = $this->argument('name');

        if (! is_string($nameArgument) || $nameArgument === '') {
            $this->components->error('A listener name is required, e.g. payments:make:listener SendReceiptEmail');

            return self::FAILURE;
        }

        $name = $this->qualifyClass($nameArgument);
        $eventOption = $this->option('event');

        if (! is_string($eventOption) || $eventOption === '') {
            $this->components->error('--event is required, e.g. --event=PaymentCaptured');

            return self::FAILURE;
        }

        $eventFqcn = $this->resolveEventClass($eventOption);

        if (! class_exists($eventFqcn)) {
            $this->components->warn(
                "Event class [{$eventFqcn}] does not exist yet — the generated listener will still reference it; ".
                'make sure the import resolves before you register it.'
            );
        }

        $namespace = $this->listenerNamespace();
        $path = $this->listenerPath($name);

        if ($files->exists($path) && ! (bool) $this->option('force')) {
            $this->components->error("File already exists: {$path} (use --force to overwrite).");

            return self::FAILURE;
        }

        $stub = $files->get($this->stubPath());

        $contents = str_replace(
            ['{{ namespace }}', '{{ class }}', '{{ eventFqcn }}', '{{ eventClass }}'],
            [$namespace, $name, $eventFqcn, class_basename($eventFqcn)],
            $stub,
        );

        $files->ensureDirectoryExists(dirname($path));
        $files->put($path, $contents);

        $this->components->info("Listener created: {$path}");

        $this->newLine();
        $this->line('Register it in your EventServiceProvider (this command never edits it for you):');
        $this->newLine();
        $this->line('    protected $listen = [');
        $this->line('        \\'.ltrim($eventFqcn, '\\').'::class => [');
        $this->line('            \\'.$namespace.'\\'.$name.'::class,');
        $this->line('        ],');
        $this->line('    ];');
        $this->newLine();

        return self::SUCCESS;
    }

    private function qualifyClass(string $name): string
    {
        $name = str_replace('/', '\\', trim($name, '\\/'));

        return Str::studly(class_basename($name));
    }

    /**
     * A short name (e.g. "PaymentCaptured") resolves against
     * Gulf\Payments\Events; anything containing a backslash is treated as
     * already fully qualified.
     */
    private function resolveEventClass(string $event): string
    {
        if (str_contains($event, '\\')) {
            return ltrim($event, '\\');
        }

        return 'Gulf\\Payments\\Events\\'.$event;
    }

    private function listenerNamespace(): string
    {
        // getNamespace() parses the app's composer.json; fall back to the
        // conventional "App" root when it cannot be detected (e.g. a
        // skeleton-less test harness) rather than fatal.
        try {
            $root = $this->laravel->getNamespace();
        } catch (\Throwable) {
            $root = 'App\\';
        }

        return rtrim($root, '\\').'\\Listeners';
    }

    private function listenerPath(string $name): string
    {
        return $this->laravel->path('Listeners'.DIRECTORY_SEPARATOR.$name.'.php');
    }

    private function stubPath(): string
    {
        return dirname(__DIR__, 3).'/stubs/make/listener.stub';
    }
}
