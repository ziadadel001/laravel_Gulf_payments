<?php

declare(strict_types=1);

use Gulf\Payments\Data\AccountLinkRequest;
use Gulf\Payments\Data\ConnectAccountQuery;
use Gulf\Payments\Data\ConnectAccountRequest;
use Gulf\Payments\Data\ConnectAccountUpdate;
use Gulf\Payments\Enums\AccountLinkType;
use Gulf\Payments\Enums\AccountType;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\Stripe\StripeConfig;
use Gulf\Payments\Gateways\Stripe\StripeErrorMapper;
use Gulf\Payments\Gateways\Stripe\StripeGateway;
use Gulf\Payments\Gateways\Stripe\StripeStatusMapper;
use Stripe\Account as StripeAccount;
use Stripe\AccountLink as StripeAccountLink;
use Stripe\LoginLink as StripeLoginLink;
use Stripe\StripeClient;

/*
 * v2.0.0 Wave 3 — StripeGateway's connected-account surface
 * (Contracts\SupportsConnectedAccounts). Network-free: the StripeClient is an
 * anonymous subclass whose __get returns recording `accounts` / `accountLinks`
 * service doubles. PLATFORM-KEY — account ops carry NO Stripe-Account header.
 */

const CONNECT_SECRET = 'whsec_connect_unit_secret_00000000';

function accountsServiceDouble(): object
{
    return new class
    {
        /** @var array<string, mixed>|null */
        public ?array $lastCreate = null;

        /** @var array<string, mixed>|null */
        public ?array $lastUpdate = null;

        /** @var array<string, mixed>|null */
        public ?array $lastReject = null;

        /** @var array<string, mixed>|null */
        public ?array $lastAll = null;

        public function create(array $params, array $opts = []): StripeAccount
        {
            $this->lastCreate = ['params' => $params, 'opts' => $opts];

            return StripeAccount::constructFrom([
                'id' => 'acct_created_1', 'object' => 'account', 'type' => $params['type'] ?? 'express',
                'charges_enabled' => false, 'payouts_enabled' => false, 'details_submitted' => false,
            ]);
        }

        public function retrieve(string $id, array $params = [], array $opts = []): StripeAccount
        {
            return StripeAccount::constructFrom(['id' => $id, 'object' => 'account', 'type' => 'custom']);
        }

        public function update(string $id, array $params = [], array $opts = []): StripeAccount
        {
            $this->lastUpdate = ['id' => $id, 'params' => $params];

            return StripeAccount::constructFrom(['id' => $id, 'object' => 'account', 'type' => 'express']);
        }

        public function delete(string $id, array $params = [], array $opts = []): StripeAccount
        {
            return StripeAccount::constructFrom(['id' => $id, 'object' => 'account', 'deleted' => true]);
        }

        public function reject(string $id, array $params = [], array $opts = []): StripeAccount
        {
            $this->lastReject = ['id' => $id, 'params' => $params];

            return StripeAccount::constructFrom(['id' => $id, 'object' => 'account', 'charges_enabled' => false]);
        }

        public function all(array $params = [], array $opts = []): object
        {
            $this->lastAll = ['params' => $params];

            return new class
            {
                /** @var array<int, StripeAccount> */
                public array $data;

                public bool $has_more = false;

                public function __construct()
                {
                    $this->data = [
                        StripeAccount::constructFrom(['id' => 'acct_l1', 'object' => 'account', 'type' => 'express']),
                        StripeAccount::constructFrom(['id' => 'acct_l2', 'object' => 'account', 'type' => 'standard']),
                    ];
                }
            };
        }

        public function createLoginLink(string $id, array $params = [], array $opts = []): StripeLoginLink
        {
            return StripeLoginLink::constructFrom(['object' => 'login_link', 'url' => 'https://connect.stripe.com/express/'.$id]);
        }
    };
}

function accountLinksServiceDouble(): object
{
    return new class
    {
        /** @var array<string, mixed>|null */
        public ?array $lastCreate = null;

        public function create(array $params, array $opts = []): StripeAccountLink
        {
            $this->lastCreate = ['params' => $params];

            return StripeAccountLink::constructFrom([
                'object' => 'account_link',
                'url' => 'https://connect.stripe.com/setup/s/'.($params['account'] ?? 'acct'),
                'expires_at' => 1893456000,
            ]);
        }
    };
}

