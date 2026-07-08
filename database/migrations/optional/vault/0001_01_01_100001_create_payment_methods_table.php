<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional module: vault (config flag payments.schema.vault).
 *
 * NEVER auto-loaded. Tokenized vault entry (card/wallet) belonging to a
 * customer; upserted opportunistically from the existing recordSavedPaymentMethod
 * path. DDL per FABLE_ROADMAP §universalSchema (payment_methods).
 *
 * The payment_customer_id foreign key is only wired when the customers module
 * table exists, so vault can be published standalone without a fatal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->unsignedBigInteger('payment_customer_id')->nullable();

            // Identity pattern: (gateway, gateway_reference, tenant_id).
            $table->string('gateway');
            $table->string('gateway_reference');
            $table->string('tenant_id')->nullable();

            $table->string('type')->nullable();
            $table->string('brand')->nullable();
            $table->string('last4', 4)->nullable();
            $table->unsignedSmallInteger('exp_month')->nullable();
            $table->unsignedSmallInteger('exp_year')->nullable();

            $table->string('fingerprint')->nullable()->index();
            $table->boolean('is_default')->default(false);

            $table->json('raw')->nullable();

            $table->timestamps();

            $table->unique(['gateway', 'gateway_reference', 'tenant_id']);
            $table->index('tenant_id');
        });

        // FK to the customers module — only when that table is present.
        if (Schema::hasTable('payment_customers')) {
            Schema::table('payment_methods', function (Blueprint $table): void {
                $table->foreign('payment_customer_id')
                    ->references('id')
                    ->on('payment_customers')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_methods');
    }
};
