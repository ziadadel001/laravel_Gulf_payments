<?php

declare(strict_types=1);

namespace Gulf\Payments\Installer\Console;

use Gulf\Payments\Contracts\Installer\Installable;
use Gulf\Payments\Installer\AbstractGatewayInstaller;
use Gulf\Payments\Installer\GatewayInstallerRegistry;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallResult;
use Gulf\Payments\Support\PresetRegistry;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Process;

use function Laravel\Prompts\multiselect;

/**
 * `php artisan payments:install` (SPEC §7.2).
 *
 * Flow:
 *  1. ensureCoreScaffolding() — publish config/payments.php + the core
 *     migrations (idempotent; --dry-run aware). The payments ledger is core, so
 *     this runs regardless of which gateways are selected.
 *  2. Select gateways — interactively via a Laravel Prompts multiselect over the
 *     registered installers; non-interactively via --gateway=* / --all. A
 *     non-TTY run with neither flag errors clearly (no silent default).
 *  3. Per gateway — delegate to Installable::install(), accumulate changes /
 *     notes / errors, print them, and exit non-zero if any gateway errored.
 *
 * Every step is idempotent so a fix-and-rerun is safe. When a selected gateway
 * needs a composer SDK (only Stripe today), an INTERACTIVE run OFFERS to run
 * `composer require` for you (behind a confirm); CI / --no-interaction / --dry-run
 * keep the safe path and only INSTRUCT the exact line.
 */
final class InstallCommand extends Command
{
    /**
     * The opt-in universal-schema modules the installer can publish. Key =>
     * human label; the key is the config('payments.schema.<key>') flag name and
     * the database/migrations/optional/<key>/ source directory.
     *
     * @var array<string, string>
     */
    private const MODULES = [
        'customers' => 'Customers — payment_customers',
        'vault' => 'Vault (saved cards) — payment_methods',
        'refunds' => 'Refunds — payment_refunds',
        'disputes' => 'Disputes — payment_disputes',
        'line_items' => 'Line items — payment_line_items',
        'ledger' => 'Ledger (Tier-A) — payment_transactions',
        'audit' => 'Status audit — payment_status_transitions',
        'payouts' => 'Payouts — payment_payouts',
        'fees' => 'Fees — payment_fees',
        'subscriptions' => 'Subscriptions (recurring) — payment_subscriptions (+ settlement retry ceiling)',
        'connected_accounts' => 'Connected accounts (Stripe Connect) — payment_connected_accounts',
        'transfers' => 'Transfers (money movement) — payment_transfers',
    ];

    protected $signature = 'payments:install
        {--gateway=* : Non-interactive gateway key(s), e.g. --gateway=stripe}
        {--all : Install every registered gateway}
        {--with=* : Publish optional schema module migration(s), e.g. --with=refunds}
        {--full : Publish every optional schema module}
        {--stubs : Publish the selected gateway(s) opt-in HTTP stubs (checkout + webhook controller/route)}
        {--preset= : Print guidance for a business-vertical config preset (ecommerce|saas|bookings|donations|invoicing|gulf)}
        {--dry-run : Show the changes without writing anything}';

    protected $description = 'Install gulf/payments: publish core scaffolding, gateways and optional schema modules.';

    public function handle(GatewayInstallerRegistry $registry, Filesystem $files, PresetRegistry $presets): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $ctx = $this->makeContext($files, $dryRun);

        if ($dryRun) {
            $this->components->info('Dry run — no files will be written.');
        }

        // 0. --preset is guidance-only (WAVE3_BRIEF item A): it never rewrites
        // PHP, it only prints the flows fragment + schedule lines and reminds
        // the operator to set config('payments.preset') / PAYMENTS_PRESET. An
        // unknown preset key is a hard error; no key given is a silent no-op.
        if (! $this->printPresetGuidance($presets)) {
            return self::FAILURE;
        }

        // 1. Core scaffolding first, always.
        $core = new InstallResult;
        $this->ensureCoreScaffolding($ctx, $core);
        $this->renderResult('core', $core);

        // Resolve flag-selected schema modules up front so a modules-only run
        // (e.g. `--with=refunds` in CI) does not trip the gateway hard-error.
        $flagModules = $this->modulesFromFlags();

        if ($flagModules === null) {
            return self::FAILURE;
        }

        $modulesRequested = $flagModules !== [];

        // 2. Which gateways?
        $selected = $this->resolveSelection($registry, $modulesRequested);

