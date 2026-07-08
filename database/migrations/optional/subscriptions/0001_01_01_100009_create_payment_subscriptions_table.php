<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional module: subscriptions (config flag payments.schema.subscriptions, Wave 3).
 *
 * NEVER auto-loaded. The recurring schedule + dunning state behind RecurringFlow.
 * Each renewal remains a normal payments row (parent_id -> anchor), so
 * refund/void/dispute keep working; this table only holds the schedule, the saved
 * off-session PM/customer, the amount, and the dunning counters. DDL per
 * FABLE_ROADMAP §universalSchema (payment_subscriptions), plus period_index (the
 * count of successfully charged periods) which — with retry_attempt — makes each
 * renewal charge's idempotency key deterministic yet retry-distinct.
 *
 * anchor_payment_id FKs the base payments table with cascadeOnDelete, exactly as
 * the other optional per-payment tables do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->unsignedBigInteger('anchor_payment_id');

            // The saved off-session identity the renewals charge against.
            $table->string('customer_reference')->nullable();
            $table->string('saved_payment_method')->nullable();

            // Money: unsigned integer minor units + 3-char currency.
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);

            // ISO-8601 duration between renewals, e.g. 'P1M', 'P1Y', 'P7D'.
            $table->string('period');

            $table->timestamp('next_charge_at')->nullable()->index();

            // Count of successfully charged periods (the deterministic-key discriminator).
            $table->unsignedInteger('period_index')->default(0);

            // Dunning counter for the CURRENT period (reset to 0 on a successful charge).
            $table->unsignedInteger('retry_attempt')->default(0);

            // active | past_due | canceled
            $table->string('status')->default('active');

            $table->nullableMorphs('subject');

            $table->string('tenant_id')->nullable()->index();

            $table->json('metadata')->nullable();

            $table->timestamps();

            $table->foreign('anchor_payment_id')
                ->references('id')
                ->on('payments')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_subscriptions');
    }
};
