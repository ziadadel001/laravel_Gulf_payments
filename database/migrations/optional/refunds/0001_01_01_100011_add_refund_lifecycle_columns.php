<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional module (refunds) — v2.0.0 Wave 1 ADDITIVE alter of payment_refunds.
 *
 * NEVER auto-loaded. Adds the refund-management columns the v2 side-interface
 * surface (Payments::refunds()->…) needs, WITHOUT touching the frozen base
 * create migration and WITHOUT changing the refund identity (gateway,
 * gateway_reference) — so RefundSync's upsert is unaffected and an already-
 * installed v1 refunds table upgrades in place. Every column is nullable and
 * every up()/down() step is Schema::hasColumn-guarded, so publishing +
 * re-running (or running this alongside a fresh refunds install) is idempotent
 * and its absence is exactly the pre-v2 behavior.
 *
 * Columns added:
 *  - idempotency_key  — the row-first uuid7 (tenant/acct-namespaced), UNIQUE.
 *                       Persisted BEFORE the gateway call so a retry reuses the
 *                       row's key and a second intended refund is a new row/key
 *                       (this is what kills the v1 same-amount-partial limitation
 *                       for the sub-manager path).
 *  - charge_reference — the ch_ a refund was issued against (refund-by-charge).
 *  - failure_reason   — Stripe Refund.failure_reason on a failed refund.
 *  - canceled_at      — stamped when a requires_action refund is canceled.
 *  - application_fee_refund — the resulting fr_ id (1:1 attribute, never a row).
 *  - transfer_reversal      — the resulting trr_/source_transfer_reversal id.
 *  - connected_account_id   — acct_ the refund was created under (DORMANT until
 *                             Edge 2 / Connect ships; reads are hasColumn-guarded).
 *
 * gateway_reference is relaxed to NULLABLE: the row-first insert stores a
 * 'pending' row with gateway_reference = NULL and stamps the re_ onto the SAME
 * row (found by idempotency_key) once the gateway returns. The (gateway,
 * gateway_reference) unique treats NULLs as distinct on MySQL/Postgres/SQLite,
 * so multiple in-flight pending rows coexist.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_refunds')) {
            return;
        }

        Schema::table('payment_refunds', function (Blueprint $table): void {
            if (! Schema::hasColumn('payment_refunds', 'idempotency_key')) {
                $table->string('idempotency_key')->nullable()->unique();
            }

            if (! Schema::hasColumn('payment_refunds', 'charge_reference')) {
                $table->string('charge_reference')->nullable();
            }

            if (! Schema::hasColumn('payment_refunds', 'failure_reason')) {
                $table->string('failure_reason')->nullable();
            }

            if (! Schema::hasColumn('payment_refunds', 'canceled_at')) {
                $table->timestamp('canceled_at')->nullable();
            }

            if (! Schema::hasColumn('payment_refunds', 'application_fee_refund')) {
                $table->string('application_fee_refund')->nullable();
            }

            if (! Schema::hasColumn('payment_refunds', 'transfer_reversal')) {
                $table->string('transfer_reversal')->nullable();
            }

            if (! Schema::hasColumn('payment_refunds', 'connected_account_id')) {
                $table->string('connected_account_id')->nullable();
            }
        });

        // Relax the frozen NOT NULL on gateway_reference so a row-first 'pending'
        // refund can persist before the gateway assigns its re_. Runs on its own
        // Blueprint (a ->change() must not be batched with the add-columns above
        // on some grammars).
        Schema::table('payment_refunds', function (Blueprint $table): void {
            $table->string('gateway_reference')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('payment_refunds')) {
            return;
        }

        // Drop the unique index BEFORE its column — SQLite rebuilds the table on
        // drop-column and fails if a lingering index still references it.
        if (Schema::hasColumn('payment_refunds', 'idempotency_key')) {
            Schema::table('payment_refunds', function (Blueprint $table): void {
                $table->dropUnique('payment_refunds_idempotency_key_unique');
            });
        }

        Schema::table('payment_refunds', function (Blueprint $table): void {
            foreach ([
                'idempotency_key',
                'charge_reference',
                'failure_reason',
                'canceled_at',
                'application_fee_refund',
                'transfer_reversal',
                'connected_account_id',
            ] as $column) {
                if (Schema::hasColumn('payment_refunds', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
