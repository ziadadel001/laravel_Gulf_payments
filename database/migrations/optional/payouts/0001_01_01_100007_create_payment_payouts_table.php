<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional module: payouts (config flag payments.schema.payouts).
 *
 * NEVER auto-loaded. Gateway settlements to the merchant/connected account
 * (Stripe po_, PayPal batch), fed from payout webhooks. Does NOT reference any
 * payment row. DDL per FABLE_ROADMAP §universalSchema (payment_payouts).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_payouts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();

            // Identity: (gateway, gateway_reference) — the po_/batch id.
            $table->string('gateway');
            $table->string('gateway_reference');

            $table->unsignedBigInteger('amount');
            $table->string('currency', 3);

            // pending | in_transit | paid | failed
            $table->string('status')->nullable();

            $table->date('arrival_date')->nullable();
            $table->string('destination')->nullable();

            $table->string('tenant_id')->nullable();
            $table->json('raw')->nullable();

            $table->timestamps();

            $table->unique(['gateway', 'gateway_reference']);
            $table->index('tenant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_payouts');
    }
};
