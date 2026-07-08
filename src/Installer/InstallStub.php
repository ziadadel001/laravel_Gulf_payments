<?php

declare(strict_types=1);

namespace Gulf\Payments\Installer;

/**
 * An opt-in file a gateway installer publishes (SPEC §7.1) — e.g. a webhook
 * controller or a route fragment. Migrations are CORE, not per-gateway, so
 * stubs cover only optional scaffolding.
 *
 * Immutable value object: absolute-or-package-relative $source template path,
 * an app-relative $destination, the MergeStrategy that governs reconciliation,
 * and, for AppendMarkers, the marker label that bounds the idempotent block.
 */
final readonly class InstallStub
{
    public function __construct(
        public string $source,
        public string $destination,
        public MergeStrategy $strategy = MergeStrategy::SkipIfExists,
        public ?string $marker = null,
    ) {}
}
