<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts;

/**
 * A named, boot-time config FRAGMENT for a business vertical (WAVE3_BRIEF item A).
 *
 * A preset never introduces new config vocabulary — defaults() returns a
 * fragment shaped exactly like config/payments.php (flows/params/schedule/
 * money/etc.) using ONLY keys that already exist there. The provider merges
 * the selected preset's fragment as the FLOOR via array_replace_recursive, so
 * a published/app config value always wins; the preset only fills in what the
 * app never set. This is the boot-time class form (re-runnable, testable,
 * IDE-navigable) that replaced the rejected install-time literal-rewrite
 * mechanism (FABLE_ROADMAP.md item "ConfigPreset boot-time class registry").
 */
interface ConfigPreset
{
    /**
     * The preset's machine key, e.g. "ecommerce". Matches the value an app sets
     * at config('payments.preset') / PAYMENTS_PRESET.
     */
    public function key(): string;

    /**
     * Human label for CLI/guidance output, e.g. "E-commerce".
     */
    public function label(): string;

    /**
     * The config FRAGMENT to merge as the floor beneath the app's own
     * config/payments.php, using only vocabulary that already exists in the
     * shipped config schema (flows/params/schedule/money/etc — never a new
     * top-level key, never a DSL).
     *
     * @return array<string, mixed>
     */
    public function defaults(): array;
}
