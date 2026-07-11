<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional module: connected_accounts (config flag payments.schema.connected_accounts).
 *
 * v2.0.0 Wave 3 (Connect ACCOUNTS + ingress, Edge 2a). NEVER auto-loaded — this
 * lives under database/migrations/optional and is published only by
 * `payments:install --with=connected_accounts` (or --full). Maps a local owner
 * model (a seller/vendor) to its per-gateway Stripe Connect "acct_..." identity
 * and mirrors the account onboarding state the account.* connect webhooks report.
 *
 * IDENTITY: a Stripe acct_ is globally unique per gateway, so unique(gateway,
 * gateway_reference) is the authoritative key; the wider unique(gateway,
 * gateway_reference, tenant_id) matches the RefundSync/CustomerSync upsert idiom
 * ConnectedAccountSync uses. deauthorized_at is a PLAIN nullable timestamp column
 * (NOT SoftDeletes) — the model applies no unconditional read scope; any
 * "hide deauthorized" filter is applied PER QUERY behind a hasColumn guard
 * (Wave-2 R1 lesson). requirements/raw carry lossless gateway payload and are
 * Redactor-scrubbed at rest by ConnectedAccountSync.
 *
 * NO payments.connected_account_id core column is added here — that is Wave 4
 * (charge models). This wave is account lifecycle + ingress only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_connected_accounts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();

            // Identity: acct_ is globally unique per gateway.
            $table->string('gateway');
            $table->string('gateway_reference');
            $table->string('tenant_id')->nullable();

            // The local owner (seller/vendor: User/Team/...); nullable for headless.
            $table->nullableMorphs('owner');

            // express | standard | custom.
            $table->string('type')->nullable();

            // Onboarding capability state mirrored from account.updated.
            $table->boolean('charges_enabled')->default(false);
            $table->boolean('payouts_enabled')->default(false);
            $table->boolean('details_submitted')->default(false);

            // requirements.disabled_reason, plus the lossless requirements/raw blobs.
            $table->string('disabled_reason')->nullable();
            $table->json('requirements')->nullable();
            $table->json('raw')->nullable();
            $table->json('metadata')->nullable();

            // Stamped by ConnectedAccountSync on account.application.deauthorized.
            // A PLAIN nullable timestamp — deliberately NOT a SoftDeletes column.
            $table->timestamp('deauthorized_at')->nullable();

            $table->timestamps();

            $table->unique(['gateway', 'gateway_reference']);
            $table->unique(['gateway', 'gateway_reference', 'tenant_id']);
            $table->index('tenant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_connected_accounts');
    }
};
