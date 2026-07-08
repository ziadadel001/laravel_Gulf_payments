<?php

declare(strict_types=1);

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\RefundCreated;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\DepositBalanceFlow;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentCustomer;
use Gulf\Payments\Models\PaymentLineItem;
use Gulf\Payments\Models\PaymentMethod;
use Gulf\Payments\Models\PaymentRefund;
use Gulf\Payments\Models\PaymentStatusTransition;
use Gulf\Payments\Models\PaymentTransaction;
use Gulf\Payments\PaymentManager;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Gulf\Payments\Tests\Support\ProgrammableDriver;
use Illuminate\Support\Facades\Schema;

/**
 * WAVE 2 write-site integration — SONNET items A (refund rows), B (line
 * items), C (vault/customer upsert), E (Tier-A ledger), F (audit timeline).
 *
 * Each optional write is exercised twice: with its module ON via
 * loadPaymentModule() (assert the row happens) and OFF, the Wave-1 default
 * (assert NO row and identical behavior to today — the module's table isn't
 * even created, so any query against it would fail loudly if one leaked).
 */
beforeEach(function (): void {
    $this->driver = new ProgrammableDriver;

    config()->set('payments.gateways.prog', ['driver' => ProgrammableDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'prog');
    config()->set('payments.flows.pay_now.strategy', 'payment_intent');
    config()->set('payments.flows.deposit_balance.gateway', 'prog');
    config()->set('payments.flows.deposit_balance.strategy', 'deposit_balance');

    $driver = $this->driver;
    Payments::extend('prog', fn () => $driver);

    $this->app->make(GatewayManager::class)
        ->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class)
        ->registerFlow(DepositBalanceFlow::name(), DepositBalanceFlow::class);
});

// --- Item A: PaymentManager::refund() -------------------------------------

it('item A: records a PaymentRefund row + dispatches RefundCreated when refunds is enabled', function (): void {
    loadPaymentModule('refunds');

    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_ref_a1',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('40.00', 'USD'),
        raw: ['prog' => true],
    ));

    $pending = Payments::flow('pay_now')->charge(Money::of('40.00', 'USD'))->idempotencyKey('ref-a1')->execute();
    $uuid = $pending->payment()->uuid();

    $this->driver->program('refund', new GatewayResponse(
        gatewayReference: 'pi_ref_a1',
        status: PaymentStatus::Refunded,
        amountRefunded: Money::of('40.00', 'USD'),
        raw: ['id' => 're_a1', 'status' => 'succeeded'],
    ));

    $fired = null;
    $this->app->make('events')->listen(RefundCreated::class, function ($e) use (&$fired): void {
        $fired = $e->refund;
    });

    $this->app->make(PaymentManager::class)->refund($uuid, Money::of('40.00', 'USD'), 'requested_by_customer');

    $row = PaymentRefund::query()->where('gateway_reference', 're_a1')->first();

    expect($row)->not->toBeNull()
        ->and($row->amount)->toBe(4000)
        ->and($row->currency)->toBe('USD')
        ->and($row->reason)->toBe('requested_by_customer')
        ->and($row->status)->toBe('succeeded')
        ->and($fired)->not->toBeNull()
        ->and($fired->is($row))->toBeTrue();

    // The aggregate stays the sole authority, untouched by the additive row.
    $payment = Payment::query()->where('uuid', $uuid)->first();
    expect($payment->amountRefunded()->minorUnits())->toBe(4000)
        ->and($payment->status())->toBe(PaymentStatus::Refunded);
});

it('item A: writes NO PaymentRefund row when refunds is off (byte-identical behavior)', function (): void {
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_ref_a2',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('40.00', 'USD'),
        raw: ['prog' => true],
    ));

    $pending = Payments::flow('pay_now')->charge(Money::of('40.00', 'USD'))->idempotencyKey('ref-a2')->execute();
    $uuid = $pending->payment()->uuid();

    $this->driver->program('refund', new GatewayResponse(
        gatewayReference: 'pi_ref_a2',
        status: PaymentStatus::Refunded,
        amountRefunded: Money::of('40.00', 'USD'),
        raw: ['id' => 're_a2', 'status' => 'succeeded'],
    ));

    $result = $this->app->make(PaymentManager::class)->refund($uuid, Money::of('40.00', 'USD'));

    expect($result->status())->toBe(PaymentStatus::Refunded)
        ->and(Schema::hasTable('payment_refunds'))->toBeFalse();

    $payment = Payment::query()->where('uuid', $uuid)->first();
    expect($payment->amountRefunded()->minorUnits())->toBe(4000);
});

