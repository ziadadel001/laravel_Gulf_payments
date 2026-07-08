<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional module: fees (config flag payments.schema.fees).
 *
 * NEVER auto-loaded. Processing/application/dispute fee rows against a payment
 * or a payout, harvested from balance-transaction data already in raw payloads —
 * makes net revenue computable. DDL per FABLE_ROADMAP §universalSchema
 * (payment_fees).
 *
 * The payout_id foreign key is only wired when the payouts module table exists,
 * so fees can be published standalone without a fatal. The
 * unique(gateway, gateway_reference) is added (beyond the roadmap column list)
 * so the write site can upsert idempotently on the txn_/fee id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_fees', function (Blueprint $table): void {
            $table->id();

            // The payment OR payout the fee is charged against.
            $table->nullableMorphs('feeable');

            $table->unsignedBigInteger('payout_id')->nullable();

            // Identity: (gateway, gateway_reference) — the txn_/fee id.
            $table->string('gateway');
            $table->string('gateway_reference')->nullable();

            $table->string('fee_type')->nullable();

            $table->unsignedBigInteger('amount');
            $table->string('currency', 3);

            $table->string('tenant_id')->nullable();
            $table->json('raw')->nullable();

            $table->timestamps();

            $table->unique(['gateway', 'gateway_reference']);
            $table->index('tenant_id');
        });

        // FK to the payouts module — only when that table is present.
        if (Schema::hasTable('payment_payouts')) {
            Schema::table('payment_fees', function (Blueprint $table): void {
                $table->foreign('payout_id')
                    ->references('id')
                    ->on('payment_payouts')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_fees');
    }
};
