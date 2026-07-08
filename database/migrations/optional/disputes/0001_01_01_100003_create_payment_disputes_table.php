<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional module: disputes (config flag payments.schema.disputes).
 *
 * NEVER auto-loaded. Chargeback lifecycle with evidence deadline and outcome;
 * payment status semantics are unchanged — this row carries the detail that
 * dispute.updated/closed currently drops. DDL per FABLE_ROADMAP §universalSchema
 * (payment_disputes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_disputes', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->unsignedBigInteger('payment_id');

            // Identity: (gateway, gateway_reference) — the dp_/case_id.
            $table->string('gateway');
            $table->string('gateway_reference');

            $table->unsignedBigInteger('amount');
            $table->string('currency', 3);

            // needs_response | under_review | won | lost | warning_closed
            $table->string('status')->nullable();

            $table->timestamp('evidence_due_at')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('resolved_at')->nullable();

            $table->string('event_id')->nullable();
            $table->string('tenant_id')->nullable();

            $table->timestamps();

            $table->unique(['gateway', 'gateway_reference']);
            $table->index('payment_id');
            $table->index('evidence_due_at');
            $table->index('tenant_id');

            $table->foreign('payment_id')
                ->references('id')
                ->on('payments')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_disputes');
    }
};
