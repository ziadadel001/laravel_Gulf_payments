<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional (subscriptions module): the settlement retry-ceiling counter (Wave 3).
 *
 * NEVER auto-loaded. Adds a single nullable settle_attempts column to the base
 * payments table so PaymentManager::settleBalance() can enforce a retry ceiling
 * on deposit_balance balance charges (config('payments.settlement.max_attempts')
 * declined attempts, or a hard-decline short-circuit). Every read of the column
 * is guarded by Schema::hasColumn, so when this migration has NOT been run the
 * ceiling is inert and settleBalance behaves EXACTLY as before (restore + retry
 * forever) — fully backward-compatible.
 *
 * It ships in the subscriptions module (rather than altering the frozen base
 * migration) so it is opt-in like every other Wave-2/3 schema addition; the
 * recurring-flow dunning ladder counts the subscription's own retry_attempt
 * column instead and does not need this one.
 *
 * up()/down() are hasColumn-guarded so publishing + re-running (or running this
 * alongside a fresh subscriptions install) is idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('payments', 'settle_attempts')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table): void {
            $table->unsignedInteger('settle_attempts')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('payments', 'settle_attempts')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropColumn('settle_attempts');
        });
    }
};
