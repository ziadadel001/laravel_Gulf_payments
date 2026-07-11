<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional module (fees) — v2.0.0 Wave 5 ADDITIVE alter of payment_fees.
 *
 * NEVER auto-loaded. Adds a single nullable/soft `refunded_amount` column so an
 * application-fee refund (fr_...) can be recorded against its fee_type=
 * 'application_fee' row WITHOUT a new table (Edge 2 owns this write via the
 * ApplicationFeeRefunded event). Additive-only: it does not touch the frozen
 * base create migration and does not change the (gateway, gateway_reference)
 * identity, so the fee upsert idiom is unaffected and an already-installed
 * fees table upgrades in place.
 *
 * up()/down() are Schema::hasColumn-guarded BOTH DIRECTIONS so publishing +
 * re-running (or running this against a partial table) is idempotent, and its
 * absence is exactly the pre-Wave-5 behavior. Every read of the column is
 * hasColumn-guarded by the writer (R1 lesson).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_fees')) {
            return;
        }

        if (Schema::hasColumn('payment_fees', 'refunded_amount')) {
            return;
        }

        Schema::table('payment_fees', function (Blueprint $table): void {
            $table->unsignedBigInteger('refunded_amount')->default(0)->after('amount');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('payment_fees')) {
            return;
        }

        if (! Schema::hasColumn('payment_fees', 'refunded_amount')) {
            return;
        }

        Schema::table('payment_fees', function (Blueprint $table): void {
            $table->dropColumn('refunded_amount');
        });
    }
};