// --- Item B: ->withLineItems() ---------------------------------------------

it('item B: inserts immutable PaymentLineItem rows when line_items is enabled', function (): void {
    loadPaymentModule('line_items');

    $pending = Payments::flow('pay_now')
        ->charge(Money::of('40.00', 'USD'))
        ->idempotencyKey('li-1')
        ->withLineItems([
            [
                'type' => 'sku',
                'description' => 'Widget',
                'quantity' => 2,
                'unit_amount' => Money::of('15.00', 'USD'),
                'amount' => Money::of('30.00', 'USD'),
            ],
            [
                'type' => 'sku',
                'description' => 'Gadget',
                'amount' => Money::of('10.00', 'USD'),
                'metadata' => ['sku' => 'G-1'],
            ],
        ])
        ->execute();

    $paymentId = $pending->payment()->id();

    $rows = PaymentLineItem::query()->where('payment_id', $paymentId)->orderBy('id')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->amount)->toBe(3000)
        ->and($rows[0]->unit_amount)->toBe(1500)
        ->and($rows[0]->quantity)->toBe(2)
        ->and($rows[1]->amount)->toBe(1000)
        ->and($rows[1]->quantity)->toBe(1)
        ->and($rows[1]->metadata)->toBe(['sku' => 'G-1']);
});

it('item B: writes no line-item rows when line_items is off', function (): void {
    $pending = Payments::flow('pay_now')
        ->charge(Money::of('40.00', 'USD'))
        ->idempotencyKey('li-2')
        ->withLineItems([['amount' => Money::of('40.00', 'USD')]])
        ->execute();

    expect($pending->status())->toBe(PaymentStatus::Succeeded)
        ->and(Schema::hasTable('payment_line_items'))->toBeFalse();
});

// --- Item C: vault / customer upsert ---------------------------------------

it('item C: upserts PaymentCustomer + PaymentMethod from the saved PM/customer refs when vault+customers are enabled', function (): void {
    loadPaymentModule('vault'); // pulls in the 'customers' dependency too.

    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_vault_1',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('30.00', 'USD'),
        raw: ['prog' => true, 'payment_method' => 'pm_vault_1'],
    ));

    Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->customer('cus_vault_1')
        ->idempotencyKey('dep-vault-1')
        ->execute();

    $customer = PaymentCustomer::query()->where('gateway_reference', 'cus_vault_1')->first();
    $method = PaymentMethod::query()->where('gateway_reference', 'pm_vault_1')->first();

    expect($customer)->not->toBeNull()
        ->and($customer->gateway)->toBe('prog')
        ->and($method)->not->toBeNull()
        ->and($method->payment_customer_id)->toBe($customer->getKey());

    // Idempotent: settling/replaying the same saved-PM path again must not
    // create a second row for the same (gateway, gateway_reference, tenant_id).
    Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->customer('cus_vault_1')
        ->idempotencyKey('dep-vault-1b')
        ->execute();

    expect(PaymentCustomer::query()->where('gateway_reference', 'cus_vault_1')->count())->toBe(1)
        ->and(PaymentMethod::query()->where('gateway_reference', 'pm_vault_1')->count())->toBe(1);
});

it('item C: writes no vault/customer rows when both modules are off', function (): void {
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_vault_2',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('30.00', 'USD'),
        raw: ['prog' => true, 'payment_method' => 'pm_vault_2'],
    ));

    Payments::flow('deposit_balance')
        ->deposit(Money::of('30.00', 'USD'))
        ->balance(Money::of('70.00', 'USD'))
        ->customer('cus_vault_2')
        ->idempotencyKey('dep-vault-2')
        ->execute();

    expect(Schema::hasTable('payment_customers'))->toBeFalse()
        ->and(Schema::hasTable('payment_methods'))->toBeFalse();

    // Saved-PM behavior itself is unaffected either way.
    $row = Payment::query()->where('idempotency_key', 'dep-vault-2')->first();
    expect($row->savedPaymentMethod())->toBe('pm_vault_2');
});

