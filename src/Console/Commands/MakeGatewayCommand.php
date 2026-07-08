<?php

declare(strict_types=1);

namespace Gulf\Payments\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

/**
 * `php artisan payments:make:gateway {name} {--key=} {--label=} {--force}`
 * (WAVE4_BRIEF.md item B) — scaffolds a new gateway driver targeting Opus's
 * Wave-4 anchors: a Gateway extending Gulf\Payments\Gateways\AbstractGateway,
 * an Installer extending Gulf\Payments\Installer\AbstractGatewayInstaller, a
 * StatusMapper, a WebhookParser, and a conformance-test skeleton extending
 * Gulf\Payments\Testing\DriverConformanceTest.
 *
 * Mirrors MakeListenerCommand's "instruct, never silently rewrite"
 * philosophy: it PRINTS the config('payments.gateways.<key>') block and the
 * GatewayInstallerRegistry registration line, but never edits any provider or
 * config file for the caller.
 */
final class MakeGatewayCommand extends Command
{
    /** @var string */
    protected $signature = 'payments:make:gateway
        {name? : The gateway class prefix, e.g. Tap}
        {--key= : The machine key matching config(\'payments.gateways.<key>\') — defaults to a snake_case of {name}}
        {--label= : A human label for the install multiselect — defaults to a Title Case of {name}}
        {--force : Overwrite files that already exist}';

    /** @var string */
    protected $description = 'Generate a new Gateway/Installer/StatusMapper/WebhookParser + conformance-test skeleton.';

    public function handle(Filesystem $files): int
    {
        $nameArgument = $this->argument('name');

        if (! is_string($nameArgument) || $nameArgument === '') {
            $this->components->error('A gateway name is required, e.g. payments:make:gateway Tap');

            return self::FAILURE;
        }

        $class = Str::studly(class_basename(str_replace('/', '\\', trim($nameArgument, '\\/'))));

        $keyOption = $this->option('key');
        $key = is_string($keyOption) && $keyOption !== '' ? $keyOption : Str::snake($class);

        $labelOption = $this->option('label');
        $label = is_string($labelOption) && $labelOption !== '' ? $labelOption : Str::headline($class);

        $namespace = $this->gatewayNamespace($class);
        $testNamespace = $this->conformanceTestNamespace();
        $force = (bool) $this->option('force');

        $replacements = [
            '{{ namespace }}' => $namespace,
            '{{ testNamespace }}' => $testNamespace,
            '{{ class }}' => $class,
            '{{ key }}' => $key,
            '{{ label }}' => $label,
            '{{ envPrefix }}' => strtoupper($key),
        ];

        $written = [];

        foreach ($this->fileMap($class) as [$stub, $destination]) {
            if ($files->exists($destination) && ! $force) {
                $this->components->error("File already exists: {$destination} (use --force to overwrite).");

                return self::FAILURE;
            }

            $contents = str_replace(array_keys($replacements), array_values($replacements), $files->get($this->stubPath($stub)));

            $files->ensureDirectoryExists(dirname($destination));
            $files->put($destination, $contents);
            $written[] = $destination;
        }

        foreach ($written as $path) {
            $this->components->info("Created: {$path}");
        }

        $this->printRegistration($class, $namespace, $key, $label);

        return self::SUCCESS;
    }

    /**
     * @return list<array{0: string, 1: string}> [stub filename, absolute destination path]
     */
    private function fileMap(string $class): array
    {
        $dir = $this->gatewayPath($class);
        $testDir = $this->conformanceTestPath();

        return [
            ['Gateway.php.stub', $dir.DIRECTORY_SEPARATOR.$class.'Gateway.php'],
            ['Installer.php.stub', $dir.DIRECTORY_SEPARATOR.$class.'Installer.php'],
            ['StatusMapper.php.stub', $dir.DIRECTORY_SEPARATOR.$class.'StatusMapper.php'],
            ['WebhookParser.php.stub', $dir.DIRECTORY_SEPARATOR.$class.'WebhookParser.php'],
            ['ConformanceTest.php.stub', $testDir.DIRECTORY_SEPARATOR.$class.'GatewayConformanceTest.php'],
        ];
    }

    private function printRegistration(string $class, string $namespace, string $key, string $label): void
    {
        $this->newLine();
        $this->line('This command never writes config or registers anything — add these yourself:');
        $this->newLine();
        $this->line('1) config/payments.php — add a gateway block:');
        $this->newLine();
        $this->line("    'gateways' => [");
        $this->line("        '{$key}' => [");
        $this->line("            'driver' => \\{$namespace}\\{$class}Gateway::class,");
        $this->line("            // TODO: credentials/webhook secret env keys for {$label}.");
        $this->line('        ],');
        $this->line('    ],');
        $this->newLine();
        $this->line('2) Register the installer (e.g. in a service provider boot()):');
        $this->newLine();
        $this->line('    app(\\Gulf\\Payments\\Installer\\GatewayInstallerRegistry::class)');
        $this->line("        ->register(new \\{$namespace}\\{$class}Installer);");
        $this->newLine();
        $this->line('3) Run the generated conformance test until it is green — that is this driver\'s acceptance bar:');
        $this->newLine();
        $this->line("    vendor/bin/pest tests/Feature/Gateways/{$class}GatewayConformanceTest.php");
        $this->newLine();
    }

    private function gatewayNamespace(string $class): string
    {
        return rtrim($this->appRootNamespace(), '\\')."\\Payments\\Gateways\\{$class}";
    }

    private function conformanceTestNamespace(): string
    {
        return 'Tests\\Feature\\Gateways';
    }

    private function gatewayPath(string $class): string
    {
        return $this->laravel->path('Payments'.DIRECTORY_SEPARATOR.'Gateways'.DIRECTORY_SEPARATOR.$class);
    }

    private function conformanceTestPath(): string
    {
        return $this->laravel->basePath('tests'.DIRECTORY_SEPARATOR.'Feature'.DIRECTORY_SEPARATOR.'Gateways');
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

    private function stubPath(string $stub): string
    {
        return dirname(__DIR__, 3).'/stubs/make/gateway/'.$stub;
    }
}
