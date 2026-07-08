<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table): void {
            // --- SPEC §5.3 locked columns ---
            $table->id();
            $table->uuid('uuid')->unique();
            // Nullable: when idempotency is disabled and the app supplies no key,
            // the column stays NULL (multiple NULLs are permitted, so no dedup).
            // When enabled it is always populated (app key or minted UUIDv7) and
            // the single-column unique below enforces dedup. The GatewayManager is
            // responsible for tenant-namespacing app keys ("{tenant}:{key}") so a
            // global unique is tenant-safe without relying on NULL-distinct semantics.
            $table->string('idempotency_key')->nullable();

            $table->string('flow');
            $table->string('gateway');
            $table->string('strategy');

            $table->string('gateway_reference')->nullable();

            $table->string('status');
            $table->string('currency', 3);

            // Amount ledger — integer minor units (see Data\Money).
            $table->unsignedBigInteger('amount_authorized')->default(0);
            $table->unsignedBigInteger('amount_captured')->default(0);
            $table->unsignedBigInteger('amount_refunded')->default(0);

            // Polymorphic subject (order / booking); nullable for headless use.
            $table->nullableMorphs('subject');

            $table->string('tenant_id')->nullable();

            $table->timestamp('last_event_at')->nullable();
            $table->json('metadata')->nullable();

            // --- ADDENDUM §3 additive nullable columns (default null) ---
            $table->timestamp('expires_at')->nullable();
            $table->unsignedBigInteger('balance_due')->nullable();
            $table->timestamp('balance_due_at')->nullable();
            $table->string('saved_payment_method')->nullable();
            // Off-session customer ref (deposit_balance): the saved PM is attached
            // to this customer, and the balance charge must confirm against it.
            $table->string('customer_reference')->nullable();
            $table->unsignedBigInteger('parent_id')->nullable();

            $table->timestamps();

            // --- Indexes (SPEC §5.3) ---
            // Single-column unique: portable across sqlite/mysql/pgsql and immune to
            // the NULL-distinct hole a composite (tenant_id, idempotency_key) unique
            // has when tenant_id is NULL (the single-tenant default). Tenant scoping
            // is applied by the manager namespacing the key, not by the index shape.
            $table->unique('idempotency_key');
            $table->index('tenant_id');
            $table->index('gateway_reference');

            // --- ADDENDUM §3 additive indexes for the sweeper jobs ---
            $table->index('expires_at');
            $table->index('balance_due_at');

            // Balance charge links back to its deposit row.
            $table->foreign('parent_id')
                ->references('id')
                ->on('payments')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
