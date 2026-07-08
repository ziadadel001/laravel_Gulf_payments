<?php

declare(strict_types=1);

namespace Gulf\Payments\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

/**
 * `php artisan payments:make:flow {name} {--strategy=} {--force}`
 * (WAVE4_BRIEF.md item B) — emits a Gulf\Payments\Contracts\PaymentFlow
 * skeleton and PRINTS the config('payments.flows.*') block + the
 * Payments::registerFlow() line (it never edits config or a provider —
 * mirrors MakeListenerCommand/MakeGatewayCommand's "instruct, never silently
 * rewrite" philosophy).
 */
final class MakeFlowCommand extends Command
{
    /** @var string */
    protected $signature = 'payments:make:flow
        {name? : The flow class name, e.g. InstallmentFlow}
        {--strategy= : The strategy machine name matching config(\'payments.flows.*.strategy\') — defaults to a snake_case of {name}}
        {--force : Overwrite the file if it already exists}';

    /** @var string */
    protected $description = 'Generate a new Gulf\\Payments\\Contracts\\PaymentFlow strategy skeleton.';

    public function handle(Filesystem $files): int
    {
        $nameArgument = $this->argument('name');

        if (! is_string($nameArgument) || $nameArgument === '') {
            $this->components->error('A flow name is required, e.g. payments:make:flow InstallmentFlow');

            return self::FAILURE;
        }

        $class = Str::studly(class_basename(str_replace('/', '\\', trim($nameArgument, '\\/'))));

        $strategyOption = $this->option('strategy');
        $strategyName = is_string($strategyOption) && $strategyOption !== '' ? $strategyOption : Str::snake($class);

        $namespace = $this->flowNamespace();
        $path = $this->flowPath($class);

        if ($files->exists($path) && ! (bool) $this->option('force')) {
            $this->components->error("File already exists: {$path} (use --force to overwrite).");

            return self::FAILURE;
        }

        $stub = $files->get($this->stubPath());

        $contents = str_replace(
            ['{{ namespace }}', '{{ class }}', '{{ strategyName }}'],
            [$namespace, $class, $strategyName],
            $stub,
        );

        $files->ensureDirectoryExists(dirname($path));
        $files->put($path, $contents);

        $this->components->info("Flow created: {$path}");

        $this->printRegistration($class, $namespace, $strategyName);

        return self::SUCCESS;
    }

    private function printRegistration(string $class, string $namespace, string $strategyName): void
    {
        $this->newLine();
        $this->line('This command never writes config or registers anything — add these yourself:');
        $this->newLine();
        $this->line("1) config/payments.php — point a flow entry at the '{$strategyName}' strategy:");
        $this->newLine();
        $this->line("    'flows' => [");
        $this->line("        'my_flow' => [");
        $this->line("            'gateway' => 'stripe',");
        $this->line("            'strategy' => '{$strategyName}',");
        $this->line("            'params' => [],");
        $this->line('        ],');
        $this->line('    ],');
        $this->newLine();
        $this->line('2) Register the strategy class (e.g. in a service provider boot()):');
        $this->newLine();
        $this->line("    \\Gulf\\Payments\\Facades\\Payments::registerFlow('{$strategyName}', \\{$namespace}\\{$class}::class);");
        $this->newLine();
    }

    private function flowNamespace(): string
    {
        return rtrim($this->appRootNamespace(), '\\').'\\Payments\\Flows';
    }

    private function flowPath(string $class): string
    {
        return $this->laravel->path('Payments'.DIRECTORY_SEPARATOR.'Flows'.DIRECTORY_SEPARATOR.$class.'.php');
    }

    /**
     * getNamespace() parses the app's composer.json; fall back to the
     * conventional "App" root when it cannot be detected (e.g. a
     * skeleton-less test harness) rather than fatal — mirrors
     * MakeListenerCommand::listenerNamespace().
     */
    private function appRootNamespace(): string
    {
        try {
            return $this->laravel->getNamespace();
        } catch (\Throwable) {
            return 'App\\';
        }
    }

    private function stubPath(): string
    {
        return dirname(__DIR__, 3).'/stubs/make/flow/Flow.php.stub';
    }
}