// --- Item E: Tier-A ledger ---------------------------------------------------

it('item E: appends signed Tier-A ledger rows (capture then refund) when ledger is enabled', function (): void {
    loadPaymentModule('ledger');

    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_ledger_1',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('40.00', 'USD'),
        raw: ['prog' => true],
    ));

    $pending = Payments::flow('pay_now')->charge(Money::of('40.00', 'USD'))->idempotencyKey('ledger-1')->execute();
    $paymentId = $pending->payment()->id();
    $uuid = $pending->payment()->uuid();

    $captureRow = PaymentTransaction::query()->where('payment_id', $paymentId)->where('type', 'capture')->first();

    expect($captureRow)->not->toBeNull()
        ->and($captureRow->amount)->toBe(4000);

    $this->driver->program('refund', new GatewayResponse(
        gatewayReference: 'pi_ledger_1',
        status: PaymentStatus::Refunded,
        amountRefunded: Money::of('15.00', 'USD'),
        raw: ['id' => 're_ledger_1'],
    ));

    $this->app->make(PaymentManager::class)->refund($uuid, Money::of('15.00', 'USD'));

    $refundRow = PaymentTransaction::query()->where('payment_id', $paymentId)->where('type', 'refund')->first();

    expect($refundRow)->not->toBeNull()
        ->and($refundRow->amount)->toBe(-1500);

    // NEVER read back for aggregates: the payments row remains the authority.
    $payment = Payment::query()->where('uuid', $uuid)->first();
    expect($payment->amountRefunded()->minorUnits())->toBe(1500);
});

it('item E: appends no ledger rows when the ledger module is off', function (): void {
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_ledger_2',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('40.00', 'USD'),
        raw: ['prog' => true],
    ));

    Payments::flow('pay_now')->charge(Money::of('40.00', 'USD'))->idempotencyKey('ledger-2')->execute();

    expect(Schema::hasTable('payment_transactions'))->toBeFalse();
});

// --- Item F: status-transition audit timeline -------------------------------

it('item F: writes PaymentStatusTransition rows with cause=initiation then cause=manual when audit is enabled', function (): void {
    loadPaymentModule('audit');

    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_audit_1',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('40.00', 'USD'),
        raw: ['prog' => true],
    ));

    $pending = Payments::flow('pay_now')->charge(Money::of('40.00', 'USD'))->idempotencyKey('audit-1')->execute();
    $paymentId = $pending->payment()->id();
    $uuid = $pending->payment()->uuid();

    $this->driver->program('refund', new GatewayResponse(
        gatewayReference: 'pi_audit_1',
        status: PaymentStatus::Refunded,
        amountRefunded: Money::of('10.00', 'USD'),
        raw: ['id' => 're_audit_1'],
    ));

    $this->app->make(PaymentManager::class)->refund($uuid, Money::of('10.00', 'USD'));

    $rows = PaymentStatusTransition::query()->where('payment_id', $paymentId)->orderBy('id')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->from_status)->toBe('created')
        ->and($rows[0]->to_status)->toBe('succeeded')
        ->and($rows[0]->cause)->toBe('initiation')
        ->and($rows[0]->amount_captured_after)->toBe(4000)
        // A 10.00 refund out of a 40.00 capture is a PARTIAL refund — the
        // ledger, not the incoming status alone, decides the resolved target.
        ->and($rows[1]->to_status)->toBe('partially_refunded')
        ->and($rows[1]->cause)->toBe('manual')
        ->and($rows[1]->amount_refunded_after)->toBe(1000);
});

it('item F: writes no audit row when the audit module is off', function (): void {
    $this->driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_audit_2',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('40.00', 'USD'),
        raw: ['prog' => true],
    ));

    Payments::flow('pay_now')->charge(Money::of('40.00', 'USD'))->idempotencyKey('audit-2')->execute();

    expect(Schema::hasTable('payment_status_transitions'))->toBeFalse();
});
