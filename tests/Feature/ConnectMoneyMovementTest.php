<?php

declare(strict_types=1);

use Gulf\Payments\Data\ApplicationFeeRefund;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\Payout;
use Gulf\Payments\Data\PayoutQuery;
use Gulf\Payments\Data\Transfer;
use Gulf\Payments\Data\TransferQuery;
use Gulf\Payments\Data\TransferRequest;
use Gulf\Payments\Events\ApplicationFeeRefunded;
use Gulf\Payments\Events\PayoutReceived;
use Gulf\Payments\Events\TransferCreated;
use Gulf\Payments\Events\TransferReversed;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentFee;
use Gulf\Payments\Models\PaymentPayout;
use Gulf\Payments\Models\PaymentTransfer;
use Gulf\Payments\Testing\FakeGatewayDriver;
use Gulf\Payments\Tests\Support\ConnectManagementDriver;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

/**
 * v2.0.0 Wave 5 — Payments::connect() money-movement ops (the ConnectManager API
 * path) against the network-free FakeGatewayDriver. WRITES route through the sole
 * writers TransferSync (payment_transfers) / PayoutSync (payment_payouts +
 * payment_fees.refunded_amount); returns Data DTOs / Collections only.
 */
beforeEach(function (): void {
    $this->fake = new FakeGatewayDriver;

    config()->set('payments.gateways.faker', ['driver' => FakeGatewayDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'faker');

    $fake = $this->fake;
    Payments::extend('faker', fn () => $fake);
});

// --- transfers ---------------------------------------------------------------

it('transfer() creates + persists the row (source_transaction + transfer_group + payment_id back-ref) and fires TransferCreated', function (): void {
    loadPaymentModule('transfers');

    // Seed the platform payment the source_transaction (ch_) maps to.
    $payment = Payment::factory()->create(['gateway' => 'faker', 'gateway_reference' => 'ch_src']);

    $created = null;
    $this->app->make('events')->listen(TransferCreated::class, function ($e) use (&$created): void {
        $created = $e->transfer;
    });

    $transfer = Payments::connect()->transfer(new TransferRequest(
        amount: Money::of('40.00', 'USD'),
        currency: 'USD',
        destinationAccount: 'acct_seller',
        sourceTransaction: 'ch_src',
        transferGroup: 'grp_1',
    ));

    expect($transfer)->toBeInstanceOf(Transfer::class)
        ->and($transfer->reference)->toStartWith('tr_')
        ->and($transfer->destinationAccount)->toBe('acct_seller')
        ->and($transfer->amount->minorUnits())->toBe(4000)
        ->and($transfer->transferGroup)->toBe('grp_1')
        ->and($transfer->sourceTransaction)->toBe('ch_src');

    $row = PaymentTransfer::query()->where('gateway_reference', $transfer->reference)->first();

    expect($row)->not->toBeNull()
        ->and($row->connected_account_id)->toBe('acct_seller')
        ->and($row->transfer_group)->toBe('grp_1')
        ->and($row->source_transaction)->toBe('ch_src')
        ->and($row->amount)->toBe(4000)
        ->and((int) $row->payment_id)->toBe((int) $payment->id)
        ->and($created)->not->toBeNull()
        ->and($created->is($row))->toBeTrue();
});

it('reverseTransfer accumulates amount_reversed (partial then full) and fires TransferReversed with the per-transition DELTA', function (): void {
    loadPaymentModule('transfers');

    $transfer = Payments::connect()->transfer(new TransferRequest(
        amount: Money::of('100.00', 'USD'),
        currency: 'USD',
        destinationAccount: 'acct_seller',
    ));
    $tr = $transfer->reference;

    $deltas = [];
    $this->app->make('events')->listen(TransferReversed::class, function ($e) use (&$deltas): void {
        $deltas[] = $e->reversedAmount->minorUnits();
    });

    $r1 = Payments::connect()->reverseTransfer($tr, Money::of('30.00', 'USD'));
    expect($r1->amountReversed->minorUnits())->toBe(3000);

    $r2 = Payments::connect()->reverseTransfer($tr); // full remaining
    expect($r2->amountReversed->minorUnits())->toBe(10000);

    $row = PaymentTransfer::query()->where('gateway_reference', $tr)->first();

    expect($row->amount_reversed)->toBe(10000)
        ->and($row->status)->toBe('reversed')
        ->and($deltas)->toBe([3000, 7000]); // the increments, not the cumulative totals
});

it('retrieveTransfer is a pure gateway read and listTransfers is LOCAL-FIRST (filters by destination)', function (): void {
    loadPaymentModule('transfers');

    Payments::connect()->transfer(new TransferRequest(amount: Money::of('10.00', 'USD'), currency: 'USD', destinationAccount: 'acct_a', transferGroup: 'g1'));
    Payments::connect()->transfer(new TransferRequest(amount: Money::of('20.00', 'USD'), currency: 'USD', destinationAccount: 'acct_b', transferGroup: 'g2'));

    $all = Payments::connect()->listTransfers(new TransferQuery);
    expect($all)->toHaveCount(2)
        ->and($all->first())->toBeInstanceOf(PaymentTransfer::class);

    $filtered = Payments::connect()->listTransfers(new TransferQuery(destinationAccount: 'acct_a'));
    expect($filtered)->toHaveCount(1)
        ->and($filtered->first()->connected_account_id)->toBe('acct_a');

    $one = Payments::connect()->retrieveTransfer($all->first()->gateway_reference);
    expect($one)->toBeInstanceOf(Transfer::class);
});

// --- connected payouts -------------------------------------------------------

it('createPayout persists an acct-scoped row + fires PayoutReceived; list/retrieve are acct-scoped', function (): void {
    loadPaymentModule('payouts');

    $received = null;
    $this->app->make('events')->listen(PayoutReceived::class, function ($e) use (&$received): void {
        $received = $e->payout;
    });

    $payout = Payments::connect()->createPayout('acct_seller', Money::of('90.00', 'USD'));

    expect($payout)->toBeInstanceOf(Payout::class)
        ->and($payout->connectedAccountId)->toBe('acct_seller')
        ->and($payout->reference)->toStartWith('po_');

    $row = PaymentPayout::query()->where('gateway_reference', $payout->reference)->first();

    expect($row)->not->toBeNull()
        ->and($row->connected_account_id)->toBe('acct_seller')
        ->and($row->amount)->toBe(9000)
        ->and($received)->not->toBeNull();

    Payments::connect()->listPayouts('acct_seller', new PayoutQuery);
    expect($this->fake->lastPayoutAccount)->toBe('acct_seller');

    $one = Payments::connect()->retrievePayout('acct_seller', 'po_x');
    expect($one->connectedAccountId)->toBe('acct_seller')
        ->and($this->fake->lastPayoutAccount)->toBe('acct_seller');
});

// --- application-fee refund (Edge 2 single owner) ----------------------------

it('refundApplicationFee writes payment_fees.refunded_amount + fires ApplicationFeeRefunded (Edge 2 owns both)', function (): void {
    loadPaymentModule('fees'); // pulls payouts dependency + the refunded_amount ALTER

    $event = null;
    $this->app->make('events')->listen(ApplicationFeeRefunded::class, function ($e) use (&$event): void {
        $event = $e;
    });

    $refund = Payments::connect()->refundApplicationFee('fee_1', Money::of('10.00', 'USD'));

    expect($refund)->toBeInstanceOf(ApplicationFeeRefund::class)
        ->and($refund->reference)->toStartWith('fr_')
        ->and($refund->applicationFee)->toBe('fee_1')
        ->and($refund->amount->minorUnits())->toBe(1000);

    $fee = PaymentFee::query()->where('gateway_reference', 'fee_1')->where('fee_type', 'application_fee')->first();

    expect($fee)->not->toBeNull()
        ->and((int) $fee->refunded_amount)->toBe(1000)
        ->and($event)->not->toBeNull()
        ->and($event->applicationFeeReference)->toBe('fee_1')
        ->and($event->refundReference)->toBe($refund->reference)
        ->and($event->amount->minorUnits())->toBe(1000);
});

it('refundApplicationFee accumulates refunded_amount across two partial refunds (capped at the fee amount)', function (): void {
    loadPaymentModule('fees');

    Payments::connect()->refundApplicationFee('fee_2', Money::of('6.00', 'USD'));
    Payments::connect()->refundApplicationFee('fee_2', Money::of('6.00', 'USD'));

    $fee = PaymentFee::query()->where('gateway_reference', 'fee_2')->first();

    // First refund defaults the fee face value to 600; the second is capped there.
    expect((int) $fee->refunded_amount)->toBe(600)
        ->and((int) $fee->amount)->toBe(600);
});

// --- capability gating -------------------------------------------------------

it('transfer / payout / appfee ops throw UnsupportedCapability when the driver lacks the side-interface', function (): void {
    $driver = new ConnectManagementDriver; // implements SupportsConnectedAccounts only
    config()->set('payments.gateways.connectery', ['driver' => ConnectManagementDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'connectery');
    Payments::extend('connectery', fn () => $driver);

    expect(fn () => Payments::connect()->transfer(new TransferRequest(amount: Money::of('1.00', 'USD'), currency: 'USD', destinationAccount: 'acct_x')))
        ->toThrow(UnsupportedCapability::class);
    expect(fn () => Payments::connect()->createPayout('acct_x', Money::of('1.00', 'USD')))
        ->toThrow(UnsupportedCapability::class);
    expect(fn () => Payments::connect()->refundApplicationFee('fee_x'))
        ->toThrow(UnsupportedCapability::class);
});

// --- R-PAYOUT-GUARD: empty acct ref is a money-safety BLOCKER ----------------

it('createPayout / listPayouts / retrievePayout REJECT an empty (or whitespace) acct ref instead of running on the platform balance', function (): void {
    loadPaymentModule('payouts');

    // An empty acct ref would fall through StripeGateway::requestOptions (header
    // only when acct !== '') and silently create a PLATFORM payout — real money to
    // the wrong bank account. The manager boundary rejects it for every driver.
    expect(fn () => Payments::connect()->createPayout('', Money::of('1.00', 'USD')))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => Payments::connect()->createPayout('   ', Money::of('1.00', 'USD')))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => Payments::connect()->listPayouts('', new PayoutQuery))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => Payments::connect()->retrievePayout('', 'po_x'))
        ->toThrow(InvalidArgumentException::class);

    // Nothing was created on any balance.
    expect(PaymentPayout::query()->count())->toBe(0)
        ->and($this->fake->lastPayoutAccount)->toBeNull();
});

it('transfer REJECTS an empty destinationAccount', function (): void {
    loadPaymentModule('transfers');

    expect(fn () => Payments::connect()->transfer(new TransferRequest(
        amount: Money::of('1.00', 'USD'),
        currency: 'USD',
        destinationAccount: '',
    )))->toThrow(InvalidArgumentException::class);

    expect(PaymentTransfer::query()->count())->toBe(0);
});
