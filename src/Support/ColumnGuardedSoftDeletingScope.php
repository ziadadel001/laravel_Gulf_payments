<?php

declare(strict_types=1);

namespace Gulf\Payments\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * A drop-in replacement for Eloquent's SoftDeletingScope whose whereNull(
 * 'deleted_at') READ filter is decided PER QUERY, guarded by the column actually
 * existing (Fable v2 Wave-2 BLOCKER-1).
 *
 * The stock SoftDeletingScope adds an UNCONDITIONAL whereNull('deleted_at') to
 * every query. On an optional-module table that lacks the Wave-2 deleted_at
 * column (a v1 customers table that was never ALTERed), that turns every read
 * into a fatal missing-column SQL error — including pre-existing v1 relation
 * reads. This scope instead probes the column at query-build time (inside
 * apply(), never at boot) so:
 *   - a MIGRATED table still hides trashed rows (the filter is applied); and
 *   - an un-ALTERed table DEGRADES (the filter is skipped, no fatal),
 * which is byte-identical to the pre-soft-delete v1 read.
 *
 * The probe is intentionally NOT memoized: Eloquent boots a model once per
 * process, so a boot-time (or cross-query-memoized) decision would freeze the
 * FIRST-seen schema for the whole run and break either the v1-shape path or the
 * migrated path under a shared-process test runner. A fresh per-query schema
 * probe is the price of the degrade-not-fatal guarantee for this OPTIONAL module.
 *
 * It EXTENDS SoftDeletingScope (and defers to parent::apply()/extend()) so
 * withTrashed() / withoutTrashed() / onlyTrashed() / restore() and trashed()
 * keep working exactly as before.
 */
final class ColumnGuardedSoftDeletingScope extends SoftDeletingScope
{
    public function apply(Builder $builder, Model $model): void
    {
        if ($this->deletedAtColumnExists($model)) {
            parent::apply($builder, $model);
        }
    }

    private function deletedAtColumnExists(Model $model): bool
    {
        $column = method_exists($model, 'getDeletedAtColumn')
            ? $model->getDeletedAtColumn()
            : 'deleted_at';

        return $model->getConnection()
            ->getSchemaBuilder()
            ->hasColumn($model->getTable(), $column);
    }
}
