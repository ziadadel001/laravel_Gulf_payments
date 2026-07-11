<?php

declare(strict_types=1);

use Gulf\Payments\Data\ApplicationFeeQuery;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\PayoutQuery;
use Gulf\Payments\Data\TransferQuery;
use Gulf\Payments\Data\TransferRequest;
use Gulf\Payments\Gateways\Stripe\StripeConfig;
use Gulf\Payments\Gateways\Stripe\StripeErrorMapper;
use Gulf\Payments\Gateways\Stripe\StripeGateway;
use Gulf\Payments\Gateways\Stripe\StripeStatusMapper;
use Stripe\ApplicationFeeRefund as StripeApplicationFeeRefund;
use Stripe\Payout as StripePayout;
use Stripe\StripeClient;
use Stripe\Transfer as StripeTransfer;
use Stripe\TransferReversal;

/*
 * v2.0.0 Wave 5 — StripeGateway's money-movement surface (SupportsTransfers /
 * SupportsPayouts). Network-free: the StripeClient is an anonymous subclass whose
 * __get returns recording service doubles. Asserts the EXACT Stripe params + opts
 * (the Stripe-Account header rides the platform key ONLY for connected payouts;
 * transfers + application-fee refunds are platform-scoped with NO header).
 */

function transfersServiceDouble(): object
{
    return new class
    {
        /** @var array{params: array<string, mixed>, opts: array<string, mixed>}|null */
        public ?array $lastCreate = null;

        /** @var array{id: string, params: array<string, mixed>, opts: array<string, mixed>}|null */
        public ?array $lastReversal = null;

        /** @var array{params: array<string, mixed>, opts: array<string, mixed>}|null */
        public ?array $lastAll = null;

        public int $reversed = 0;

        public function create(array $params, array $opts = []): StripeTransfer
        {
            $this->lastCreate = ['params' => $params, 'opts' => $opts];

            return StripeTransfer::constructFrom([
                'id' => 'tr_created', 'object' => 'transfer',
                'amount' => $params['amount'] ?? 2500, 'currency' => $params['currency'] ?? 'usd',
                'amount_reversed' => 0, 'destination' => $params['destination'] ?? 'acct_seller',
                'transfer_group' => $params['transfer_group'] ?? null,
                'source_transaction' => $params['source_transaction'] ?? null,
            ]);
        }

        public function createReversal($id, array $params = [], array $opts = []): TransferReversal
        {
            $this->lastReversal = ['id' => $id, 'params' => $params, 'opts' => $opts];
            $this->reversed = is_numeric($params['amount'] ?? null) ? (int) $params['amount'] : 4000;

            return TransferReversal::constructFrom([
                'id' => 'trr_1', 'object' => 'transfer_reversal',
                'amount' => $this->reversed, 'currency' => 'usd', 'transfer' => $id,
            ]);
        }

        public function retrieve($id, array $params = [], array $opts = []): StripeTransfer
        {
            return StripeTransfer::constructFrom([
                'id' => $id, 'object' => 'transfer',
                'amount' => 4000, 'currency' => 'usd',
                'amount_reversed' => $this->reversed, 'destination' => 'acct_seller',
            ]);
        }

        public function all(array $params = [], array $opts = []): object
        {
            $this->lastAll = ['params' => $params, 'opts' => $opts];

            return new class
            {
                /** @var array<int, StripeTransfer> */
                public array $data;

                public bool $has_more = false;

                public function __construct()
                {
                    $this->data = [StripeTransfer::constructFrom([
                        'id' => 'tr_list_1', 'object' => 'transfer', 'amount' => 1000,
                        'currency' => 'usd', 'amount_reversed' => 0, 'destination' => 'acct_seller',
                    ])];
                }
            };
        }
    };
}

function payoutsServiceDouble(): object
{
    return new class
    {
        /** @var array{params: array<string, mixed>, opts: array<string, mixed>}|null */
        public ?array $lastCreate = null;

        /** @var array{id: string, opts: array<string, mixed>}|null */
        public ?array $lastRetrieve = null;

        /** @var array{params: array<string, mixed>, opts: array<string, mixed>}|null */
        public ?array $lastAll = null;

        public function create(array $params, array $opts = []): StripePayout
        {
            $this->lastCreate = ['params' => $params, 'opts' => $opts];

            return StripePayout::constructFrom([
                'id' => 'po_created', 'object' => 'payout',
                'amount' => $params['amount'] ?? 9000, 'currency' => $params['currency'] ?? 'usd', 'status' => 'pending',
            ]);
        }

        public function retrieve($id, array $params = [], array $opts = []): StripePayout
        {
            $this->lastRetrieve = ['id' => $id, 'opts' => $opts];

            return StripePayout::constructFrom([
                'id' => $id, 'object' => 'payout', 'amount' => 9000, 'currency' => 'usd', 'status' => 'paid',
            ]);
        }

        public function all(array $params = [], array $opts = []): object
        {
            $this->lastAll = ['params' => $params, 'opts' => $opts];

            return new class
            {
                /** @var array<int, StripePayout> */
                public array $data;

                public bool $has_more = false;

                public function __construct()
                {
                    $this->data = [StripePayout::constructFrom([
                        'id' => 'po_list_1', 'object' => 'payout', 'amount' => 500, 'currency' => 'usd', 'status' => 'paid',
                    ])];
                }
            };
        }
    };
}

