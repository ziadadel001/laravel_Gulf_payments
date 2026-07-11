<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\RefundDetail;
use Gulf\Payments\Data\RefundQuery;
use Gulf\Payments\Data\RefundRequest;
use Gulf\Payments\Enums\RefundReason;
use Gulf\Payments\Enums\RefundStatus;
use Gulf\Payments\Gateways\Stripe\StripeConfig;
use Gulf\Payments\Gateways\Stripe\StripeErrorMapper;
use Gulf\Payments\Gateways\Stripe\StripeGateway;
use Gulf\Payments\Gateways\Stripe\StripeStatusMapper;
use Stripe\Refund;
use Stripe\StripeClient;

/*
 * v2.0.0 Wave 1 — StripeGateway's enriched refund surface
 * (Contracts\SupportsRefundManagement). Network-free: the StripeClient is an
 * anonymous subclass whose __get returns a recording `refunds` service double.
 */

/**
 * A recording Stripe refunds-service double.
 */
function refundsServiceDouble(): object
{
    return new class
    {
        /** @var array{params: array<string, mixed>, opts: array<string, mixed>}|null */
        public ?array $lastCreate = null;

        /** @var array{id: string, opts: array<string, mixed>}|null */
        public ?array $lastCancel = null;

        /** @var array{params: array<string, mixed>, opts: array<string, mixed>}|null */
        public ?array $lastAll = null;

        public function create(array $params, array $opts = []): Refund
        {
            $this->lastCreate = ['params' => $params, 'opts' => $opts];

            return Refund::constructFrom([
                'id' => 're_created_1',
                'object' => 'refund',
                'amount' => $params['amount'] ?? 5000,
                'currency' => 'usd',
                'payment_intent' => $params['payment_intent'] ?? 'pi_created',
                'charge' => 'ch_created',
                'status' => 'succeeded',
                'reason' => $params['reason'] ?? null,
                'application_fee_refund' => 'fr_abc',
                'transfer_reversal' => 'trr_xyz',
            ]);
        }

        public function retrieve(string $id, array $params = [], array $opts = []): Refund
        {
            return Refund::constructFrom([
                'id' => $id,
                'object' => 'refund',
                'amount' => 2500,
                'currency' => 'usd',
                'payment_intent' => 'pi_retrieved',
                'status' => 'pending',
            ]);
        }

        public function cancel(string $id, array $params = [], array $opts = []): Refund
        {
            $this->lastCancel = ['id' => $id, 'opts' => $opts];

            return Refund::constructFrom([
                'id' => $id,
                'object' => 'refund',
                'amount' => 2500,
                'currency' => 'usd',
                'payment_intent' => 'pi_canceled',
                'status' => 'canceled',
            ]);
        }

        public function all(array $params = [], array $opts = []): object
        {
            $this->lastAll = ['params' => $params, 'opts' => $opts];

            return new class
            {
                /** @var array<int, Refund> */
                public array $data;

                public function __construct()
                {
                    $this->data = [
                        Refund::constructFrom([
                            'id' => 're_list_1', 'object' => 'refund', 'amount' => 1000,
                            'currency' => 'usd', 'payment_intent' => 'pi_list', 'status' => 'succeeded',
                        ]),
                        Refund::constructFrom([
                            'id' => 're_list_2', 'object' => 'refund', 'amount' => 2000,
                            'currency' => 'usd', 'payment_intent' => 'pi_list', 'status' => 'failed',
                        ]),
                    ];
                }
            };
        }
    };
}

function refundGateway(object $refunds): StripeGateway
{
    $client = new class($refunds) extends StripeClient
    {
        public function __construct(private object $refundsDouble) {}

        public function __get($name)
        {
            return $name === 'refunds' ? $this->refundsDouble : null;
        }
    };

    return new StripeGateway(
        $client,
        new StripeConfig('sk_test', null, 'whsec', StripeGateway::API_VERSION, 30),
        new StripeStatusMapper,
        new StripeErrorMapper,
    );
}

