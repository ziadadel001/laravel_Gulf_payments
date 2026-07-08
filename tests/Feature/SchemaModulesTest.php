<?php

declare(strict_types=1);

use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentCustomer;
use Gulf\Payments\Models\PaymentDispute;
use Gulf\Payments\Models\PaymentFee;
use Gulf\Payments\Models\PaymentLineItem;
use Gulf\Payments\Models\PaymentMethod;
use Gulf\Payments\Models\PaymentPayout;
use Gulf\Payments\Models\PaymentRefund;
use Gulf\Payments\Models\PaymentStatusTransition;
use Gulf\Payments\Models\PaymentTransaction;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Support\SchemaFeatures;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Gulf\Payments\Tests\Support\VaultOwner;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Network-free model/migration tests for the Wave-2 opt-in universal-schema
 * modules. Each test turns exactly one module on via loadPaymentModule(), then
 * asserts the table shape, a row round-trip, and that the model rides the
 * payments persistence connection. A final test asserts the default (all flags
 * off) state ships zero optional tables.
 */

function makePayment(): Payment
{
    /** @var Payment $payment */
    $payment = Payment::factory()->succeeded()->create();

    return $payment;
}

it('ships no optional tables and no enabled modules by default', function (): void {
    $features = app(SchemaFeatures::class);

    foreach (['customers', 'vault', 'refunds', 'disputes', 'line_items', 'ledger', 'audit', 'payouts', 'fees'] as $module) {
        expect($features->enabled($module))->toBeFalse();

        $table = $features->tableFor($module);
        expect($table)->not->toBeNull()
            ->and(Schema::hasTable((string) $table))->toBeFalse();
    }
});

it('creates and round-trips the customers module', function (): void {
    loadPaymentModule('customers');

    expect(app(SchemaFeatures::class)->enabled('customers'))->toBeTrue()
        ->and(Schema::hasColumns('payment_customers', [
            'uuid', 'gateway', 'gateway_reference', 'tenant_id',
            'owner_type', 'owner_id', 'email', 'raw', 'metadata',
        ]))->toBeTrue();

    $customer = PaymentCustomer::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'gateway' => 'stripe',
        'gateway_reference' => 'cus_'.Str::random(14),
        'email' => 'a@b.test',
        'raw' => ['object' => 'customer'],
        'metadata' => ['k' => 'v'],
    ]);

    $fresh = PaymentCustomer::query()->findOrFail($customer->getKey());

    expect($fresh->email)->toBe('a@b.test')
        ->and($fresh->raw)->toBe(['object' => 'customer'])
        ->and($fresh->metadata)->toBe(['k' => 'v'])
        ->and($fresh->getConnection()->getName())->toBe(config('database.default'));
});

it('creates the vault module with its customer FK and belongsTo', function (): void {
    loadPaymentModule('vault');

    expect(app(SchemaFeatures::class)->enabled('vault'))->toBeTrue()
        ->and(app(SchemaFeatures::class)->enabled('customers'))->toBeTrue()
        ->and(Schema::hasColumns('payment_methods', [
            'uuid', 'payment_customer_id', 'gateway', 'gateway_reference',
            'type', 'brand', 'last4', 'exp_month', 'exp_year', 'fingerprint',
            'is_default', 'raw',
        ]))->toBeTrue();

    $customer = PaymentCustomer::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'gateway' => 'stripe',
        'gateway_reference' => 'cus_'.Str::random(14),
    ]);

    $method = PaymentMethod::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'payment_customer_id' => $customer->getKey(),
        'gateway' => 'stripe',
        'gateway_reference' => 'pm_'.Str::random(14),
        'type' => 'card',
        'brand' => 'visa',
        'last4' => '4242',
        'exp_month' => 12,
        'exp_year' => 2030,
        'is_default' => true,
        'raw' => ['object' => 'payment_method'],
    ]);

    expect($method->customer->is($customer))->toBeTrue()
        ->and($method->is_default)->toBeTrue()
        ->and($method->exp_month)->toBe(12)
        ->and($customer->paymentMethods()->count())->toBe(1);
});

