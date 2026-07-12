<?php

declare(strict_types=1);

namespace Gulf\Payments\Installer;

use Composer\InstalledVersions;
use Gulf\Payments\Contracts\Installer\Installable;

/**
 * Shared, idempotent install helpers (SPEC §7.3) for concrete gateway
 * installers. Every helper is safe to re-run: env markers are appended only
 * when the anchored key is absent, stubs honour their MergeStrategy, and SDK
 * presence is probed via Composer\InstalledVersions rather than class_exists so
 * a dev-autoloaded shim never masks a missing production dependency.
 *
 * Subclasses declare the gateway metadata (key/label/env/stubs) and compose
 * these helpers inside install(); they never touch the filesystem directly.
 */
abstract class AbstractGatewayInstaller implements Installable
{
    /**
     * Append any *missing* env keys inside an idempotent marker block. A key is
     * considered present when the file already contains an anchored, optionally
     * commented `^#?\s*KEY\s*=` line (SPEC §7.3 step 2). Blank placeholders are
     * written to `.env`; the same keys land in `.env.example`.
     */
    protected function appendEnvKeys(InstallContext $ctx, InstallResult $result): void
    {
        $marker = "# --- {$this->key()} (gulf/payments) ---";

        foreach ([$ctx->envPath, $ctx->envExamplePath] as $file) {
            $this->appendEnvKeysTo($ctx, $result, $file, $marker);
        }
    }

    private function appendEnvKeysTo(InstallContext $ctx, InstallResult $result, string $file, string $marker): void
    {
        $existing = $ctx->files->exists($file) ? $ctx->files->get($file) : '';

        $missing = [];
        foreach (array_keys($this->envKeys()) as $key) {
            if (! $this->envHasKey($existing, $key)) {
                $missing[$key] = $this->envKeys()[$key];
            }
        }

        if ($missing === []) {
            return;
        }

        $lines = [$marker];
        foreach ($missing as $key => $value) {
            $lines[] = "{$key}={$value}";
        }

        $label = basename($file);

        if ($ctx->dryRun) {
            $result->addChange('Would add '.count($missing)." env key(s) to {$label}: ".implode(', ', array_keys($missing)));

            return;
        }

        $prefix = ($existing !== '' && ! str_ends_with($existing, "\n")) ? "\n" : '';
        $block = $prefix."\n".implode("\n", $lines)."\n";

        $ctx->files->append($file, $block);
        $result->addChange('Added '.count($missing)." env key(s) to {$label}: ".implode(', ', array_keys($missing)));
    }

    /**
     * Whether $contents already declares $key (anchored, comment-tolerant).
     */
    protected function envHasKey(string $contents, string $key): bool
    {
        return (bool) preg_match('/^#?\s*'.preg_quote($key, '/').'\s*=/m', $contents);
    }

    /**
     * Publish this gateway's opt-in stubs (controller / route fragments),
     * honouring each stub's MergeStrategy. Kept out of install() so a team opts
     * in deliberately (`payments:install --gateway=<key> --stubs`); idempotent via
     * the per-stub strategies (SkipIfExists never clobbers a parameterized copy,
     * AppendMarkers never double-appends). A gateway with no stubs is a no-op.
     */
    public function publishStubs(InstallContext $ctx, InstallResult $result): void
    {
        foreach ($this->stubs() as $stub) {
            $this->publishStub($ctx, $result, $stub);
        }
    }

    /**
     * Publish an opt-in stub, honouring its MergeStrategy. Returns true when a
     * change was made (or would be, under --dry-run).
     */
    protected function publishStub(InstallContext $ctx, InstallResult $result, InstallStub $stub): bool
    {
        $destination = $ctx->path($stub->destination);
        $label = $stub->destination;

        return match ($stub->strategy) {
            MergeStrategy::SkipIfExists => $this->publishSkipIfExists($ctx, $result, $stub, $destination, $label),
            MergeStrategy::Overwrite => $this->publishOverwrite($ctx, $result, $stub, $destination, $label),
            MergeStrategy::AppendMarkers => $this->publishAppendMarkers($ctx, $result, $stub, $destination, $label),
        };
    }

