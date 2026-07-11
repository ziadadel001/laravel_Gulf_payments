<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\ConnectedAccountDeauthorized;
use Gulf\Payments\Models\PaymentConnectedAccount;
use Gulf\Payments\Services\ConnectedAccountSync;
use Gulf\Payments\Support\SchemaFeatures;
use Gulf\Payments\Tests\Support\ConnectOwner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * v2.0.0 Wave 3 — the R1/Wave-2 lesson applied from the start: the
 * connected_accounts model must DEGRADE (never FATAL) on a partial table lacking
 * deauthorized_at (NO unconditional SoftDeletes / boot-time schema probe), and
 * HasConnectedAccount must return null when the module is off.
 */

/**
 * Build a payment_connected_accounts table WITHOUT the deauthorized_at column, to
 * prove the model's per-query hasColumn-guarded reads/writes never fatal.
 */
function createPartialConnectedAccountsTable(): void
{
    Schema::create('payment_connected_accounts', function (Blueprint $table): void {
        $table->id();
        $table->uuid('uuid')->unique();
        $table->string('gateway');
        $table->string('gateway_reference');
        $table->string('tenant_id')->nullable();
        $table->nullableMorphs('owner');
        $table->string('type')->nullable();
        $table->boolean('charges_enabled')->default(false);
        $table->boolean('payouts_enabled')->default(false);
        $table->boolean('details_submitted')->default(false);
        $table->string('disabled_reason')->nullable();
        $table->json('requirements')->nullable();
        $table->json('raw')->nullable();
        $table->json('metadata')->nullable();
        // NO deauthorized_at column — the partial/un-migrated shape.
        $table->timestamps();
        $table->unique(['gateway', 'gateway_reference']);
    });
}

it('reads/writes a partial connected_accounts table (no deauthorized_at) without fataling (R1 lesson)', function (): void {
    config()->set('payments.schema.connected_accounts', true);
    createPartialConnectedAccountsTable();
    app(SchemaFeatures::class)->flush();

    $sync = app(ConnectedAccountSync::class);

    $event = new NormalizedEvent(
        eventId: 'evt_partial',
        type: 'account.updated',
        gatewayReference: 'acct_partial',
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => [
            'id' => 'acct_partial', 'object' => 'account', 'type' => 'express',
            'charges_enabled' => true, 'payouts_enabled' => true, 'details_submitted' => true,
        ]]],
        connectedAccountId: 'acct_partial',
    );

    // The upsert writes only columns that exist (setIfColumn) — no missing-column error.
    $sync->syncFromWebhook('stripe', $event);

    $row = PaymentConnectedAccount::query()->where('gateway_reference', 'acct_partial')->first();

    // The read helpers degrade rather than fatal on the absent column.
    expect($row)->not->toBeNull()
        ->and($row->isDeauthorized())->toBeFalse()
        ->and(PaymentConnectedAccount::query()->active()->count())->toBe(1);
});

it('deauthorize degrades on a partial table: fires the intent but skips the (absent) deauthorized_at write', function (): void {
    config()->set('payments.schema.connected_accounts', true);
    createPartialConnectedAccountsTable();
    app(SchemaFeatures::class)->flush();

    $sync = app(ConnectedAccountSync::class);

    // Seed a live row.
    $sync->syncFromWebhook('stripe', new NormalizedEvent(
        eventId: 'evt_seed',
        type: 'account.updated',
        gatewayReference: 'acct_deg',
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => ['id' => 'acct_deg', 'object' => 'account', 'charges_enabled' => true, 'payouts_enabled' => true]]],
        connectedAccountId: 'acct_deg',
    ));

    $fired = 0;
    app('events')->listen(ConnectedAccountDeauthorized::class, function () use (&$fired): void {
        $fired++;
    });

    // No missing-column fatal; the intent still fires (byte-identical degrade).
    $sync->syncDeauthorized('stripe', 'acct_deg');

    expect($fired)->toBe(1)
        ->and(PaymentConnectedAccount::query()->where('gateway_reference', 'acct_deg')->first()->isDeauthorized())->toBeFalse();
});

it('HasConnectedAccount read methods return null when the connected_accounts module is off', function (): void {
    config()->set('payments.schema.connected_accounts', false);

    Schema::create('connect_owners', function (Blueprint $table): void {
        $table->id();
    });

    $owner = ConnectOwner::query()->create();

    // No payment_connected_accounts table exists and the flag is off — the trait
    // reads short-circuit to null instead of raising a missing-table error.
    expect($owner->asConnectedAccount())->toBeNull()
        ->and($owner->connectedAccountReference())->toBeNull();
});
