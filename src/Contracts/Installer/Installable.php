<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts\Installer;

use Gulf\Payments\Installer\InstallContext;
use Gulf\Payments\Installer\InstallResult;
use Gulf\Payments\Installer\InstallStub;

/**
 * The install-time contract (SPEC §7.1) a gateway implements to participate in
 * `php artisan payments:install`. Migrations are CORE (the payments ledger),
 * not per-gateway, so stubs() covers only opt-in scaffolding.
 *
 * The InstallContext / InstallResult / InstallStub types are authored in
 * Milestone 5 (Installer); this contract is frozen here in Milestone 0.
 */
interface Installable
{
    /**
     * Machine key, matching the config gateways.* key, e.g. "stripe".
     */
    public function key(): string;

    /**
     * Human label shown in the install multiselect, e.g. "Stripe".
     */
    public function label(): string;

    /**
     * Short hint shown under the label in the multiselect.
     */
    public function hint(): string;

    /**
     * Composer packages this gateway needs, e.g. ['stripe/stripe-php' => '^16.0'].
     *
     * @return array<string, string>
     */
    public function composerRequires(): array;

    /**
     * Env placeholders (blank values), e.g. ['STRIPE_SECRET' => ''].
     *
     * @return array<string, string>
     */
    public function envKeys(): array;

    /**
     * Opt-in stubs (controller / route). Migrations are CORE, not per-gateway.
     *
     * @return InstallStub[]
     */
    public function stubs(): array;

    /**
     * Publish the opt-in stubs (via each stub's MergeStrategy). Invoked only when
     * the operator asks for them (`payments:install --stubs`); MUST be idempotent.
     */
    public function publishStubs(InstallContext $ctx, InstallResult $result): void;

    /**
     * Next-step lines printed after a successful install.
     *
     * @return string[]
     */
    public function postInstallNotes(): array;

    /**
     * Perform the install. MUST be idempotent (safe to re-run).
     */
    public function install(InstallContext $ctx): InstallResult;

    /**
     * Whether this gateway is already installed (for re-run UX).
     */
    public function isInstalled(InstallContext $ctx): bool;
}