    private function publishSkipIfExists(InstallContext $ctx, InstallResult $result, InstallStub $stub, string $destination, string $label): bool
    {
        if ($ctx->files->exists($destination)) {
            return false;
        }

        if ($ctx->dryRun) {
            $result->addChange("Would publish {$label}");

            return true;
        }

        $this->writeStub($ctx, $stub, $destination);
        $result->addChange("Published {$label}");

        return true;
    }

    private function publishOverwrite(InstallContext $ctx, InstallResult $result, InstallStub $stub, string $destination, string $label): bool
    {
        if ($ctx->dryRun) {
            $result->addChange("Would (over)write {$label}");

            return true;
        }

        $this->writeStub($ctx, $stub, $destination);
        $result->addChange("Wrote {$label}");

        return true;
    }

    private function publishAppendMarkers(InstallContext $ctx, InstallResult $result, InstallStub $stub, string $destination, string $label): bool
    {
        $marker = $stub->marker ?? "gulf/payments:{$this->key()}";
        $open = "// >>> {$marker}";
        $close = "// <<< {$marker}";

        $existing = $ctx->files->exists($destination) ? $ctx->files->get($destination) : '';

        if (str_contains($existing, $open)) {
            return false;
        }

        $body = $ctx->files->get($stub->source);
        $block = "\n{$open}\n{$body}\n{$close}\n";

        if ($ctx->dryRun) {
            $result->addChange("Would append {$marker} block to {$label}");

            return true;
        }

        $ctx->files->append($destination, $block);
        $result->addChange("Appended {$marker} block to {$label}");

        return true;
    }

    private function writeStub(InstallContext $ctx, InstallStub $stub, string $destination): void
    {
        $ctx->files->ensureDirectoryExists(dirname($destination));
        $ctx->files->put($destination, $ctx->files->get($stub->source));
    }

    /**
     * SDK-presence probe (SPEC §7.3 step 3). Handles the missing-package branch:
     * present → true; missing → record the exact composer line onto the result as
     * an INSTRUCTION. THIS method never shells out — it only records the line. The
     * install COMMAND then decides: an INTERACTIVE run OFFERS to run it for the
     * operator (behind a confirm, via missingComposerPackages()); CI /
     * --no-interaction / --dry-run keep the instruct-only path. Returns true when
     * the SDK is already present.
     */
    protected function ensureComposerPackages(InstallContext $ctx, InstallResult $result): bool
    {
        $allPresent = true;

        foreach ($this->composerRequires() as $package => $version) {
            if ($this->packageInstalled($package)) {
                continue;
            }

            $allPresent = false;
            $line = "composer require {$package}:{$version}";

            if ($ctx->shouldInstructComposer()) {
                $result->addNote("Run this to install the {$this->label()} SDK: {$line}");
            } else {
                // Interactive local run: record the line; the install COMMAND then
                // offers to run it (behind a confirm). If the operator declines, this
                // surfaced line is how they run it themselves.
                $result->addNote("Install the {$this->label()} SDK with: {$line}");
            }
        }

        return $allPresent;
    }

    /**
     * The composer packages this gateway DECLARES (composerRequires()) that are NOT
     * yet present in the host app. The install COMMAND uses this to OFFER to run
     * `composer require` for the operator in an interactive run; install() itself
     * still never shells out (it only records the instruction, for CI / non-interactive
     * runs). Empty for the zero-dependency drivers (Paymob / MyFatoorah / Tabby / Tamara).
     *
     * @return array<string, string> package => version-constraint
     */
    public function missingComposerPackages(): array
    {
        $missing = [];

        foreach ($this->composerRequires() as $package => $version) {
            if (! $this->packageInstalled($package)) {
                $missing[$package] = $version;
            }
        }

        return $missing;
    }

    /**
     * Whether a composer package is installed. Uses Composer\InstalledVersions —
     * the authoritative record — falling back to class-existence only if the
     * Composer runtime API is unavailable.
     */
    protected function packageInstalled(string $package): bool
    {
        if (class_exists(InstalledVersions::class)) {
            return InstalledVersions::isInstalled($package);
        }

        return false;
    }
}