        if ($selected === null) {
            return self::FAILURE;
        }

        // 3. Install each selected gateway.
        $ok = $core->ok();

        if ($selected === [] && ! $modulesRequested) {
            $this->components->warn('No gateways selected. Core scaffolding is in place; re-run to add a gateway.');
        }

        foreach ($selected as $key) {
            $installer = $registry->get($key);

            if ($installer === null) {
                $this->components->error("Unknown gateway [{$key}]. Registered: ".implode(', ', $registry->keys()));
                $ok = false;

                continue;
            }

            $result = $installer->install($ctx);
            $this->renderResult($installer->label(), $result);

            foreach ($installer->postInstallNotes() as $note) {
                // Notes are already folded into the result; nothing more to do.
                unset($note);
            }

            // v2.1 (B-3/J5): the opt-in HTTP stubs (checkout controller + route,
            // webhook controller + route) are published ONLY when --stubs is
            // passed — never on a bare install. Idempotent via each stub's
            // MergeStrategy, so a re-run never clobbers a parameterized copy.
            if ($this->option('stubs')) {
                $stubResult = new InstallResult;
                $installer->publishStubs($ctx, $stubResult);
                $this->renderResult($installer->label().' stubs', $stubResult);
                $ok = $ok && $stubResult->ok();
            }

            // v2.5.x DX: in an interactive run, OFFER to `composer require` any SDK
            // the gateway declared but that is missing (Stripe's stripe/stripe-php) —
            // the install NOTE already printed the exact line for CI / declined runs.
            $this->maybeInstallComposerPackages($ctx, $installer);

            $ok = $ok && $result->ok();
        }

        // 4. Optional schema modules: flags win; otherwise (real interactive use,
        //    AFTER the gateway multiselect) offer a module multiselect.
        $modules = $flagModules;

        if ($modules === [] && $this->input->isInteractive() && ! $this->laravel->runningUnitTests()) {
            /** @var string[] $chosen */
            $chosen = multiselect(
                label: 'Which optional schema modules would you like to publish?',
                options: self::MODULES,
                hint: 'Optional — leave empty to skip. Each is dual-gated by a PAYMENTS_SCHEMA_* flag.',
            );

            $modules = array_values($chosen);
        }

        $ok = $this->installModules($ctx, $modules) && $ok;

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Print the named preset's config fragment + schedule lines as guidance
     * (never writes PHP). Returns false only on an unknown preset key; true
     * when no --preset was given or the preset was found and printed.
     */
    private function printPresetGuidance(PresetRegistry $presets): bool
    {
        $key = $this->option('preset');

        if (! is_string($key) || $key === '') {
            return true;
        }

        $preset = $presets->get($key);

        if ($preset === null) {
            $this->components->error(
                "Unknown preset [{$key}]. Registered: ".implode(', ', $presets->keys())
            );

            return false;
        }

        $this->components->info("Preset [{$preset->label()}] ({$key}) — guidance only, nothing is written:");
        $this->line('  Set PAYMENTS_PRESET='.$key.' (or config(\'payments.preset\') = \''.$key.'\') so the '.
            'provider merges this preset as the config floor.');

        $fragment = $preset->defaults();

        if (isset($fragment['money']) && is_array($fragment['money'])) {
            $this->line('');
            $this->line('  money => '.$this->exportFragment($fragment['money']));
        }

        if (isset($fragment['flows']) && is_array($fragment['flows'])) {
            $this->line('');
            $this->line('  flows fragment:');
            $this->line('  '.$this->exportFragment($fragment['flows']));
        }

        if (isset($fragment['schedule']) && is_array($fragment['schedule'])) {
            $this->line('');
            $this->line('  suggested schedule lines:');
            $this->line('  '.$this->exportFragment($fragment['schedule']));
        }

        $this->newLine();

        return true;
    }

    /**
     * A readable, paste-ready var_export of a config fragment.
     *
     * @param  array<string, mixed>  $fragment
     */
    private function exportFragment(array $fragment): string
    {
        return var_export($fragment, true);
    }

