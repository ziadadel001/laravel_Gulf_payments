<?php

declare(strict_types=1);

use Gulf\Payments\Data\ConnectContext;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\ChargeModel;

/**
 * v2.0.0 Wave 4 — the ConnectContext DTO + ChargeModel enum (the per-charge Connect
 * input threaded via FlowContext.$connect).
 */
it('ChargeModel backs the three connect charge models', function (): void {
    expect(ChargeModel::Direct->value)->toBe('direct')
        ->and(ChargeModel::Destination->value)->toBe('destination')
        ->and(ChargeModel::SeparateTransfer->value)->toBe('separate_transfer')
        ->and(ChargeModel::from('direct'))->toBe(ChargeModel::Direct)
        ->and(ChargeModel::cases())->toHaveCount(3);
});

it('holds a direct-charge shape (account + fee only)', function (): void {
    $ctx = new ConnectContext(
        accountId: 'acct_1',
        model: ChargeModel::Direct,
        applicationFee: Money::of('10.00', 'USD'),
    );

    expect($ctx->accountId)->toBe('acct_1')
        ->and($ctx->model)->toBe(ChargeModel::Direct)
        ->and($ctx->applicationFee?->minorUnits())->toBe(1000)
        ->and($ctx->onBehalfOf)->toBeNull()
        ->and($ctx->transferAmount)->toBeNull()
        ->and($ctx->transferGroup)->toBeNull();
});

it('holds a destination-charge shape (transfer amount + on_behalf_of + fee)', function (): void {
    $ctx = new ConnectContext(
        accountId: 'acct_2',
        model: ChargeModel::Destination,
        applicationFee: Money::of('5.00', 'USD'),
        onBehalfOf: 'acct_2',
        transferAmount: Money::of('90.00', 'USD'),
    );

    expect($ctx->model)->toBe(ChargeModel::Destination)
        ->and($ctx->onBehalfOf)->toBe('acct_2')
        ->and($ctx->transferAmount?->minorUnits())->toBe(9000)
        ->and($ctx->applicationFee?->minorUnits())->toBe(500);
});

it('holds a separate-transfer tag shape', function (): void {
    $ctx = new ConnectContext(
        accountId: '',
        model: ChargeModel::SeparateTransfer,
        transferGroup: 'grp_1',
    );

    expect($ctx->model)->toBe(ChargeModel::SeparateTransfer)
        ->and($ctx->transferGroup)->toBe('grp_1')
        ->and($ctx->accountId)->toBe('')
        ->and($ctx->applicationFee)->toBeNull();
});

it('is an immutable readonly value object', function (): void {
    $ctx = new ConnectContext(accountId: 'acct_3', model: ChargeModel::Direct);

    expect(fn () => $ctx->accountId = 'x')->toThrow(Error::class);
});
