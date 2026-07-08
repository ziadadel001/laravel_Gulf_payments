<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional module: customers (config flag payments.schema.customers).
 *
 * NEVER auto-loaded — this lives under database/migrations/optional and is
 * published only by `payments:install --with=customers` (or --full). Maps a
 * local owner model to a per-gateway/per-tenant customer identity (Stripe cus_,
 * PayPal payer_id). DDL per FABLE_ROADMAP §universalSchema (payment_customers).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_customers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();

            // Identity pattern: (gateway, gateway_reference, tenant_id).
            $table->string('gateway');
            $table->string('gateway_reference');
            $table->string('tenant_id')->nullable();

            // The local owner (User/Team/...); nullable for headless use.
            $table->nullableMorphs('owner');

            $table->string('email')->nullable();

            // Lossless gateway payload + business specifics.
            $table->json('raw')->nullable();
            $table->json('metadata')->nullable();

            $table->timestamps();

            $table->unique(['gateway', 'gateway_reference', 'tenant_id']);
            $table->index('tenant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_customers');
    }
};
