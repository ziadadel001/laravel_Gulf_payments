<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics\Rules;

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorResult;
use Gulf\Payments\Diagnostics\DoctorRule;
use Illuminate\Support\Facades\Schema;

/**
 * The owned 'payments' ledger table must exist before anything else can work.
 * Skipped (Ok, informational) when persistence is disabled outright.
 */
final class CoreMigrationsRanRule implements DoctorRule
{
    public function key(): string
    {
        return 'core_migrations';
    }

    public function run(DoctorContext $context): DoctorResult
    {
        if (! (bool) $context->config->get('payments.persistence.enabled', true)) {
            return DoctorResult::ok($this->key(), 'Persistence is disabled; skipping migration check.');
        }

        $connection = $context->config->get('payments.persistence.connection');

        try {
            $hasTable = Schema::connection(is_string($connection) && $connection !== '' ? $connection : null)
                ->hasTable('payments');
        } catch (\Throwable $e) {
            return DoctorResult::error($this->key(), 'Could not inspect the database schema: '.$e->getMessage());
        }

        if (! $hasTable) {
            return DoctorResult::error(
                $this->key(),
                "The 'payments' table does not exist. Run `php artisan migrate`.",
            );
        }

        return DoctorResult::ok($this->key(), "The 'payments' table exists.");
    }
}