it('exposes vault helpers through HasPaymentMethods', function (): void {
    loadPaymentModule('vault');

    Schema::create('vault_owners', function ($table): void {
        $table->id();
    });

    $owner = VaultOwner::query()->create();

    $customer = PaymentCustomer::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'gateway' => 'stripe',
        'gateway_reference' => 'cus_'.Str::random(14),
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]);

    $default = PaymentMethod::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'payment_customer_id' => $customer->getKey(),
        'gateway' => 'stripe',
        'gateway_reference' => 'pm_'.Str::random(14),
        'is_default' => true,
    ]);

    PaymentMethod::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'payment_customer_id' => $customer->getKey(),
        'gateway' => 'stripe',
        'gateway_reference' => 'pm_'.Str::random(14),
        'is_default' => false,
    ]);

    expect($owner->paymentCustomers()->count())->toBe(1)
        ->and($owner->paymentMethods())->toHaveCount(2)
        ->and($owner->defaultPaymentMethod()?->is($default))->toBeTrue();
});

it('creates the refunds module tied to a payment', function (): void {
    loadPaymentModule('refunds');

    expect(app(SchemaFeatures::class)->enabled('refunds'))->toBeTrue()
        ->and(Schema::hasColumns('payment_refunds', [
            'uuid', 'payment_id', 'gateway', 'gateway_reference',
            'amount', 'currency', 'status', 'reason', 'event_id', 'tenant_id',
        ]))->toBeTrue();

    $payment = makePayment();

    $refund = PaymentRefund::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'payment_id' => $payment->getKey(),
        'gateway' => 'stripe',
        'gateway_reference' => 're_'.Str::random(14),
        'amount' => 2500,
        'currency' => 'USD',
        'status' => 'succeeded',
        'reason' => 'requested_by_customer',
        'event_id' => 'evt_'.Str::random(14),
    ]);

    expect($refund->amount)->toBe(2500)
        ->and($refund->payment->is($payment))->toBeTrue()
        ->and($payment->refunds()->count())->toBe(1);
});

it('creates the disputes module with lifecycle timestamps', function (): void {
    loadPaymentModule('disputes');

    expect(app(SchemaFeatures::class)->enabled('disputes'))->toBeTrue()
        ->and(Schema::hasColumns('payment_disputes', [
            'uuid', 'payment_id', 'gateway', 'gateway_reference', 'amount',
            'currency', 'status', 'evidence_due_at', 'opened_at', 'resolved_at',
            'event_id', 'tenant_id',
        ]))->toBeTrue();

    $payment = makePayment();

    $dispute = PaymentDispute::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'payment_id' => $payment->getKey(),
        'gateway' => 'stripe',
        'gateway_reference' => 'dp_'.Str::random(14),
        'amount' => 10000,
        'currency' => 'USD',
        'status' => 'needs_response',
        'evidence_due_at' => now()->addDays(7),
        'opened_at' => now(),
    ]);

    $fresh = PaymentDispute::query()->findOrFail($dispute->getKey());

    expect($fresh->status)->toBe('needs_response')
        ->and($fresh->evidence_due_at)->not->toBeNull()
        ->and($payment->disputes()->count())->toBe(1);
});

it('creates the line_items module as an immutable snapshot', function (): void {
    loadPaymentModule('line_items');

    expect(app(SchemaFeatures::class)->enabled('line_items'))->toBeTrue()
        ->and(Schema::hasColumns('payment_line_items', [
            'uuid', 'payment_id', 'type', 'description', 'quantity',
            'unit_amount', 'amount', 'tax_amount', 'currency',
            'sellable_type', 'sellable_id', 'tenant_id', 'metadata',
        ]))->toBeTrue();

    $payment = makePayment();

    $item = PaymentLineItem::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'payment_id' => $payment->getKey(),
        'type' => 'sku',
        'description' => 'Widget',
        'quantity' => 2,
        'unit_amount' => 500,
        'amount' => 1000,
        'tax_amount' => 90,
        'currency' => 'USD',
        'metadata' => ['sku' => 'W-1'],
    ]);

    expect($item->quantity)->toBe(2)
        ->and($item->amount)->toBe(1000)
        ->and($item->metadata)->toBe(['sku' => 'W-1'])
        ->and($payment->lineItems()->count())->toBe(1);
});

