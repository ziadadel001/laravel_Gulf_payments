<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional module (disputes) — v2.1 ADDITIVE alter of payment_disputes.
 *
 * NEVER auto-loaded. Adds two nullable columns so the single most decision-
 * relevant chargeback field (Stripe's dispute `reason`) is retained and the
 * lossless `raw` backstop every other sync table already carries is restored
 * here too — disputes was the only sync table dropping the untouched payload.
 * DisputeSync writes both (guarded) via the Schema::hasColumn guard.
 *
 * Additive-only: it does not touch the frozen base create migration and does not
 * change the (gateway, gateway_reference) identity, so the dispute upsert idiom
 * is unaffected and an already-installed disputes table upgrades in place.
 *
 * up()/down() are Schema::hasColumn-guarded per column BOTH DIRECTIONS so
 * publishing + re-running (or running this against a partial table) is
 * idempotent, and its absence is exactly the pre-v2.1 behavior. Every read of
 * the columns is hasColumn-guarded by the writer (R1 lesson).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_disputes')) {
            return;
        }

        Schema::table('payment_disputes', function (Blueprint $table): void {
            if (! Schema::hasColumn('payment_disputes', 'reason')) {
                $table->string('reason')->nullable()->after('status');
            }

            if (! Schema::hasColumn('payment_disputes', 'raw')) {
                $table->json('raw')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('payment_disputes')) {
            return;
        }

        Schema::table('payment_disputes', function (Blueprint $table): void {
            if (Schema::hasColumn('payment_disputes', 'reason')) {
                $table->dropColumn('reason');
            }

            if (Schema::hasColumn('payment_disputes', 'raw')) {
                $table->dropColumn('raw');
            }
        });
    }
};
