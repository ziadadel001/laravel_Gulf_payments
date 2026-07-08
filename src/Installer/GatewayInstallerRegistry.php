<?php

declare(strict_types=1);

namespace Gulf\Payments\Installer;

use Gulf\Payments\Contracts\Installer\Installable;

/**
 * The registry of gateway installers the `payments:install` command offers in
 * its multiselect (SPEC §7.1).
 *
 * Population sources, last-wins by key:
 *  - built-ins registered by the provider (tagged / explicit register()),
 *  - third-party packages via `callAfterResolving(GatewayInstallerRegistry::class, …)`,
 *  - app-local overrides.
 *
 * There is deliberately NO filesystem scan — every installer is registered
 * explicitly, keeping the surface predictable and the command network-free.
 */
final class GatewayInstallerRegistry
{
    /**
     * @var array<string, Installable>
     */
    private array $installers = [];

    /**
     * Register (last-wins by key) a gateway installer.
     */
    public function register(Installable $installer): self
    {
        $this->installers[$installer->key()] = $installer;

        return $this;
    }

    public function has(string $key): bool
    {
        return isset($this->installers[$key]);
    }

    public function get(string $key): ?Installable
    {
        return $this->installers[$key] ?? null;
    }

    /**
     * All registered installers, keyed by gateway key.
     *
     * @return array<string, Installable>
     */
    public function all(): array
    {
        return $this->installers;
    }

    /**
     * The gateway keys, in registration order.
     *
     * @return string[]
     */
    public function keys(): array
    {
        return array_keys($this->installers);
    }

    /**
     * key => label map for a Laravel Prompts multiselect.
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        $options = [];
        foreach ($this->installers as $key => $installer) {
            $options[$key] = $installer->label();
        }

        return $options;
    }
}
