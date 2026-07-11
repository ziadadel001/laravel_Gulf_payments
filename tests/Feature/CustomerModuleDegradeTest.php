<?php

declare(strict_types=1);

use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Models\PaymentCustomer;
use Gulf\Payments\Support\SchemaFeatures;
use Gulf\Payments\Tests\Support\CustomerOwner;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Gulf\Payments\Tests\Support\VaultOwner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Fable v2 Wave-2 BLOCKER-1 + finding 7: the customers module must DEGRADE (never
 * FATAL) on an un-ALTERed / absent table. PaymentCustomer's soft-delete read
 * filter is column-guarded PER QUERY (ColumnGuardedSoftDeletingScope), so a v1
 * customers table without the Wave-2 deleted_at column reads without error, while
 * a migrated table still hides trashed rows — both proven in the SAME suite run.
 */

/**
 * Build a v1-shape payment_customers table: the base create migration WITHOUT the
 * Wave-2 ALTER (no deleted_at / name / phone / default_payment_method / owner
 * unique index).
 */
function createV1ShapeCustomersTable(): void
{
    Schema::create('payment_customers', function (Blueprint $table): void {
        $table->id();
        $table->uuid('uuid')->unique();
        $table->string('gateway');
        $table->string('gateway_reference');
        $table->string('tenant_id')->nullable();
        $table->nullableMorphs('owner');
        $table->string('email')->nullable();
        $table->json('raw')->nullable();
        $table->json('metadata')->nullable();
        $table->timestamps();
        $table->unique(['gateway', 'gateway_reference', 'tenant_id']);
        $table->index('tenant_id');
    });

    // A minimal payment_methods table so HasPaymentMethods::paymentMethods()'s
    // final query has a table to hit (vault carries no deleted_at at all).
    Schema::create('payment_methods', function (Blueprint $table): void {
        $table->id();
        $table->uuid('uuid')->unique();
        $table->unsignedBigInteger('payment_customer_id')->nullable();
        $table->string('gateway');
        $table->string('gateway_reference');
        $table->string('tenant_id')->nullable();
        $table->boolean('is_default')->default(false);
        $table->timestamps();
        $table->unique(['gateway', 'gateway_reference', 'tenant_id']);
    });
}

it('reads a v1-shape customers table (no deleted_at ALTER) without fataling (Fable BLOCKER-1)', function (): void {
    config()->set('payments.schema.customers', true);
    createV1ShapeCustomersTable();
    app(SchemaFeatures::class)->flush();

    Schema::create('vault_owners', function ($table): void {
        $table->id();
    });

    $owner = VaultOwner::query()->create();

    // Insert an owner-morphed mirror row on the un-ALTERed table.
    PaymentCustomer::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'gateway' => 'stripe',
        'gateway_reference' => 'cus_v1_shape',
        'tenant_id' => null,
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
        'email' => 'v1@example.test',
    ]);

    // NONE of these read sites fatal on the missing deleted_at column (the stock
    // SoftDeletes global scope's whereNull('deleted_at') would have): the guarded
    // scope simply omits the filter when the column is absent.
    expect(Payments::customers()->all())->toHaveCount(1);
    expect(Payments::customers()->forOwner($owner)?->reference)->toBe('cus_v1_shape');
    expect($owner->paymentMethods())->toHaveCount(0);

    // syncDeleted degrades: it fires the deleted intent but skips the soft-delete
    // WRITE (no deleted_at column), so the row stays readable — byte-identical to
    // v1, which never soft-deleted.
    $deleted = Payments::customers()->delete('cus_v1_shape');

    expect($deleted->deleted)->toBeTrue()
        ->and(Payments::customers()->all())->toHaveCount(1);
});

it('still hides trashed rows on a MIGRATED customers table (soft-delete works when deleted_at exists)', function (): void {
    loadPaymentModule('customers'); // full table WITH the Wave-2 deleted_at ALTER.

    PaymentCustomer::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'gateway' => 'stripe',
        'gateway_reference' => 'cus_migrated',
        'tenant_id' => null,
        'email' => 'migrated@example.test',
    ]);

    PaymentCustomer::query()->where('gateway_reference', 'cus_migrated')->first()->delete();

    // The column-guarded scope applies whereNull('deleted_at') here (column exists),
    // so a default read hides the trashed row; withTrashed() reveals it.
    expect(PaymentCustomer::query()->where('gateway_reference', 'cus_migrated')->exists())->toBeFalse()
        ->and(PaymentCustomer::withTrashed()->where('gateway_reference', 'cus_migrated')->first()->trashed())->toBeTrue();
});

it('asGatewayCustomer/gatewayCustomerId degrade to null when the customers module is off (Fable finding 7)', function (): void {
    config()->set('payments.schema.customers', false);

    Schema::create('customer_owners', function ($table): void {
        $table->id();
    });

    $owner = CustomerOwner::query()->create();

    // No payment_customers table exists and the flag is off — the trait read
    // short-circuits to null instead of raising a missing-table error.
    expect($owner->gatewayCustomerId())->toBeNull()
        ->and($owner->asGatewayCustomer()->reference)->toBeNull();
});
