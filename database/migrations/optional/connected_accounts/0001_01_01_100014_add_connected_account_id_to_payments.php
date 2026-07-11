<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional (connected_accounts module): the direct-charge header-replay column
 * (v2.0.0 Wave 4 — Connect charge models, Edge 2b).
 *
 * NEVER auto-loaded. Adds a single nullable connected_account_id column to the
 * base payments table so a DIRECT-charge row (whose PaymentIntent lives ON the
 * connected account) can persist the "acct_..." identity it was created against.
 * Direct-charge follow-ups (capture / void / refund / retrieve / reconcile) read
 * it back via PaymentRecord::connectedAccountId() to replay the Stripe-Account
 * header on the PLATFORM api_key. DESTINATION charges leave it NULL — their
 * PaymentIntent lives on the platform, so no header replay is ever needed.
 *
 * RATIFIED core-column exception (settle_attempts precedent): this is a
 * Schema::hasColumn-GUARDED add-column migration placed INSIDE the
 * connected_accounts module dir rather than the frozen base payments migration,
 * so it is opt-in and inert until `payments:install --with=connected_accounts`
 * publishes it. Every read of the column is hasColumn-guarded
 * (PaymentRecord::connectedAccountId returns null when the column is absent), so
 * an un-migrated table degrades rather than fatals — fully backward-compatible.
 *
 * up()/down() are hasColumn-guarded so publishing + re-running (or running this
 * against a partial table) is idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('payments', 'connected_account_id')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table): void {
            $table->string('connected_account_id')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('payments', 'connected_account_id')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropColumn('connected_account_id');
        });
    }
};