    /**
     * Resolve the modules requested via flags (--full or --with=*), or null on an
     * unknown-module error. Returns [] when no module flags were given.
     *
     * @return string[]|null
     */
    private function modulesFromFlags(): ?array
    {
        if ($this->option('full')) {
            return array_keys(self::MODULES);
        }

        /** @var string[] $with */
        $with = (array) $this->option('with');
        $with = array_values(array_filter(array_map(
            static fn ($m): string => str_replace('-', '_', (string) $m),
            $with,
        ), static fn (string $m): bool => $m !== ''));

        if ($with === []) {
            return [];
        }

        $unknown = array_diff($with, array_keys(self::MODULES));

        if ($unknown !== []) {
            $this->components->error(
                'Unknown schema module(s): '.implode(', ', $unknown)
                .'. Available: '.implode(', ', array_keys(self::MODULES))
            );

            return null;
        }

        return array_values(array_unique($with));
    }

    /**
     * Publish the selected modules' optional migrations and announce their flags.
     *
     * @param  string[]  $modules
     */
    private function installModules(InstallContext $ctx, array $modules): bool
    {
        if ($modules === []) {
            return true;
        }

        $packageRoot = dirname(__DIR__, 3);
        $ok = true;

        foreach ($modules as $module) {
            $sourceDir = $packageRoot.'/database/migrations/optional/'.$module;
            $result = new InstallResult;

            if (! $ctx->files->isDirectory($sourceDir)) {
                $result->addError("No migrations found for module [{$module}].");
                $this->renderResult($module, $result);
                $ok = false;

                continue;
            }

            $this->publishMigrations($ctx, $result, $sourceDir);

            $flag = 'PAYMENTS_SCHEMA_'.strtoupper($module);
            $result->addNote("Set {$flag}=true (config payments.schema.{$module}) to activate this module.");

            $this->renderResult($module, $result);

            $ok = $ok && $result->ok();
        }

        return $ok;
    }

    /**
     * Offer to run `composer require` for any SDK a gateway declared but that is not
     * yet present. INTERACTIVE terminals only (a TTY the operator can confirm at) —
     * CI / --no-interaction / --dry-run keep the safe instruct-only path (the exact
     * line was already printed as a note). Each missing package is a separate confirm
     * so the operator stays in control, and a failed/declined install never aborts
     * the rest of the run.
     */
    private function maybeInstallComposerPackages(InstallContext $ctx, Installable $installer): void
    {
        if ($ctx->dryRun || ! $ctx->interactive || ! $installer instanceof AbstractGatewayInstaller) {
            return;
        }

        foreach ($installer->missingComposerPackages() as $package => $version) {
            $requirement = "{$package}:{$version}";

            if (! $this->confirm("{$installer->label()} needs {$package}. Run `composer require {$requirement}` now?", true)) {
                $this->line("  <fg=gray>-</> Skipped. Install it yourself when ready: composer require {$requirement}");

                continue;
            }

            $this->runComposerRequire($ctx, $requirement);
        }
    }

    /**
     * Shell out to composer for a single requirement, streaming its output. A failure
     * is reported (with the manual fallback line) but never aborts the install.
     */
    private function runComposerRequire(InstallContext $ctx, string $requirement): void
    {
        $command = $this->composerCommand($ctx, ['require', $requirement]);

        $this->components->info('Running: '.implode(' ', $command));

        $result = Process::path($ctx->basePath)
            ->forever()
            ->run($command, function (string $type, string $buffer): void {
                $this->output->write($buffer);
            });

        if ($result->successful()) {
            $this->components->info("Installed {$requirement}.");

            return;
        }

        $this->components->error(
            "`composer require {$requirement}` failed (exit code {$result->exitCode()}). Run it manually."
        );
    }

    /**
     * Build the composer invocation as an argv ARRAY (never a shell string — a version
     * constraint like "^16.0" must not be shell-interpreted; `^` is an escape char on
     * Windows cmd): a project-local composer.phar via the current PHP binary if present,
     * else `composer` on PATH.
     *
     * @param  list<string>  $args
     * @return list<string>
     */
    private function composerCommand(InstallContext $ctx, array $args): array
    {
        $phar = $ctx->path('composer.phar');

        $prefix = $ctx->files->exists($phar) ? [PHP_BINARY, $phar] : ['composer'];

        return array_merge($prefix, $args);
    }

