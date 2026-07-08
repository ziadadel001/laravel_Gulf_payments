<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional module: ledger (config flag payments.schema.ledger).
 *
 * NEVER auto-loaded. Tier-A append-only single-entry money-movement log; a pure
 * projection written by the PaymentTransitioner, NEVER the authority for the
 * payments aggregates. Amount is SIGNED minor units (+capture, -refund). DDL per
 * FABLE_ROADMAP §universalSchema (payment_transactions).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_transactions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->unsignedBigInteger('payment_id');

            // authorize | capture | refund | balance_charge | fee | dispute | reversal
            $table->string('type');

            // SIGNED minor units (this is the one signed money column in the schema).
            $table->bigInteger('amount');
            $table->string('currency', 3);

            $table->string('gateway')->nullable();
            $table->string('gateway_reference')->nullable();

            // event_id + unique(payment_id,type,event_id) => idempotent replay.
            $table->string('event_id')->nullable();

            $table->timestamp('occurred_at')->nullable();
            $table->string('tenant_id')->nullable();

            $table->timestamps();

            $table->unique(['payment_id', 'type', 'event_id']);
            $table->index(['payment_id', 'occurred_at']);
            $table->index('tenant_id');

            $table->foreign('payment_id')
                ->references('id')
                ->on('payments')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_transactions');
    }
};
