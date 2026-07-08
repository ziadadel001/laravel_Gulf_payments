<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional module: line_items (config flag payments.schema.line_items).
 *
 * NEVER auto-loaded. Immutable charge-time snapshot of WHAT was paid for;
 * business specifics (SKU, plan_id, seller split, dates, campaign) live in
 * metadata json only — never columns. Rows are immutable after insert. DDL per
 * FABLE_ROADMAP §universalSchema (payment_line_items).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_line_items', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->unsignedBigInteger('payment_id');

            $table->string('type')->nullable();
            $table->string('description')->nullable();
            $table->unsignedInteger('quantity')->default(1);

            // Money: unsigned integer minor units + 3-char currency.
            $table->unsignedBigInteger('unit_amount');
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('tax_amount')->nullable();
            $table->string('currency', 3);

            // What the line refers to (product/plan/...); nullable.
            $table->nullableMorphs('sellable');

            $table->string('tenant_id')->nullable();
            $table->json('metadata')->nullable();

            $table->timestamps();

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
        Schema::dropIfExists('payment_line_items');
    }
};
