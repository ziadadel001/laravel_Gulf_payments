<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Support;

use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Support\Facades\Schema;

/**
 * Turn an optional Wave-2 schema module ON for a test: flip its config flag AND
 * run its optional migration up() on the current (test) connection.
 *
 * Optional migrations live under database/migrations/optional/<module>/ and are
 * NEVER auto-loaded, so tests that exercise a module must create its table
 * explicitly — this helper is the single place both agents' module tests do so.
 * After running the migration it flushes SchemaFeatures' memoized hasTable()
 * probe so app(SchemaFeatures::class)->enabled('<module>') sees the new table.
 *
 * Dependency-ordered: modules whose FKs reference another module's table
 * (vault→customers, fees→payouts) also load that dependency first, so a single
 * loadPaymentModule('vault') yields a fully wired schema. Re-loading a module
 * whose table already exists is a no-op (only the flag is (re)set), so repeated
 * or overlapping calls in one test process are safe.
 *
 * @param  string  $module  A SchemaFeatures module key (customers, vault, refunds,
 *                          disputes, line_items, ledger, audit, payouts, fees).
 */
function loadPaymentModule(string $module): void
{
    $module = str_replace('-', '_', $module);

    // Pull in module dependencies (FK targets) first.
    $dependencies = [
        'vault' => ['customers'],
        'fees' => ['payouts'],
    ];

    foreach ($dependencies[$module] ?? [] as $dependency) {
        loadPaymentModule($dependency);
    }

    config()->set('payments.schema.'.$module, true);

    $table = app(SchemaFeatures::class)->tableFor($module);

    // Already created (e.g. a dependency loaded it, or a prior call) — flag only.
    if ($table !== null && Schema::hasTable($table)) {
        app(SchemaFeatures::class)->flush();

        return;
    }

    $dir = dirname(__DIR__, 2).'/database/migrations/optional/'.$module;

    $files = glob($dir.'/*.php');

    foreach ($files === false ? [] : $files as $file) {
        $migration = require $file;

        // Optional migrations return an anonymous Migration subclass; call its
        // up() dynamically (the base Migration type does not declare up()).
        if (is_object($migration) && method_exists($migration, 'up')) {
            $migration->up();
        }
    }

    app(SchemaFeatures::class)->flush();
}