    /**
     * Resolve the gateway keys to install, or null on a hard error.
     *
     * @param  bool  $modulesRequested  when true, a non-interactive run with no
     *                                  gateway flags is NOT an error — it just
     *                                  installs no gateways (modules-only run).
     * @return string[]|null
     */
    private function resolveSelection(GatewayInstallerRegistry $registry, bool $modulesRequested = false): ?array
    {
        $available = $registry->keys();

        if ($available === []) {
            $this->components->warn('No gateway installers are registered.');

            return [];
        }

        if ($this->option('all')) {
            return $available;
        }

        /** @var string[] $explicit */
        $explicit = (array) $this->option('gateway');
        $explicit = array_values(array_filter($explicit, static fn ($g): bool => $g !== ''));

        if ($explicit !== []) {
            return $explicit;
        }

        // No flags: interactive multiselect, else a clear error on a non-TTY —
        // unless the operator asked only for schema modules (--with / --full).
        if (! $this->input->isInteractive()) {
            if ($modulesRequested) {
                return [];
            }

            $this->components->error(
                'Non-interactive run requires --gateway=<key> or --all. Registered gateways: '
                .implode(', ', $available)
            );

            return null;
        }

        /** @var string[] $chosen */
        $chosen = multiselect(
            label: 'Which payment gateways would you like to install?',
            options: $registry->options(),
            required: true,
            hint: 'Use the space bar to select, enter to confirm.',
        );

        return array_values($chosen);
    }

    /**
     * Build the InstallContext, detecting CI / interactivity.
     */
    private function makeContext(Filesystem $files, bool $dryRun): InstallContext
    {
        $basePath = $this->laravel->basePath();

        return new InstallContext(
            files: $files,
            basePath: $basePath,
            envPath: $this->laravel->environmentFilePath(),
            envExamplePath: $basePath.DIRECTORY_SEPARATOR.'.env.example',
            dryRun: $dryRun,
            interactive: $this->input->isInteractive(),
            ci: $this->isCi(),
        );
    }

    private function isCi(): bool
    {
        return ! $this->input->isInteractive()
            || filter_var(getenv('CI'), FILTER_VALIDATE_BOOL);
    }

    /**
     * Publish config + core migrations idempotently (SPEC §7.2).
     */
    private function ensureCoreScaffolding(InstallContext $ctx, InstallResult $result): void
    {
        $packageRoot = dirname(__DIR__, 3);

        // config/payments.php
        $configSource = $packageRoot.'/config/payments.php';
        $configDest = $ctx->path('config/payments.php');

        if ($ctx->files->exists($configDest)) {
            $result->addNote('config/payments.php already published.');
        } elseif ($ctx->dryRun) {
            $result->addChange('Would publish config/payments.php');
        } elseif ($ctx->files->exists($configSource)) {
            $ctx->files->ensureDirectoryExists(dirname($configDest));
            $ctx->files->copy($configSource, $configDest);
            $result->addChange('Published config/payments.php');
        }

        // core migrations
        $migrationsDir = $packageRoot.'/database/migrations';

        if ($ctx->files->isDirectory($migrationsDir)) {
            $this->publishMigrations($ctx, $result, $migrationsDir);
        }
    }

    private function publishMigrations(InstallContext $ctx, InstallResult $result, string $migrationsDir): void
    {
        $destDir = $ctx->path('database/migrations');
        $files = $ctx->files->files($migrationsDir);

        $published = 0;

        foreach ($files as $file) {
            $name = $file->getFilename();

            // Idempotent: a migration is "present" when a file ending in the same
            // base name (after the timestamp) already exists in the app.
            $base = preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', $name);
            $needle = $base ?? $name;

            $already = false;
            if ($ctx->files->isDirectory($destDir)) {
                foreach ($ctx->files->files($destDir) as $existing) {
                    if (str_ends_with($existing->getFilename(), $needle)) {
                        $already = true;
                        break;
                    }
                }
            }

            if ($already) {
                continue;
            }

            if ($ctx->dryRun) {
                $result->addChange("Would publish migration {$name}");
                $published++;

                continue;
            }

            $ctx->files->ensureDirectoryExists($destDir);
            $ctx->files->copy($file->getPathname(), $destDir.DIRECTORY_SEPARATOR.$name);
            $result->addChange("Published migration {$name}");
            $published++;
        }

        if ($published === 0) {
            $result->addNote('Core migrations already published.');
        }
    }

    private function renderResult(string $label, InstallResult $result): void
    {
        if ($result->madeNoChanges()) {
            $this->components->twoColumnDetail($label, '<fg=gray>no changes</>');
        }

        foreach ($result->changes() as $change) {
            $this->components->twoColumnDetail($label, $change);
        }

        foreach ($result->notes() as $note) {
            $this->line("  <fg=gray>-</> {$note}");
        }

        foreach ($result->errors() as $error) {
            $this->components->error("[{$label}] {$error}");
        }
    }
}
