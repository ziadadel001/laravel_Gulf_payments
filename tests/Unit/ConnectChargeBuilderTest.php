<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\ChargeModel;
use Gulf\Payments\PaymentManager;
use Gulf\Payments\PendingPaymentBuilder;

/**
 * v2.0.0 Wave 4 — the fluent charge-model builder verbs on PendingPaymentBuilder
 * produce the correct Data\ConnectContext (threaded into FlowContext.$connect).
 */
function connectBuilder(): PendingPaymentBuilder
{
    return new PendingPaymentBuilder(app(PaymentManager::class), 'pay_now', []);
}

it('has no connect context by default (the byte-identical no-connect path)', function (): void {
    expect(connectBuilder()->charge(Money::of('10.00', 'USD'))->connectContext())->toBeNull();
});

it('->directTo() builds a Direct ConnectContext carrying the application fee', function (): void {
    $connect = connectBuilder()
        ->charge(Money::of('100.00', 'USD'))
        ->directTo('acct_seller', Money::of('10.00', 'USD'))
        ->connectContext();

    expect($connect)->not->toBeNull()
        ->and($connect->model)->toBe(ChargeModel::Direct)
        ->and($connect->accountId)->toBe('acct_seller')
        ->and($connect->applicationFee?->minorUnits())->toBe(1000)
        ->and($connect->onBehalfOf)->toBeNull()
        ->and($connect->transferAmount)->toBeNull()
        ->and($connect->transferGroup)->toBeNull();
});

it('->onBehalfOf() builds a Destination ConnectContext with transfer amount + fee', function (): void {
    $connect = connectBuilder()
        ->charge(Money::of('100.00', 'USD'))
        ->onBehalfOf('acct_seller', Money::of('90.00', 'USD'), Money::of('10.00', 'USD'))
        ->connectContext();

    expect($connect->model)->toBe(ChargeModel::Destination)
        ->and($connect->accountId)->toBe('acct_seller')
        ->and($connect->onBehalfOf)->toBe('acct_seller')
        ->and($connect->transferAmount?->minorUnits())->toBe(9000)
        ->and($connect->applicationFee?->minorUnits())->toBe(1000);
});

it('->onBehalfOf() leaves the fee null when omitted', function (): void {
    $connect = connectBuilder()
        ->charge(Money::of('100.00', 'USD'))
        ->onBehalfOf('acct_x', Money::of('100.00', 'USD'))
        ->connectContext();

    expect($connect->model)->toBe(ChargeModel::Destination)
        ->and($connect->applicationFee)->toBeNull()
        ->and($connect->transferAmount?->minorUnits())->toBe(10000);
});

it('->transferGroup() alone builds a SeparateTransfer ConnectContext with an empty account', function (): void {
    $connect = connectBuilder()
        ->charge(Money::of('100.00', 'USD'))
        ->transferGroup('grp_9')
        ->connectContext();

    expect($connect->model)->toBe(ChargeModel::SeparateTransfer)
        ->and($connect->transferGroup)->toBe('grp_9')
        ->and($connect->accountId)->toBe('');
});

it('->transferGroup() composes onto a prior ->directTo() (keeps the model, stamps the group)', function (): void {
    $connect = connectBuilder()
        ->charge(Money::of('100.00', 'USD'))
        ->directTo('acct_seller', Money::of('10.00', 'USD'))
        ->transferGroup('grp_1')
        ->connectContext();

    expect($connect->model)->toBe(ChargeModel::Direct)
        ->and($connect->accountId)->toBe('acct_seller')
        ->and($connect->applicationFee?->minorUnits())->toBe(1000)
        ->and($connect->transferGroup)->toBe('grp_1');
});