function connectGateway(object $accounts, ?object $accountLinks = null): StripeGateway
{
    $client = new class($accounts, $accountLinks ?? accountLinksServiceDouble()) extends StripeClient
    {
        public function __construct(private object $accountsDouble, private object $accountLinksDouble) {}

        public function __get($name)
        {
            return match ($name) {
                'accounts' => $this->accountsDouble,
                'accountLinks' => $this->accountLinksDouble,
                default => null,
            };
        }
    };

    return new StripeGateway(
        $client,
        new StripeConfig('sk_test', null, 'whsec', StripeGateway::API_VERSION, 30, 300, CONNECT_SECRET),
        new StripeStatusMapper,
        new StripeErrorMapper,
    );
}

it('createAccount maps type/country/email + requested capabilities and returns the acct_ envelope', function (): void {
    $accounts = accountsServiceDouble();
    $gateway = connectGateway($accounts);

    $response = $gateway->createAccount(new ConnectAccountRequest(
        type: AccountType::Express,
        country: 'US',
        email: 'seller@example.test',
        requestedCapabilities: ['card_payments', 'transfers'],
        metadata: ['ref' => '42'],
    ));

    expect($response->gatewayReference())->toBe('acct_created_1');

    $params = $accounts->lastCreate['params'];
    expect($params['type'])->toBe('express')
        ->and($params['country'])->toBe('US')
        ->and($params['email'])->toBe('seller@example.test')
        ->and($params['capabilities'])->toBe([
            'card_payments' => ['requested' => true],
            'transfers' => ['requested' => true],
        ])
        ->and($params['metadata'])->toBe(['ref' => '42']);
});

it('updateAccount omits null fields and maps requested capabilities', function (): void {
    $accounts = accountsServiceDouble();
    $gateway = connectGateway($accounts);

    $gateway->updateAccount('acct_up', new ConnectAccountUpdate(
        email: 'new@example.test',
        requestedCapabilities: ['transfers'],
    ));

    $params = $accounts->lastUpdate['params'];
    expect($params)->toHaveKey('email')
        ->and($params['email'])->toBe('new@example.test')
        ->and($params['capabilities'])->toBe(['transfers' => ['requested' => true]])
        ->and($params)->not->toHaveKey('business_profile')
        ->and($params)->not->toHaveKey('metadata');
});

it('deleteAccount surfaces the deleted account envelope', function (): void {
    $gateway = connectGateway(accountsServiceDouble());

    $response = $gateway->deleteAccount('acct_del');

    expect($response->gatewayReference())->toBe('acct_del')
        ->and($response->get('deleted'))->toBeTrue();
});

it('rejectAccount forwards the reason', function (): void {
    $accounts = accountsServiceDouble();
    $gateway = connectGateway($accounts);

    $gateway->rejectAccount('acct_rej', 'fraud');

    expect($accounts->lastReject['params'])->toBe(['reason' => 'fraud']);
});

it('listAccounts forwards limit/starting_after and returns the account page as raw arrays', function (): void {
    $accounts = accountsServiceDouble();
    $gateway = connectGateway($accounts);

    $response = $gateway->listAccounts(new ConnectAccountQuery(limit: 5, startingAfter: 'acct_cursor'));

    expect($accounts->lastAll['params'])->toBe(['limit' => 5, 'starting_after' => 'acct_cursor']);

    $data = $response->get('data');
    expect($data)->toHaveCount(2)
        ->and($data[0]['id'])->toBe('acct_l1')
        ->and($response->get('has_more'))->toBeFalse();
});

it('createAccountLink builds the onboarding link with an expiry (never persisted)', function (): void {
    $links = accountLinksServiceDouble();
    $gateway = connectGateway(accountsServiceDouble(), $links);

    $link = $gateway->createAccountLink(new AccountLinkRequest(
        accountReference: 'acct_link',
        refreshUrl: 'https://app.test/refresh',
        returnUrl: 'https://app.test/return',
        type: AccountLinkType::AccountOnboarding,
    ));

    expect($links->lastCreate['params'])->toBe([
        'account' => 'acct_link',
        'refresh_url' => 'https://app.test/refresh',
        'return_url' => 'https://app.test/return',
        'type' => 'account_onboarding',
    ])
        ->and($link->url)->toContain('acct_link')
        ->and($link->expiresAt)->toBeInstanceOf(DateTimeInterface::class)
        ->and($link->type)->toBe(AccountLinkType::AccountOnboarding);
});

