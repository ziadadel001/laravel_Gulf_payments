<?php

declare(strict_types=1);

use Gulf\Payments\PaymentsServiceProvider;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Support\ServiceProvider;

/*
 * Regression guard for MF-5: the vendor:publish groups for the opt-in universal
 * schema modules are derived from SchemaFeatures::MODULE_TABLES (the single source
 * of truth), so every module — including transfers, which was previously dropped
 * from the hardcoded literal — gets its own publish tag AND rides the
 * payments-full-migrations group.
 */

/**
 * Normalize a filesystem path to forward slashes so Windows/Unix key comparisons
 * are stable (the provider builds paths by concatenating __DIR__ with a
 * forward-slash suffix, yielding mixed separators on Windows).
 */
function normalizePublishPath(string $path): string
{
    return str_replace('\\', '/', $path);
}

it('registers a publish tag for every module in the single source of truth', function (): void {
    foreach (array_keys(SchemaFeatures::MODULE_TABLES) as $module) {
        $tag = 'payments-'.str_replace('_', '-', $module).'-migrations';

        $paths = ServiceProvider::pathsToPublish(PaymentsServiceProvider::class, $tag);

        expect($paths)->not->toBeEmpty("tag [$tag] should be a registered publish group");
    }
});

it('registers the transfers publish tag pointing at the transfers migrations dir', function (): void {
    $paths = ServiceProvider::pathsToPublish(
        PaymentsServiceProvider::class,
        'payments-transfers-migrations',
    );

    expect($paths)->not->toBeEmpty();

    $sources = array_map(normalizePublishPath(...), array_keys($paths));

    expect(collect($sources)->contains(
        fn (string $src): bool => str_ends_with($src, 'database/migrations/optional/transfers'),
    ))->toBeTrue();
});

it('includes payment_transfers in the payments-full-migrations publish set', function (): void {
    $paths = ServiceProvider::pathsToPublish(
        PaymentsServiceProvider::class,
        'payments-full-migrations',
    );

    $sources = array_map(normalizePublishPath(...), array_keys($paths));

    // All 12 modules publish under the full tag — none silently dropped.
    expect($paths)->toHaveCount(count(SchemaFeatures::MODULE_TABLES))
        ->and(collect($sources)->contains(
            fn (string $src): bool => str_ends_with($src, 'database/migrations/optional/transfers'),
        ))->toBeTrue();
});

it('carries all 12 modules including transfers in MODULE_TABLES', function (): void {
    expect(SchemaFeatures::MODULE_TABLES)
        ->toHaveCount(12)
        ->and(SchemaFeatures::MODULE_TABLES)->toHaveKey('transfers', 'payment_transfers');
});
