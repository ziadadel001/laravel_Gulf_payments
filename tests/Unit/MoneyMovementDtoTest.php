<?php

declare(strict_types=1);

use Gulf\Payments\Data\ApplicationFeeQuery;
use Gulf\Payments\Data\ApplicationFeeRefund;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\Payout;
use Gulf\Payments\Data\PayoutQuery;
use Gulf\Payments\Data\Transfer;
use Gulf\Payments\Data\TransferQuery;
use Gulf\Payments\Data\TransferRequest;

/**
 * v2.0.0 Wave 5 — the money-movement DTOs (final readonly value objects). Pure
 * construction + accessor coverage: no gateway, no persistence.
 */
it('TransferRequest carries the transfer inputs (amount/currency/destination + optional source_transaction/group)', function (): void {
    $request = new TransferRequest(
        amount: Money::of('25.00', 'USD'),
        currency: 'USD',
        destinationAccount: 'acct_seller',
        sourceTransaction: 'ch_src',
        transferGroup: 'grp_1',
        metadata: ['order' => '9'],
    );

    expect($request->amount->minorUnits())->toBe(2500)
        ->and($request->currency)->toBe('USD')
        ->and($request->destinationAccount)->toBe('acct_seller')
        ->and($request->sourceTransaction)->toBe('ch_src')
        ->and($request->transferGroup)->toBe('grp_1')
        ->and($request->metadata)->toBe(['order' => '9']);
});

it('TransferRequest defaults the optional fields to null / empty', function (): void {
    $request = new TransferRequest(
        amount: Money::of('5.00', 'USD'),
        currency: 'USD',
        destinationAccount: 'acct_x',
    );

    expect($request->sourceTransaction)->toBeNull()
        ->and($request->transferGroup)->toBeNull()
        ->and($request->metadata)->toBe([]);
});

it('Transfer records the reference, amount, running reversal total, and grouping', function (): void {
    $transfer = new Transfer(
        reference: 'tr_1',
        amount: Money::of('40.00', 'USD'),
        amountReversed: Money::of('10.00', 'USD'),
        destinationAccount: 'acct_seller',
        transferGroup: 'grp_2',
        sourceTransaction: 'ch_2',
        status: 'partially_reversed',
        raw: ['id' => 'tr_1'],
    );

    expect($transfer->reference)->toBe('tr_1')
        ->and($transfer->amount->minorUnits())->toBe(4000)
        ->and($transfer->amountReversed->minorUnits())->toBe(1000)
        ->and($transfer->destinationAccount)->toBe('acct_seller')
        ->and($transfer->transferGroup)->toBe('grp_2')
        ->and($transfer->sourceTransaction)->toBe('ch_2')
        ->and($transfer->status)->toBe('partially_reversed')
        ->and($transfer->raw)->toBe(['id' => 'tr_1']);
});

it('TransferQuery + PayoutQuery + ApplicationFeeQuery default the paging cursor', function (): void {
    expect((new TransferQuery)->limit)->toBe(20)
        ->and((new TransferQuery)->startingAfter)->toBeNull()
        ->and((new TransferQuery(destinationAccount: 'acct_a', transferGroup: 'g'))->destinationAccount)->toBe('acct_a')
        ->and((new PayoutQuery(limit: 5))->limit)->toBe(5)
        ->and((new ApplicationFeeQuery(charge: 'ch_9'))->charge)->toBe('ch_9');
});

it('Payout records the reference, amount, status, and connected account', function (): void {
    $payout = new Payout(
        reference: 'po_1',
        amount: Money::of('90.00', 'USD'),
        status: 'paid',
        connectedAccountId: 'acct_seller',
        raw: ['id' => 'po_1'],
    );

    expect($payout->reference)->toBe('po_1')
        ->and($payout->amount->minorUnits())->toBe(9000)
        ->and($payout->status)->toBe('paid')
        ->and($payout->connectedAccountId)->toBe('acct_seller');
});

it('ApplicationFeeRefund records the fr_, its parent fee_, and the clawed-back amount', function (): void {
    $refund = new ApplicationFeeRefund(
        reference: 'fr_1',
        applicationFee: 'fee_1',
        amount: Money::of('10.00', 'USD'),
        raw: ['id' => 'fr_1'],
    );

    expect($refund->reference)->toBe('fr_1')
        ->and($refund->applicationFee)->toBe('fee_1')
        ->and($refund->amount->minorUnits())->toBe(1000);
});