it('createLoginLink returns an Express dashboard link with no expiry', function (): void {
    $gateway = connectGateway(accountsServiceDouble());

    $link = $gateway->createLoginLink('acct_login');

    expect($link->url)->toContain('acct_login')
        ->and($link->expiresAt)->toBeNull();
});

it('parseConnectWebhook verifies against the CONNECT secret and lifts connectedAccountId from the top-level account', function (): void {
    $gateway = connectGateway(accountsServiceDouble());

    $payload = (string) json_encode([
        'id' => 'evt_connect_unit_1',
        'object' => 'event',
        'type' => 'account.updated',
        'account' => 'acct_connected_9',
        'created' => 1700000000,
        'data' => ['object' => ['id' => 'acct_connected_9', 'object' => 'account', 'charges_enabled' => true, 'payouts_enabled' => true]],
    ]);

    $timestamp = time();
    $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, CONNECT_SECRET);

    $event = $gateway->parseConnectWebhook($payload, ['Stripe-Signature' => $signature]);

    expect($event)->not->toBeNull()
        ->and($event->type)->toBe('account.updated')
        ->and($event->gatewayReference)->toBe('acct_connected_9')
        ->and($event->connectedAccountId)->toBe('acct_connected_9');
});

it('FU-1: parseConnectWebhook 200-ignores a noise account.* subtype (returns null, not the main txn)', function (string $noiseType): void {
    $gateway = connectGateway(accountsServiceDouble());

    $payload = (string) json_encode([
        'id' => 'evt_noise_1',
        'object' => 'event',
        'type' => $noiseType,
        'account' => 'acct_x',
        'created' => 1700000000,
        'data' => ['object' => ['id' => 'ba_1', 'object' => 'bank_account']],
    ]);

    $timestamp = time();
    $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, CONNECT_SECRET);

    // Well-formed + verified, but NOT one of the two subtypes the ingress
    // side-branches → null → a clean 200-ignore (never falls to the main txn).
    expect($gateway->parseConnectWebhook($payload, ['Stripe-Signature' => $signature]))->toBeNull();
})->with([
    'account.external_account.created',
    'account.external_account.updated',
    'account.external_account.deleted',
    'account.application.authorized',
]);

it('FU-1: parseConnectWebhook still normalizes account.application.deauthorized (the other side-branched subtype)', function (): void {
    $gateway = connectGateway(accountsServiceDouble());

    $payload = (string) json_encode([
        'id' => 'evt_deauth_1',
        'object' => 'event',
        'type' => 'account.application.deauthorized',
        'account' => 'acct_deauth',
        'created' => 1700000000,
        'data' => ['object' => ['id' => 'ca_app_1', 'object' => 'application']],
    ]);

    $timestamp = time();
    $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, CONNECT_SECRET);

    $event = $gateway->parseConnectWebhook($payload, ['Stripe-Signature' => $signature]);

    expect($event)->not->toBeNull()
        ->and($event->type)->toBe('account.application.deauthorized')
        ->and($event->gatewayReference)->toBe('acct_deauth')       // the acct_, NOT the ca_ Application id
        ->and($event->connectedAccountId)->toBe('acct_deauth');
});

it('parseConnectWebhook rejects a signature made with the MAIN webhook secret (dual-secret separation)', function (): void {
    $gateway = connectGateway(accountsServiceDouble());

    $payload = (string) json_encode([
        'id' => 'evt_connect_unit_2', 'object' => 'event', 'type' => 'account.updated',
        'account' => 'acct_x', 'created' => 1700000000,
        'data' => ['object' => ['id' => 'acct_x', 'object' => 'account']],
    ]);

    // Signed with the MAIN secret ('whsec'), which must NOT verify the connect stream.
    $timestamp = time();
    $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'whsec');

    expect(fn () => $gateway->parseConnectWebhook($payload, ['Stripe-Signature' => $signature]))
        ->toThrow(WebhookSignatureException::class);
});
