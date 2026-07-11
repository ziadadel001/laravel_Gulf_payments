<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional module: transfers (config flag payments.schema.transfers).
 *
 * v2.0.0 Wave 5 (Money movement, Edge 2c). NEVER auto-loaded — this lives under
 * database/migrations/optional and is published only by
 * `payments:install --with=transfers` (or --full). Records one row per gateway
 * transfer (Stripe "tr_...") moving funds from the PLATFORM balance to a
 * connected account — the money-movement half of separate charges + transfers,
 * and the reconciliation anchor for transfer reversals. Fed by both the
 * transfer.* connect webhook stream and the ConnectManager transfer op; the
 * SOLE writer is Services\TransferSync (payout-class-style — this table NEVER
 * mutates a payment row).
 *
 * IDENTITY: a Stripe tr_ is globally unique per gateway, so unique(gateway,
 * gateway_reference) is the authoritative key TransferSync upserts on (the
 * RefundSync/ConnectedAccountSync idiom). amount_reversed accumulates the
 * transfer-reversal (trr_) total so a partial-then-full reversal reconciles
 * against `amount`. payment_id is the OPTIONAL back-ref to the platform payment
 * a source_transaction (ch_) maps to, so a reversal can reconcile against the
 * original ledger row; it is nullable because a transfer_group / independent
 * transfer need not map to any single payments.id. raw/metadata carry the
 * lossless gateway payload and are Redactor-scrubbed at rest by TransferSync.
 *
 * R1 LESSON: PaymentTransfer carries NO SoftDeletes global scope; every column
 * read/write in TransferSync + the model is hasColumn-guarded (per-query), so a
 * partial/un-migrated table degrades rather than fatals.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_transfers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();

            // Identity: tr_ is globally unique per gateway.
            $table->string('gateway');
            $table->string('gateway_reference');

            // The destination connected account (acct_...) the funds move to.
            $table->string('connected_account_id')->nullable()->index();

            // Optional back-ref to the platform payment the source_transaction
            // (ch_) maps to, so a reversal reconciles against the original ledger.
            // Nullable: a transfer_group / independent transfer maps to no single
            // payments.id.
            $table->unsignedBigInteger('payment_id')->nullable()->index();

            $table->unsignedBigInteger('amount');
            $table->string('currency', 3);

            // Accumulated transfer-reversal (trr_) total; reconciles against
            // `amount` for partial/full reversals.
            $table->unsignedBigInteger('amount_reversed')->default(0);

            // The separate-charges-and-transfers grouping tag + the platform
            // charge (ch_) the transfer draws its source funds from.
            $table->string('transfer_group')->nullable()->index();
            $table->string('source_transaction')->nullable();

            $table->string('status')->nullable();

            $table->json('raw')->nullable();
            $table->json('metadata')->nullable();

            $table->string('tenant_id')->nullable();

            $table->timestamps();

            $table->unique(['gateway', 'gateway_reference']);
            $table->index('tenant_id');
        });

        // FK to the base payments table — only when it is present (it always is
        // for a real install; guarded for symmetry with the fees->payouts FK).
        if (Schema::hasTable('payments')) {
            Schema::table('payment_transfers', function (Blueprint $table): void {
                $table->foreign('payment_id')
                    ->references('id')
                    ->on('payments')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_transfers');
    }
};