it('createRefund builds the params, forwards the idempotency key, and maps the enriched detail', function (): void {
    $refunds = refundsServiceDouble();
    $gateway = refundGateway($refunds);

    $detail = $gateway->createRefund(new RefundRequest(
        paymentIntentReference: 'pi_abc',
        amount: Money::ofMinor(4000, 'USD'),
        reason: RefundReason::Fraudulent,
        idempotencyKey: 'idem-refund-1',
        metadata: ['order' => '7'],
    ));

    // Params sent to Stripe.
    expect($refunds->lastCreate['params'])->toMatchArray([
        'payment_intent' => 'pi_abc',
        'amount' => 4000,
        'reason' => 'fraudulent',
        'metadata' => ['order' => '7'],
    ]);
    expect($refunds->lastCreate['params'])->not->toHaveKey('charge');
    expect($refunds->lastCreate['opts'])->toBe(['idempotency_key' => 'idem-refund-1']);

    // Enriched mapping.
    expect($detail)->toBeInstanceOf(RefundDetail::class)
        ->and($detail->refundReference)->toBe('re_created_1')
        ->and($detail->gatewayReference)->toBe('pi_abc')
        ->and($detail->chargeReference)->toBe('ch_created')
        ->and($detail->amount->minorUnits())->toBe(4000)
        ->and($detail->status)->toBe(RefundStatus::Succeeded)
        ->and($detail->reason)->toBe(RefundReason::Fraudulent)
        ->and($detail->applicationFeeRefund)->toBe('fr_abc')
        ->and($detail->transferReversal)->toBe('trr_xyz')
        ->and($detail->connectedAccountId)->toBeNull();
});

it('createRefund adds the stripe_account header when an accountId is set (direct charge)', function (): void {
    $refunds = refundsServiceDouble();
    $gateway = refundGateway($refunds);

    $detail = $gateway->createRefund(new RefundRequest(
        paymentIntentReference: 'pi_direct',
        idempotencyKey: 'idem-direct',
        refundApplicationFee: true,
        accountId: 'acct_direct',
    ));

    expect($refunds->lastCreate['params'])->toMatchArray(['refund_application_fee' => true])
        ->and($refunds->lastCreate['opts'])->toBe([
            'idempotency_key' => 'idem-direct',
            'stripe_account' => 'acct_direct',
        ]);
    // The account is threaded onto the detail even though the Refund object omits it.
    expect($detail->connectedAccountId)->toBe('acct_direct');
});

it('retrieveRefund maps the refund and passes the stripe_account opt through', function (): void {
    $gateway = refundGateway(refundsServiceDouble());

    $detail = $gateway->retrieveRefund('re_x', 'acct_1');

    expect($detail->refundReference)->toBe('re_x')
        ->and($detail->gatewayReference)->toBe('pi_retrieved')
        ->and($detail->status)->toBe(RefundStatus::Pending)
        ->and($detail->connectedAccountId)->toBe('acct_1');
});

it('cancelRefund cancels by reference and maps the canceled status', function (): void {
    $refunds = refundsServiceDouble();
    $gateway = refundGateway($refunds);

    $detail = $gateway->cancelRefund('re_cancel');

    expect($refunds->lastCancel['id'])->toBe('re_cancel')
        ->and($refunds->lastCancel['opts'])->toBe([])
        ->and($detail->status)->toBe(RefundStatus::Canceled);
});

it('listRefunds filters, and wraps each row as a RefundDetail', function (): void {
    $refunds = refundsServiceDouble();
    $gateway = refundGateway($refunds);

    $details = $gateway->listRefunds(new RefundQuery(
        paymentUuid: 'uuid-1',
        paymentIntentReference: 'pi_list',
        limit: 50,
    ));

    expect($refunds->lastAll['params'])->toBe(['payment_intent' => 'pi_list', 'limit' => 50]);
    expect($details)->toHaveCount(2)
        ->and($details[0])->toBeInstanceOf(RefundDetail::class)
        ->and($details[0]->refundReference)->toBe('re_list_1')
        ->and($details[0]->status)->toBe(RefundStatus::Succeeded)
        ->and($details[1]->refundReference)->toBe('re_list_2')
        ->and($details[1]->status)->toBe(RefundStatus::Failed);
});
