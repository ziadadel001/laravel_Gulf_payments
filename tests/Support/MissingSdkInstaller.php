<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Support;

use Gulf\Payments\Installer\AbstractGatewayInstaller;
use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallResult;

/**
 * A test-only installer whose composer requirement is a package that is
 * guaranteed NOT installed, so the SDK step must take the instruct-not-shell
 * branch. Network-free.
 */
final class MissingSdkInstaller extends AbstractGatewayInstaller
{
    public function key(): string
    {
        return 'fakegw';
    }

    public function label(): string
    {
        return 'Fake Gateway';
    }

    public function hint(): string
    {
        return 'A test gateway whose SDK is never installed.';
    }

    /**
     * @return array<string, string>
     */
    public function composerRequires(): array
    {
        return ['vendor/definitely-not-installed' => '^1.0'];
    }

    /**
     * @return array<string, string>
     */
    public function envKeys(): array
    {
        return ['FAKEGW_SECRET' => ''];
    }

    /**
     * @return array<never, never>
     */
    public function stubs(): array
    {
        return [];
    }

    /**
     * @return string[]
     */
    public function postInstallNotes(): array
    {
        return ['Fake gateway installed.'];
    }

    public function install(InstallContext $ctx): InstallResult
    {
        $result = new InstallResult;

        $this->appendEnvKeys($ctx, $result);
        $this->ensureComposerPackages($ctx, $result);

        return $result;
    }

    public function isInstalled(InstallContext $ctx): bool
    {
        return false;
    }
}
