<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional module (payouts) — v2.0.0 Wave 5 ADDITIVE alter of payment_payouts.
 *
 * NEVER auto-loaded. Adds a single nullable `connected_account_id` column so a
 * settlement to a CONNECTED account (a connected-account payout, created/listed
 * acct-scoped by ConnectManager) is distinguishable from a PLATFORM payout —
 * PayoutSync writes it (guarded) when the payout is observed under a connected
 * context. Additive-only: it does not touch the frozen base create migration and
 * does not change the (gateway, gateway_reference) identity, so PayoutSync's
 * upsert is unaffected and an already-installed payouts table upgrades in place.
 *
 * up()/down() are Schema::hasColumn-guarded BOTH DIRECTIONS so publishing +
 * re-running (or running this against a partial table) is idempotent, and its
 * absence is exactly the pre-Wave-5 behavior.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_payouts')) {
            return;
        }

        if (Schema::hasColumn('payment_payouts', 'connected_account_id')) {
            return;
        }

        Schema::table('payment_payouts', function (Blueprint $table): void {
            $table->string('connected_account_id')->nullable()->after('destination')->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('payment_payouts')) {
            return;
        }

        if (! Schema::hasColumn('payment_payouts', 'connected_account_id')) {
            return;
        }

        Schema::table('payment_payouts', function (Blueprint $table): void {
            $table->dropColumn('connected_account_id');
        });
    }
};
