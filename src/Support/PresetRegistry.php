<?php

declare(strict_types=1);

namespace Gulf\Payments\Support;

use Gulf\Payments\Contracts\ConfigPreset;
use Gulf\Payments\Presets\BookingsPreset;
use Gulf\Payments\Presets\DonationsPreset;
use Gulf\Payments\Presets\EcommercePreset;
use Gulf\Payments\Presets\GulfPreset;
use Gulf\Payments\Presets\InvoicingPreset;
use Gulf\Payments\Presets\SaasPreset;

/**
 * The registry of business-vertical config presets (WAVE3_BRIEF item A),
 * mirroring Installer\GatewayInstallerRegistry's shape.
 *
 * Population sources, last-wins by key:
 *  - the six built-in presets registered by the provider,
 *  - third-party packages via `callAfterResolving(PresetRegistry::class, …)`,
 *  - app-local overrides.
 *
 * There is deliberately NO filesystem scan — every preset is registered
 * explicitly.
 */
final class PresetRegistry
{
    /**
     * @var array<string, ConfigPreset>
     */
    private array $presets = [];

    /**
     * Register (last-wins by key) a config preset.
     */
    public function register(ConfigPreset $preset): self
    {
        $this->presets[$preset->key()] = $preset;

        return $this;
    }

    public function has(string $key): bool
    {
        return isset($this->presets[$key]);
    }

    public function get(string $key): ?ConfigPreset
    {
        return $this->presets[$key] ?? null;
    }

    /**
     * All registered presets, keyed by preset key.
     *
     * @return array<string, ConfigPreset>
     */
    public function all(): array
    {
        return $this->presets;
    }

    /**
     * The preset keys, in registration order.
     *
     * @return string[]
     */
    public function keys(): array
    {
        return array_keys($this->presets);
    }

    /**
     * key => label map, e.g. for a future CLI multiselect.
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        $options = [];

        foreach ($this->presets as $key => $preset) {
            $options[$key] = $preset->label();
        }

        return $options;
    }

    /**
     * Build the registry seeded with the six shipped presets. The provider
     * calls this (mirroring DoctorRuleRegistry::withBuiltIns()); apps/packages
     * may register more afterwards.
     */
    public static function withBuiltIns(): self
    {
        $registry = new self;

        foreach (self::builtIns() as $preset) {
            $registry->register($preset);
        }

        return $registry;
    }

    /**
     * @return list<ConfigPreset>
     */
    private static function builtIns(): array
    {
        return [
            new EcommercePreset,
            new SaasPreset,
            new BookingsPreset,
            new DonationsPreset,
            new InvoicingPreset,
            new GulfPreset,
        ];
    }
}
