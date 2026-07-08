<?php

declare(strict_types=1);

namespace Gulf\Payments\Installer;

use Illuminate\Filesystem\Filesystem;

/**
 * The ambient environment handed to every Installable::install() (SPEC §7).
 *
 * It bundles the filesystem seam, the app's `.env` / `.env.example` / base
 * paths, and the run-mode flags (dryRun, interactive, ci). Installers read
 * these instead of reaching for globals so that the whole install can run
 * network-free and be exercised against a temp directory in tests.
 *
 * `dryRun` short-circuits every write to a recorded "would change" note;
 * `interactive` gates prompts (confirm before `composer require`); `ci` forces
 * the instruct-not-shell path for SDK installation.
 */
final readonly class InstallContext
{
    public function __construct(
        public Filesystem $files,
        public string $basePath,
        public string $envPath,
        public string $envExamplePath,
        public bool $dryRun = false,
        public bool $interactive = true,
        public bool $ci = false,
    ) {}

    /**
     * Whether a `composer require` should be *instructed* rather than executed:
     * true in CI or any non-interactive run (SPEC §7.3 step 3).
     */
    public function shouldInstructComposer(): bool
    {
        return $this->ci || ! $this->interactive;
    }

    /**
     * Resolve an app-relative path against the base path. Absolute paths are
     * returned unchanged.
     */
    public function path(string $relative): string
    {
        if ($this->isAbsolute($relative)) {
            return $relative;
        }

        return rtrim($this->basePath, '/\\').DIRECTORY_SEPARATOR.ltrim($relative, '/\\');
    }

    private function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || (bool) preg_match('/^[A-Za-z]:[\\\\\\/]/', $path);
    }
}
