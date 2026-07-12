<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Support;

use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Turn an optional Wave-2 schema module ON for a test: flip its config flag AND
 * run its optional migration up() on the current (test) connection.
 *
 * Optional migrations live under database/migrations/optional/<module>/ and are
 * NEVER auto-loaded, so tests that exercise a module must create its table
 * explicitly — this helper is the single place both agents' module tests do so.
 * After running the migration it flushes SchemaFeatures' memoized hasTable()
 * probe so app(SchemaFeatures::class)->enabled('<module>') sees the new table,
 * AND flushes Eloquent's static guardable-columns cache so a column this module
 * ADDS to an existing table (e.g. connected_accounts -> payments.connected_account_id)
 * is seen as mass-assignable. That cache (Model::$guardableColumns, keyed by class)
 * is populated the first time any model is mass-assigned and, being static, would
 * otherwise survive the per-test app refresh — so an earlier test that touched the
 * model BEFORE the column existed would poison every later test into silently
 * dropping the new column on create().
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
        flushGuardableColumnsCache();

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
    flushGuardableColumnsCache();
}

/**
 * Reset Eloquent's static per-class column listing used by mass-assignment guarding
 * (Model::$guardableColumns). It memoizes the table's columns the first time a model
 * is mass-assigned; because it is static it outlives the per-test application refresh,
 * so once a module ALTERs a table to add a column, models must re-probe the schema to
 * treat that column as fillable. No public flush exists, so reset it via reflection.
 */
function flushGuardableColumnsCache(): void
{
    $property = new \ReflectionProperty(Model::class, 'guardableColumns');
    $property->setAccessible(true);
    $property->setValue(null, []);
}
