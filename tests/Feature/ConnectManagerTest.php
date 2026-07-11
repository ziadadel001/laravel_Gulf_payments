<?php

declare(strict_types=1);

use Gulf\Payments\ConnectManager;
use Gulf\Payments\Data\ConnectAccountQuery;
use Gulf\Payments\Data\ConnectAccountRequest;
use Gulf\Payments\Data\ConnectAccountUpdate;
use Gulf\Payments\Data\ConnectedAccount;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Enums\AccountLinkType;
use Gulf\Payments\Enums\AccountType;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Events\ConnectedAccountCreated;
use Gulf\Payments\Events\ConnectedAccountUpdated;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\PaymentConnectedAccount;
use Gulf\Payments\Tests\Support\ConnectManagementDriver;
use Gulf\Payments\Tests\Support\ConnectOwner;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Illuminate\Support\Facades\Schema;

/**
 * v2.0.0 Wave 3 — Payments::connect() (the ConnectManager API path). Exercised
 * against the network-free ConnectManagementDriver registered as the default
 * gateway. WRITES route through the sole-writer ConnectedAccountSync.
 */
beforeEach(function (): void {
    $this->driver = new ConnectManagementDriver;

    config()->set('payments.gateways.connectery', ['driver' => ConnectManagementDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'connectery');

    $driver = $this->driver;
    Payments::extend('connectery', fn () => $driver);

    Schema::create('connect_owners', function ($table): void {
        $table->id();
    });
});

it('createAccount projects the driver envelope into a ConnectedAccount and persists the mirror (owner-morphed)', function (): void {
    loadPaymentModule('connected_accounts');

    $created = null;
    $this->app->make('events')->listen(ConnectedAccountCreated::class, function ($e) use (&$created): void {
        $created = $e->account;
    });

    $owner = ConnectOwner::query()->create();

    $account = Payments::connect()->createAccount(new ConnectAccountRequest(
        type: AccountType::Express,
        country: 'US',
        email: 'seller@example.test',
        owner: $owner,
    ));

    expect($account)->toBeInstanceOf(ConnectedAccount::class)
        ->and($account->type)->toBe(AccountType::Express)
        ->and($account->reference)->toStartWith('acct_');

    $row = PaymentConnectedAccount::query()->where('gateway_reference', $account->reference)->first();

    expect($row)->not->toBeNull()
        ->and($row->owner_type)->toBe($owner->getMorphClass())
        ->and((string) $row->owner_id)->toBe((string) $owner->getKey())
        ->and($created)->not->toBeNull()
        ->and($created->is($row))->toBeTrue();
});

it('retrieveAccount is a pure gateway read (no local upsert)', function (): void {
    loadPaymentModule('connected_accounts');

    $account = Payments::connect()->retrieveAccount('acct_read_only');

    expect($account->reference)->toBe('acct_read_only')
        ->and($this->driver->callCount('retrieveAccount'))->toBe(1)
        ->and(PaymentConnectedAccount::query()->count())->toBe(0);
});

it('updateAccount re-syncs the local mirror through the sole writer', function (): void {
    loadPaymentModule('connected_accounts');

    // Seed a row via createAccount first.
    $created = Payments::connect()->createAccount(new ConnectAccountRequest(type: AccountType::Express, email: 'x@example.test'));

    $updated = null;
    $this->app->make('events')->listen(ConnectedAccountUpdated::class, function ($e) use (&$updated): void {
        $updated = $e->account;
    });

    $this->driver->program('updateAccount', new GatewayResponse(
        gatewayReference: $created->reference,
        raw: ['id' => $created->reference, 'object' => 'account', 'type' => 'express', 'metadata' => ['tier' => 'gold']],
    ));

    $account = Payments::connect()->updateAccount($created->reference, new ConnectAccountUpdate(metadata: ['tier' => 'gold']));

    expect($account->reference)->toBe($created->reference)
        ->and($updated)->not->toBeNull();

    $row = PaymentConnectedAccount::query()->where('gateway_reference', $created->reference)->first();
    expect($row->metadata)->toBe(['tier' => 'gold']);
});

it('deleteAccount reports the gateway deletion and marks the local mirror deauthorized', function (): void {
    loadPaymentModule('connected_accounts');

    $created = Payments::connect()->createAccount(new ConnectAccountRequest(type: AccountType::Express, email: 'gone@example.test'));

    $deleted = Payments::connect()->deleteAccount($created->reference);

    expect($deleted)->toBeTrue();

    $row = PaymentConnectedAccount::query()->where('gateway_reference', $created->reference)->first();
    expect($row->deauthorized_at)->not->toBeNull()
        ->and($row->isDeauthorized())->toBeTrue();
});

it('rejectAccount validates the reason at the manager layer BEFORE calling the gateway (Fable change 3)', function (): void {
    loadPaymentModule('connected_accounts');

    expect(fn () => Payments::connect()->rejectAccount('acct_x', 'not_a_reason'))
        ->toThrow(InvalidArgumentException::class);

    // The invalid reason short-circuits — the gateway was never called.
    expect($this->driver->callCount('rejectAccount'))->toBe(0);
});

it('rejectAccount accepts each Stripe-allowed reason', function (string $reason): void {
    loadPaymentModule('connected_accounts');

    $created = Payments::connect()->createAccount(new ConnectAccountRequest(type: AccountType::Express, email: $reason.'@example.test'));

    $account = Payments::connect()->rejectAccount($created->reference, $reason);

    expect($account->reference)->toBe($created->reference)
        ->and($this->driver->callCount('rejectAccount'))->toBe(1);
})->with(['fraud', 'terms_of_service', 'other']);

it('listAccounts is LOCAL-FIRST when the module is on (zero gateway calls)', function (): void {
    loadPaymentModule('connected_accounts');

    Payments::connect()->createAccount(new ConnectAccountRequest(type: AccountType::Express, email: 'a@example.test'));
    Payments::connect()->createAccount(new ConnectAccountRequest(type: AccountType::Standard, email: 'b@example.test'));

    $list = Payments::connect()->listAccounts(new ConnectAccountQuery);

    expect($list)->toHaveCount(2)
        ->and($list->first())->toBeInstanceOf(PaymentConnectedAccount::class)
        ->and($this->driver->callCount('listAccounts'))->toBe(0);
});

it('listAccounts falls back to the gateway (projected DTOs) when the module is off', function (): void {
    $this->driver->program('listAccounts', new GatewayResponse(raw: [
        'data' => [
            ['id' => 'acct_remote_1', 'object' => 'account', 'type' => 'express', 'charges_enabled' => true, 'payouts_enabled' => true],
        ],
        'has_more' => false,
    ]));

    $list = Payments::connect()->listAccounts(new ConnectAccountQuery);

    expect($list)->toHaveCount(1)
        ->and($list->first())->toBeInstanceOf(ConnectedAccount::class)
        ->and($list->first()->reference)->toBe('acct_remote_1')
        ->and($this->driver->callCount('listAccounts'))->toBe(1);
});

it('onboardingLink + loginLink return a transient AccountLink and NEVER persist a row', function (): void {
    loadPaymentModule('connected_accounts');

    $onboarding = Payments::connect()->onboardingLink('acct_link', 'https://app.test/refresh', 'https://app.test/return');
    $login = Payments::connect()->loginLink('acct_link');

    expect($onboarding->url)->toContain('acct_link')
        ->and($onboarding->type)->toBe(AccountLinkType::AccountOnboarding)
        ->and($login->url)->toContain('acct_link')
        ->and($login->expiresAt)->toBeNull()
        ->and(PaymentConnectedAccount::query()->count())->toBe(0);
});

it('syncAccount force-retrieves and upserts the local mirror', function (): void {
    loadPaymentModule('connected_accounts');

    $this->driver->program('retrieveAccount', new GatewayResponse(
        gatewayReference: 'acct_sync',
        raw: ['id' => 'acct_sync', 'object' => 'account', 'type' => 'custom', 'charges_enabled' => true, 'payouts_enabled' => true],
    ));

    $account = Payments::connect()->syncAccount('acct_sync');

    expect($account->reference)->toBe('acct_sync')
        ->and($account->type)->toBe(AccountType::Custom);

    $row = PaymentConnectedAccount::query()->where('gateway_reference', 'acct_sync')->first();
    expect($row)->not->toBeNull()
        ->and((bool) $row->charges_enabled)->toBeTrue();
});

it('throws UnsupportedCapability when the default driver disclaims ConnectedAccounts', function (): void {
    $this->driver->markUnsupported(Capability::ConnectedAccounts);

    expect(fn () => Payments::connect()->createAccount(new ConnectAccountRequest(type: AccountType::Express)))
        ->toThrow(UnsupportedCapability::class);
});

it('resolves Payments::connect() to a fresh ConnectManager', function (): void {
    expect(Payments::connect())->toBeInstanceOf(ConnectManager::class);

    // GatewayManager is the same singleton the manager wires through.
    expect($this->app->make(GatewayManager::class))->toBeInstanceOf(GatewayManager::class);
});
