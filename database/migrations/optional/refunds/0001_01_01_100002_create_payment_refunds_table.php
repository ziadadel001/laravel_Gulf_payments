<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional module: refunds (config flag payments.schema.refunds).
 *
 * NEVER auto-loaded. One row per individual gateway refund (API- or
 * dashboard-initiated), additive beside the authoritative amount_refunded
 * aggregate on the payments row. DDL per FABLE_ROADMAP §universalSchema
 * (payment_refunds).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_refunds', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->unsignedBigInteger('payment_id');

            // Identity: (gateway, gateway_reference) — the re_/refund_id.
            $table->string('gateway');
            $table->string('gateway_reference');

            // Money: unsigned integer minor units + 3-char currency.
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3);

            $table->string('status')->nullable();
            $table->string('reason')->nullable();

            // Originating webhook event id (idempotency across the two write sites).
            $table->string('event_id')->nullable();

            $table->string('tenant_id')->nullable();

            $table->timestamps();

            $table->unique(['gateway', 'gateway_reference']);
            $table->index('payment_id');
            $table->index('tenant_id');

            $table->foreign('payment_id')
                ->references('id')
                ->on('payments')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refunds');
    }
};
