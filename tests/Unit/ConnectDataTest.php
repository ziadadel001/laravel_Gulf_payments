<?php

declare(strict_types=1);

use Gulf\Payments\Data\AccountLink;
use Gulf\Payments\Data\AccountLinkRequest;
use Gulf\Payments\Data\ConnectAccountQuery;
use Gulf\Payments\Data\ConnectAccountRequest;
use Gulf\Payments\Data\ConnectAccountUpdate;
use Gulf\Payments\Data\ConnectedAccount;
use Gulf\Payments\Enums\AccountLinkType;
use Gulf\Payments\Enums\AccountType;

/**
 * v2.0.0 Wave 3 — the connect DTOs + enums. Value objects, so their defaults +
 * shape are load-bearing (the driver + sync read them positionally).
 */
it('AccountType maps 1:1 onto the Stripe account-type vocabulary', function (): void {
    expect(AccountType::Express->value)->toBe('express')
        ->and(AccountType::Standard->value)->toBe('standard')
        ->and(AccountType::Custom->value)->toBe('custom')
        ->and(AccountType::tryFrom('express'))->toBe(AccountType::Express)
        ->and(AccountType::tryFrom('not_a_type'))->toBeNull();
});

it('AccountLinkType maps 1:1 onto the Stripe account-link vocabulary', function (): void {
    expect(AccountLinkType::AccountOnboarding->value)->toBe('account_onboarding')
        ->and(AccountLinkType::AccountUpdate->value)->toBe('account_update');
});

it('ConnectAccountRequest defaults to the marketplace-baseline capabilities and an empty owner/metadata', function (): void {
    $request = new ConnectAccountRequest(type: AccountType::Express);

    expect($request->type)->toBe(AccountType::Express)
        ->and($request->country)->toBeNull()
        ->and($request->email)->toBeNull()
        ->and($request->requestedCapabilities)->toBe(['card_payments', 'transfers'])
        ->and($request->owner)->toBeNull()
        ->and($request->metadata)->toBe([]);
});

it('ConnectAccountUpdate omits every field by default (null / empty)', function (): void {
    $update = new ConnectAccountUpdate;

    expect($update->email)->toBeNull()
        ->and($update->businessProfile)->toBe([])
        ->and($update->requestedCapabilities)->toBeNull()
        ->and($update->metadata)->toBe([]);
});

it('ConnectAccountQuery defaults to a limit of 20 and a null cursor', function (): void {
    $query = new ConnectAccountQuery;

    expect($query->limit)->toBe(20)
        ->and($query->startingAfter)->toBeNull();
});

it('AccountLinkRequest defaults to the onboarding flow', function (): void {
    $request = new AccountLinkRequest(
        accountReference: 'acct_1',
        refreshUrl: 'https://app.test/refresh',
        returnUrl: 'https://app.test/return',
    );

    expect($request->accountReference)->toBe('acct_1')
        ->and($request->type)->toBe(AccountLinkType::AccountOnboarding);
});

it('AccountLink carries the transient url + expiry + type (never persisted)', function (): void {
    $expires = new DateTimeImmutable('@1700000000');
    $link = new AccountLink(url: 'https://connect.test/x', expiresAt: $expires, type: AccountLinkType::AccountUpdate);

    expect($link->url)->toBe('https://connect.test/x')
        ->and($link->expiresAt)->toBe($expires)
        ->and($link->type)->toBe(AccountLinkType::AccountUpdate);
});

it('ConnectedAccount normalizes the Stripe account flags + requirements', function (): void {
    $account = new ConnectedAccount(
        reference: 'acct_9',
        type: AccountType::Custom,
        chargesEnabled: true,
        payoutsEnabled: false,
        detailsSubmitted: true,
        requirements: ['past_due' => ['external_account']],
        disabledReason: 'requirements.past_due',
        raw: ['id' => 'acct_9'],
    );

    expect($account->reference)->toBe('acct_9')
        ->and($account->type)->toBe(AccountType::Custom)
        ->and($account->chargesEnabled)->toBeTrue()
        ->and($account->payoutsEnabled)->toBeFalse()
        ->and($account->detailsSubmitted)->toBeTrue()
        ->and($account->requirements)->toBe(['past_due' => ['external_account']])
        ->and($account->disabledReason)->toBe('requirements.past_due');
});
