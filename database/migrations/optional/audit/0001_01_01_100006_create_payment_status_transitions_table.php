<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional module: audit (config flag payments.schema.audit).
 *
 * NEVER auto-loaded. Immutable audit timeline of every applied status change
 * with cause and actor, written at the PaymentTransitioner choke point inside
 * the same afterCommit envelope. DDL per FABLE_ROADMAP §universalSchema
 * (payment_status_transitions).
 *
 * event_id logically references payment_webhook_events.id (a base table). It is
 * a plain nullable indexed column, NOT a DB-level foreign key: an optional table
 * hard-referencing a base table across the opt-in seam breaks base-migration
 * teardown/rollback under sqlite FK enforcement (dropping the base
 * payment_webhook_events while this table's cascade-from-payments delete revalidates
 * it). The relation is still modelled on PaymentStatusTransition::event().
 * tenant_id is added here for parity with the universal identity pattern
 * (indexed) though it is not in the roadmap column list for this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_status_transitions', function (Blueprint $table): void {
            $table->id();

            $table->unsignedBigInteger('payment_id');

            $table->string('from_status')->nullable();
            $table->string('to_status');

            // initiation | webhook | reconcile | manual | job
            $table->string('cause')->nullable();

            // Logical reference to the base payment_webhook_events dedupe store
            // (webhook cause only) — indexed, not a DB-level FK (see class docblock).
            $table->unsignedBigInteger('event_id')->nullable()->index();

            $table->string('actor')->nullable();

            // Amount-ledger snapshots at the moment of transition (minor units).
            $table->unsignedBigInteger('amount_captured_after')->nullable();
            $table->unsignedBigInteger('amount_refunded_after')->nullable();

            $table->timestamp('occurred_at')->nullable();
            $table->string('tenant_id')->nullable();

            $table->timestamps();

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
        Schema::dropIfExists('payment_status_transitions');
    }
};