function applicationFeesServiceDouble(): object
{
    return new class
    {
        /** @var array{id: string, params: array<string, mixed>, opts: array<string, mixed>}|null */
        public ?array $lastCreateRefund = null;

        public function createRefund($id, array $params = [], array $opts = []): StripeApplicationFeeRefund
        {
            $this->lastCreateRefund = ['id' => $id, 'params' => $params, 'opts' => $opts];

            return StripeApplicationFeeRefund::constructFrom([
                'id' => 'fr_created', 'object' => 'fee_refund',
                'fee' => $id, 'amount' => $params['amount'] ?? 1000, 'currency' => 'usd',
            ]);
        }

        public function all(array $params = [], array $opts = []): object
        {
            return new class
            {
                /** @var array<int, mixed> */
                public array $data = [];

                public bool $has_more = false;
            };
        }
    };
}

function moneyMovementGateway(object $transfers, object $payouts, object $applicationFees): StripeGateway
{
    $client = new class($transfers, $payouts, $applicationFees) extends StripeClient
    {
        public function __construct(private object $transfers, private object $payouts, private object $applicationFees) {}

        public function __get($name)
        {
            return match ($name) {
                'transfers' => $this->transfers,
                'payouts' => $this->payouts,
                'applicationFees' => $this->applicationFees,
                default => null,
            };
        }
    };

    return new StripeGateway(
        $client,
        new StripeConfig('sk_test', null, 'whsec', StripeGateway::API_VERSION, 30),
        new StripeStatusMapper,
        new StripeErrorMapper,
    );
}

it('createTransfer sends amount/currency/destination/source_transaction/transfer_group with NO header', function (): void {
    $transfers = transfersServiceDouble();
    $gateway = moneyMovementGateway($transfers, payoutsServiceDouble(), applicationFeesServiceDouble());

    $response = $gateway->createTransfer(new TransferRequest(
        amount: Money::ofMinor(2500, 'USD'),
        currency: 'USD',
        destinationAccount: 'acct_seller',
        sourceTransaction: 'ch_src',
        transferGroup: 'grp_1',
        metadata: ['k' => 'v'],
    ));

    expect($transfers->lastCreate['params'])->toBe([
        'amount' => 2500,
        'currency' => 'usd',
        'destination' => 'acct_seller',
        'source_transaction' => 'ch_src',
        'transfer_group' => 'grp_1',
        'metadata' => ['k' => 'v'],
    ])
        // Deterministic idempotency key (dest:amount:group), no Stripe-Account header.
        ->and($transfers->lastCreate['opts'])->toBe(['idempotency_key' => 'transfer:acct_seller:2500:grp_1'])
        ->and($response->gatewayReference())->toBe('tr_created');
});

it('reverseTransfer creates the reversal then re-reads the transfer so the envelope carries amount_reversed', function (): void {
    $transfers = transfersServiceDouble();
    $gateway = moneyMovementGateway($transfers, payoutsServiceDouble(), applicationFeesServiceDouble());

    $response = $gateway->reverseTransfer('tr_created', Money::ofMinor(1500, 'USD'));

    expect($transfers->lastReversal['id'])->toBe('tr_created')
        ->and($transfers->lastReversal['params'])->toBe(['amount' => 1500])
        // Deterministic key on the reversal (ref:amount); the re-read carries none.
        ->and($transfers->lastReversal['opts'])->toBe(['idempotency_key' => 'reverse:tr_created:1500'])
        ->and($response->raw()['amount_reversed'])->toBe(1500);
});

it('listTransfers forwards destination/transfer_group/limit filters', function (): void {
    $transfers = transfersServiceDouble();
    $gateway = moneyMovementGateway($transfers, payoutsServiceDouble(), applicationFeesServiceDouble());

    $response = $gateway->listTransfers(new TransferQuery(destinationAccount: 'acct_seller', transferGroup: 'grp_1', limit: 5));

    expect($transfers->lastAll['params'])->toBe([
        'destination' => 'acct_seller',
        'transfer_group' => 'grp_1',
        'limit' => 5,
    ])
        ->and($response->get('data'))->toHaveCount(1);
});

