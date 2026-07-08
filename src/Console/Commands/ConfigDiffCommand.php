<?php

declare(strict_types=1);

namespace Gulf\Payments\Console\Commands;

use Illuminate\Console\Command;

/**
 * `php artisan payments:config:diff` (WAVE3_BRIEF item G) — REPORT-ONLY.
 *
 * A second `payments:install` no-ops on an existing published config file, so
 * new gateways/flows/sections the package ships in a later version can never
 * reach an early adopter's config without hand-diffing. This command loads
 * the package's OWN reference config/payments.php (the file itself, not the
 * runtime-merged config('payments') — mergeConfigFrom only fills MISSING
 * top-level keys; an app that already defines e.g. 'gateways' or 'flows' will
 * never see new nested entries the package added at that same top level
 * unless they are hand-diffed) against the app's PUBLISHED config/payments.php
 * file, and reports:
 *   - top-level keys the reference has that the app's file is missing
 *     entirely (a whole new section, e.g. 'settlement'/'http');
 *   - entries missing one level into 'gateways' and 'flows' specifically
 *     (a new gateway/flow the app's file predates).
 *
 * Output is paste-ready var_export() snippets. It NEVER writes to the app's
 * config file — auto-injecting into a hand-edited PHP return-array is exactly
 * the class of silent corruption this package exists to prevent (rejected in
 * FABLE_ROADMAP.md).
 */
final class ConfigDiffCommand extends Command
{
    /**
     * Sections diffed one level deep, beyond the top-level key comparison.
     *
     * @var list<string>
     */
    private const NESTED_SECTIONS = ['gateways', 'flows'];

    /** @var string */
    protected $signature = 'payments:config:diff {--json}';

    /** @var string */
    protected $description = 'Report (never write) config/payments.php keys the installed package ships that your published config is missing.';

    public function handle(): int
    {
        $referencePath = dirname(__DIR__, 3).'/config/payments.php';

        if (! is_file($referencePath)) {
            $this->components->error("Could not locate the package's own config/payments.php at [{$referencePath}].");

            return self::FAILURE;
        }

        /** @var array<string, mixed> $reference */
        $reference = require $referencePath;

        $appPath = $this->laravel->configPath('payments.php');

        if (! is_file($appPath)) {
            $this->components->info(
                'No published config/payments.php found — the package defaults fully apply, so there is nothing '.
                'to diff. Run `php artisan vendor:publish --tag=payments-config` first if you plan to customize it.'
            );

            return self::SUCCESS;
        }

        /** @var mixed $app */
        $app = require $appPath;
        $app = is_array($app) ? $app : [];

        $missingTop = array_diff_key($reference, $app);

        $missingNested = [];

        foreach (self::NESTED_SECTIONS as $section) {
            if (! isset($reference[$section], $app[$section]) || ! is_array($reference[$section]) || ! is_array($app[$section])) {
                continue;
            }

            $diff = array_diff_key($reference[$section], $app[$section]);

            if ($diff !== []) {
                $missingNested[$section] = $diff;
            }
        }

        if ($missingTop === [] && $missingNested === []) {
            $this->components->info('Your published config/payments.php is up to date with the installed package version.');

            return self::SUCCESS;
        }

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode([
                'missing_top_level' => $missingTop,
                'missing_nested' => $missingNested,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::FAILURE;
        }

        $this->renderHuman($missingTop, $missingNested);

        return self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $missingTop
     * @param  array<string, array<string, mixed>>  $missingNested
     */
    private function renderHuman(array $missingTop, array $missingNested): void
    {
        foreach ($missingTop as $key => $value) {
            $this->components->warn("Missing top-level key: '{$key}'");
            $this->line('    '.var_export($key, true).' => '.$this->exportSnippet($value).',');
            $this->newLine();
        }

        foreach ($missingNested as $section => $entries) {
            foreach ($entries as $key => $value) {
                $this->components->warn("Missing '{$section}.{$key}' entry");
                $this->line("    // inside the '{$section}' array:");
                $this->line('    '.var_export($key, true).' => '.$this->exportSnippet($value).',');
                $this->newLine();
            }
        }

        $this->components->info('Paste the snippet(s) above into your published config/payments.php. This command never writes to your files.');
    }

    private function exportSnippet(mixed $value): string
    {
        return var_export($value, true);
    }
}
