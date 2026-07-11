<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional module (customers) — v2.0.0 Wave 2 ADDITIVE alter of
 * payment_customers.
 *
 * NEVER auto-loaded. Adds the customer-management columns the v2 customer surface
 * (Payments::customers()->…) needs WITHOUT touching the frozen base create
 * migration and WITHOUT changing the customer identity (gateway,
 * gateway_reference, tenant_id) — so CustomerSync's upsert is unaffected and an
 * already-installed v1 customers table upgrades in place. Every column is
 * nullable/soft and every up()/down() step is Schema::hasColumn / hasIndex
 * guarded, so publishing + re-running (or running this alongside a fresh
 * customers install) is idempotent and its absence is exactly the pre-v2
 * behavior.
 *
 * Columns added:
 *  - name                   — the customer's display name (Stripe name).
 *  - phone                  — the customer's phone (Stripe phone).
 *  - default_payment_method — the durable default "pm_..." mirrored from Stripe
 *                             invoice_settings.default_payment_method.
 *  - deleted_at             — softDeletes: delete() is a LOCAL soft-delete;
 *                             onGateway=true also removes the gateway customer.
 *
 * Index added:
 *  - unique(gateway, owner_type, owner_id, tenant_id) — the createOrGet race
 *    guard so two concurrent createOrGet() calls for the same owner adopt one
 *    row (adopt-on-UniqueConstraintViolation) instead of minting duplicates.
 *
 * address / shipping / preferred_locales are NOT columns (business-specifics-in-
 * json rule) — they live in the existing raw/metadata JSON.
 */
return new class extends Migration
{
    private const OWNER_UNIQUE = 'payment_customers_owner_gateway_tenant_unique';

    public function up(): void
    {
        if (! Schema::hasTable('payment_customers')) {
            return;
        }

        Schema::table('payment_customers', function (Blueprint $table): void {
            if (! Schema::hasColumn('payment_customers', 'name')) {
                $table->string('name')->nullable()->after('email');
            }

            if (! Schema::hasColumn('payment_customers', 'phone')) {
                $table->string('phone')->nullable()->after('name');
            }

            if (! Schema::hasColumn('payment_customers', 'default_payment_method')) {
                $table->string('default_payment_method')->nullable()->after('phone');
            }

            if (! Schema::hasColumn('payment_customers', 'deleted_at')) {
                $table->softDeletes();
            }
        });

        // The createOrGet owner-uniqueness guard. On its own Blueprint and guarded
        // by hasIndex so a re-run does not attempt to re-add it. The existing
        // (gateway, gateway_reference, tenant_id) identity unique is untouched.
        if (! Schema::hasIndex('payment_customers', self::OWNER_UNIQUE)) {
            Schema::table('payment_customers', function (Blueprint $table): void {
                $table->unique(
                    ['gateway', 'owner_type', 'owner_id', 'tenant_id'],
                    self::OWNER_UNIQUE,
                );
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('payment_customers')) {
            return;
        }

        if (Schema::hasIndex('payment_customers', self::OWNER_UNIQUE)) {
            Schema::table('payment_customers', function (Blueprint $table): void {
                $table->dropUnique(self::OWNER_UNIQUE);
            });
        }

        Schema::table('payment_customers', function (Blueprint $table): void {
            if (Schema::hasColumn('payment_customers', 'deleted_at')) {
                $table->dropSoftDeletes();
            }

            foreach (['name', 'phone', 'default_payment_method'] as $column) {
                if (Schema::hasColumn('payment_customers', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