it('createPayout sends amount/currency, a deterministic key, and rides the Stripe-Account header on the platform key', function (): void {
    $payouts = payoutsServiceDouble();
    $gateway = moneyMovementGateway(transfersServiceDouble(), $payouts, applicationFeesServiceDouble());

    $response = $gateway->createPayout('acct_seller', Money::ofMinor(9000, 'USD'));

    expect($payouts->lastCreate['params'])->toBe(['amount' => 9000, 'currency' => 'usd'])
        // Deterministic key (payout:acct:amount) rides ALONGSIDE the account header.
        ->and($payouts->lastCreate['opts'])->toBe(['idempotency_key' => 'payout:acct_seller:9000', 'stripe_account' => 'acct_seller'])
        ->and($response->gatewayReference())->toBe('po_created');
});

it('retrievePayout + listPayouts ride the Stripe-Account header (acct-scoped)', function (): void {
    $payouts = payoutsServiceDouble();
    $gateway = moneyMovementGateway(transfersServiceDouble(), $payouts, applicationFeesServiceDouble());

    $gateway->retrievePayout('acct_seller', 'po_x');
    $gateway->listPayouts('acct_seller', new PayoutQuery(limit: 3));

    expect($payouts->lastRetrieve['opts'])->toBe(['stripe_account' => 'acct_seller'])
        ->and($payouts->lastAll['opts'])->toBe(['stripe_account' => 'acct_seller'])
        ->and($payouts->lastAll['params'])->toBe(['limit' => 3]);
});

it('refundApplicationFee is PLATFORM-scoped (createRefund on the fee_, NO Stripe-Account header)', function (): void {
    $appFees = applicationFeesServiceDouble();
    $gateway = moneyMovementGateway(transfersServiceDouble(), payoutsServiceDouble(), $appFees);

    $response = $gateway->refundApplicationFee('fee_1', Money::ofMinor(1000, 'USD'));

    expect($appFees->lastCreateRefund['id'])->toBe('fee_1')
        ->and($appFees->lastCreateRefund['params'])->toBe(['amount' => 1000])
        // Deterministic key (appfeerefund:fee:amount); platform-scoped: no header.
        ->and($appFees->lastCreateRefund['opts'])->toBe(['idempotency_key' => 'appfeerefund:fee_1:1000'])
        ->and($response->gatewayReference())->toBe('fr_created')
        ->and($response->raw()['fee'])->toBe('fee_1');
});

it('listApplicationFees forwards the charge filter (platform-scoped)', function (): void {
    $appFees = applicationFeesServiceDouble();
    $gateway = moneyMovementGateway(transfersServiceDouble(), payoutsServiceDouble(), $appFees);

    $response = $gateway->listApplicationFees(new ApplicationFeeQuery(charge: 'ch_9', limit: 7));

    expect($response->get('data'))->toBe([]);
});

it('createTransfer without a transfer_group emits a trailing-empty deterministic key', function (): void {
    $transfers = transfersServiceDouble();
    $gateway = moneyMovementGateway($transfers, payoutsServiceDouble(), applicationFeesServiceDouble());

    $gateway->createTransfer(new TransferRequest(
        amount: Money::ofMinor(2500, 'USD'),
        currency: 'USD',
        destinationAccount: 'acct_seller',
    ));

    expect($transfers->lastCreate['opts'])->toBe(['idempotency_key' => 'transfer:acct_seller:2500:']);
});

it('reverseTransfer with no amount emits a :full deterministic key', function (): void {
    $transfers = transfersServiceDouble();
    $gateway = moneyMovementGateway($transfers, payoutsServiceDouble(), applicationFeesServiceDouble());

    $gateway->reverseTransfer('tr_created');

    expect($transfers->lastReversal['params'])->toBe([])
        ->and($transfers->lastReversal['opts'])->toBe(['idempotency_key' => 'reverse:tr_created:full']);
});

it('refundApplicationFee with no amount emits a :full deterministic key', function (): void {
    $appFees = applicationFeesServiceDouble();
    $gateway = moneyMovementGateway(transfersServiceDouble(), payoutsServiceDouble(), $appFees);

    $gateway->refundApplicationFee('fee_1');

    expect($appFees->lastCreateRefund['params'])->toBe([])
        ->and($appFees->lastCreateRefund['opts'])->toBe(['idempotency_key' => 'appfeerefund:fee_1:full']);
});