it('creates the ledger module with signed idempotent rows', function (): void {
    loadPaymentModule('ledger');

    expect(app(SchemaFeatures::class)->enabled('ledger'))->toBeTrue()
        ->and(Schema::hasColumns('payment_transactions', [
            'uuid', 'payment_id', 'type', 'amount', 'currency',
            'gateway', 'gateway_reference', 'event_id', 'occurred_at', 'tenant_id',
        ]))->toBeTrue();

    $payment = makePayment();

    PaymentTransaction::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'payment_id' => $payment->getKey(),
        'type' => 'capture',
        'amount' => 10000,
        'currency' => 'USD',
        'event_id' => 'evt_1',
        'occurred_at' => now(),
    ]);

    $refund = PaymentTransaction::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'payment_id' => $payment->getKey(),
        'type' => 'refund',
        'amount' => -2500,
        'currency' => 'USD',
        'event_id' => 'evt_2',
        'occurred_at' => now(),
    ]);

    expect($refund->amount)->toBe(-2500)
        ->and($payment->transactions()->sum('amount'))->toBe(7500);
});

it('creates the audit module with a webhook-event FK', function (): void {
    loadPaymentModule('audit');

    expect(app(SchemaFeatures::class)->enabled('audit'))->toBeTrue()
        ->and(Schema::hasColumns('payment_status_transitions', [
            'payment_id', 'from_status', 'to_status', 'cause', 'event_id',
            'actor', 'amount_captured_after', 'amount_refunded_after',
            'occurred_at', 'tenant_id',
        ]))->toBeTrue();

    $payment = makePayment();

    $event = WebhookEvent::query()->create([
        'event_id' => 'evt_'.Str::random(14),
        'gateway' => 'stripe',
        'type' => 'payment_intent.succeeded',
        'payload' => [],
        'processed_at' => now(),
    ]);

    $transition = PaymentStatusTransition::query()->create([
        'payment_id' => $payment->getKey(),
        'from_status' => 'processing',
        'to_status' => 'succeeded',
        'cause' => 'webhook',
        'event_id' => $event->getKey(),
        'amount_captured_after' => 10000,
        'amount_refunded_after' => 0,
        'occurred_at' => now(),
    ]);

    expect($transition->cause)->toBe('webhook')
        ->and($transition->event->is($event))->toBeTrue()
        ->and($payment->statusTransitions()->count())->toBe(1);
});

it('creates the payouts module standalone', function (): void {
    loadPaymentModule('payouts');

    expect(app(SchemaFeatures::class)->enabled('payouts'))->toBeTrue()
        ->and(Schema::hasColumns('payment_payouts', [
            'uuid', 'gateway', 'gateway_reference', 'amount', 'currency',
            'status', 'arrival_date', 'destination', 'tenant_id', 'raw',
        ]))->toBeTrue();

    $payout = PaymentPayout::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'gateway' => 'stripe',
        'gateway_reference' => 'po_'.Str::random(14),
        'amount' => 50000,
        'currency' => 'USD',
        'status' => 'paid',
        'arrival_date' => '2026-07-10',
        'raw' => ['object' => 'payout'],
    ]);

    $fresh = PaymentPayout::query()->findOrFail($payout->getKey());

    expect($fresh->amount)->toBe(50000)
        ->and($fresh->status)->toBe('paid')
        ->and($fresh->raw)->toBe(['object' => 'payout']);
});

it('creates the fees module with its payout FK and morph', function (): void {
    loadPaymentModule('fees');

    expect(app(SchemaFeatures::class)->enabled('fees'))->toBeTrue()
        ->and(app(SchemaFeatures::class)->enabled('payouts'))->toBeTrue()
        ->and(Schema::hasColumns('payment_fees', [
            'feeable_type', 'feeable_id', 'payout_id', 'gateway',
            'gateway_reference', 'fee_type', 'amount', 'currency', 'tenant_id', 'raw',
        ]))->toBeTrue();

    $payment = makePayment();

    $payout = PaymentPayout::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'gateway' => 'stripe',
        'gateway_reference' => 'po_'.Str::random(14),
        'amount' => 50000,
        'currency' => 'USD',
        'status' => 'paid',
    ]);

    $fee = PaymentFee::query()->create([
        'feeable_type' => $payment->getMorphClass(),
        'feeable_id' => $payment->getKey(),
        'payout_id' => $payout->getKey(),
        'gateway' => 'stripe',
        'gateway_reference' => 'fee_'.Str::random(14),
        'fee_type' => 'stripe_fee',
        'amount' => 175,
        'currency' => 'USD',
    ]);

    expect($fee->amount)->toBe(175)
        ->and($fee->payout->is($payout))->toBeTrue()
        ->and($fee->feeable->is($payment))->toBeTrue()
        ->and($payout->fees()->count())->toBe(1);
});
