<?php

declare(strict_types=1);

use Gulf\Payments\Data\ConnectContext;
use Gulf\Payments\Data\Customer;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\ChargeModel;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Gateways\Stripe\StripeConfig;
use Gulf\Payments\Gateways\Stripe\StripeErrorMapper;
use Gulf\Payments\Gateways\Stripe\StripeGateway;
use Gulf\Payments\Gateways\Stripe\StripeStatusMapper;
use Stripe\Checkout\Session as CheckoutSession;
use Stripe\Checkout\SessionService;
use Stripe\Exception\CardException;
use Stripe\PaymentIntent;
use Stripe\Refund;
use Stripe\Service\PaymentIntentService;
use Stripe\Service\RefundService;
use Stripe\Service\SetupIntentService;
use Stripe\SetupIntent;
use Stripe\StripeClient;

function gwFixture(string $name): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../Fixtures/stripe/'.$name.'.json'), true);
}

function makeConfig(): StripeConfig
{
    return new StripeConfig(
        secret: 'sk_test_x',
        publishable: 'pk_test_x',
        webhookSecret: 'whsec_x',
        apiVersion: StripeGateway::API_VERSION,
        timeout: 30,
    );
}

/**
 * Build a StripeGateway backed by a NETWORK-FREE StripeClient stub whose magic
 * service properties return the provided doubles.
 *
 * We use an anonymous StripeClient subclass overriding __get rather than a
 * Mockery mock: Stripe's service factories resolve magic properties through a
 * trait's __get() (not a mockable getService()), so a Mockery mock of the
 * client leaks into real SDK service objects that then attempt a live request.
 * The __get map avoids the SDK entirely.
 *
 * @param  array<string, object>  $services  e.g. ['paymentIntents' => $mock]
 */
function makeGateway(array $services): array
{
    $client = new class($services) extends StripeClient
    {
        /** @param array<string, object> $services */
        public function __construct(private array $services) {}

        public function __get($name)
        {
            return $this->services[$name] ?? null;
        }
    };

    $gateway = new StripeGateway($client, makeConfig(), new StripeStatusMapper, new StripeErrorMapper);

    return [$gateway, $client];
}

/**
 * Wrap a SessionService double so the driver's $client->checkout->sessions
 * chain resolves without touching the SDK's checkout service factory.
 */
function checkoutFactory(object $sessions): object
{
    return new class($sessions)
    {
        public object $sessions;

        public function __construct(object $sessions)
        {
            $this->sessions = $sessions;
        }
    };
}

function ctx(Money $amount, array $overrides = []): FlowContext
{
    return new FlowContext(
        amount: $amount,
        idempotencyKey: $overrides['idempotencyKey'] ?? 'idem-key-1',
        params: $overrides['params'] ?? [],
        customer: $overrides['customer'] ?? null,
        paymentMethod: $overrides['paymentMethod'] ?? null,
        metadata: $overrides['metadata'] ?? [],
        offSession: $overrides['offSession'] ?? null,
        connect: $overrides['connect'] ?? null,
    );
}

afterEach(function () {
    Mockery::close();
});

it('createIntent builds the right params and wraps a succeeded intent', function () {
    $captured = null;
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('create')
        ->once()
        ->andReturnUsing(function ($params, $opts) use (&$captured) {
            $captured = ['params' => $params, 'opts' => $opts];

            return PaymentIntent::constructFrom(gwFixture('payment_intent_succeeded'));
        });

    [$gateway] = makeGateway(['paymentIntents' => $service]);

    $response = $gateway->createIntent(ctx(
        Money::of('125.00', 'USD'),
        ['customer' => new Customer('cus_123'), 'metadata' => ['order_id' => 7]],
    ));

    expect($captured['params']['amount'])->toBe(12500)
        ->and($captured['params']['currency'])->toBe('usd')
        ->and($captured['params']['customer'])->toBe('cus_123')
        ->and($captured['params']['capture_method'])->toBe('automatic')
        ->and($captured['params']['metadata'])->toMatchArray(['order_id' => 7, 'pkg_idem' => 'idem-key-1'])
        ->and($captured['opts'])->toBe(['idempotency_key' => 'idem-key-1']);

    expect($response->gatewayReference())->toBe('pi_3Success0000000001')
        ->and($response->status())->toBe(PaymentStatus::Succeeded)
        ->and($response->amountCaptured()?->minorUnits())->toBe(12500);
});

it('handles 3-decimal KWD via brick minor units', function () {
    $captured = null;
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('create')->once()->andReturnUsing(function ($params) use (&$captured) {
        $captured = $params;

        return PaymentIntent::constructFrom(gwFixture('payment_intent_succeeded'));
    });

    [$gateway] = makeGateway(['paymentIntents' => $service]);
    $gateway->createIntent(ctx(Money::of('12.500', 'KWD')));

    // 12.500 KWD => 12500 minor units (3-decimal currency), lowercased currency.
    expect($captured['amount'])->toBe(12500)
        ->and($captured['currency'])->toBe('kwd');
});

it('omits the idempotency header when the key is empty', function () {
    $captured = null;
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('create')->once()->andReturnUsing(function ($params, $opts) use (&$captured) {
        $captured = $opts;

        return PaymentIntent::constructFrom(gwFixture('payment_intent_succeeded'));
    });

    [$gateway] = makeGateway(['paymentIntents' => $service]);
    $gateway->createIntent(ctx(Money::of('10.00', 'USD'), ['idempotencyKey' => '']));

    expect($captured)->toBe([]);
});

it('confirms inline when a payment method is present', function () {
    $captured = null;
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('create')->once()->andReturnUsing(function ($params) use (&$captured) {
        $captured = $params;

        return PaymentIntent::constructFrom(gwFixture('payment_intent_succeeded'));
    });

    [$gateway] = makeGateway(['paymentIntents' => $service]);
    $gateway->createIntent(ctx(Money::of('10.00', 'USD'), ['paymentMethod' => 'pm_card_visa']));

    expect($captured['confirm'])->toBeTrue()
        ->and($captured['payment_method'])->toBe('pm_card_visa')
        ->and($captured)->not->toHaveKey('automatic_payment_methods');
});

it('sets setup_future_usage for an off-session deposit', function () {
    $captured = null;
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('create')->once()->andReturnUsing(function ($params) use (&$captured) {
        $captured = $params;

        return PaymentIntent::constructFrom(gwFixture('payment_intent_succeeded'));
    });

    [$gateway] = makeGateway(['paymentIntents' => $service]);
    $gateway->createIntent(ctx(
        Money::of('50.00', 'USD'),
        ['paymentMethod' => 'pm_card_visa', 'offSession' => true],
    ));

    expect($captured['setup_future_usage'])->toBe('off_session')
        ->and($captured['off_session'])->toBeTrue();
});

it('authorize forces manual capture and wraps a held authorization', function () {
    $captured = null;
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('create')->once()->andReturnUsing(function ($params) use (&$captured) {
        $captured = $params;

        return PaymentIntent::constructFrom(gwFixture('payment_intent_requires_capture'));
    });

    [$gateway] = makeGateway(['paymentIntents' => $service]);
    $response = $gateway->authorize(ctx(Money::of('100.00', 'USD')));

    expect($captured['capture_method'])->toBe('manual');
    expect($response->status())->toBe(PaymentStatus::RequiresCapture)
        ->and($response->amountAuthorized()?->minorUnits())->toBe(10000);
});

it('capture passes amount_to_capture + a deterministic idempotency key and wraps succeeded', function () {
    $captured = null;
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('capture')
        ->once()
        ->andReturnUsing(function ($id, $params, $opts = []) use (&$captured) {
            $captured = ['id' => $id, 'params' => $params, 'opts' => $opts];

            return PaymentIntent::constructFrom(gwFixture('payment_intent_succeeded'));
        });

    [$gateway] = makeGateway(['paymentIntents' => $service]);
    $response = $gateway->capture('pi_3Hold00000000000001', Money::ofMinor(10000, 'USD'));

    expect($captured['id'])->toBe('pi_3Hold00000000000001')
        ->and($captured['params']['amount_to_capture'])->toBe(10000)
        ->and($captured['opts'])->toBe(['idempotency_key' => 'cap:pi_3Hold00000000000001:10000']);
    expect($response->status())->toBe(PaymentStatus::Succeeded);
});

it('capture keys a full (null-amount) capture distinctly', function () {
    $captured = null;
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('capture')->once()->andReturnUsing(function ($id, $params, $opts = []) use (&$captured) {
        $captured = $opts;

        return PaymentIntent::constructFrom(gwFixture('payment_intent_succeeded'));
    });

    [$gateway] = makeGateway(['paymentIntents' => $service]);
    $gateway->capture('pi_3Hold00000000000001');

    expect($captured)->toBe(['idempotency_key' => 'cap:pi_3Hold00000000000001:full']);
});

it('void cancels the intent with a deterministic idempotency key and wraps canceled', function () {
    $captured = null;
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('cancel')
        ->once()
        ->andReturnUsing(function ($id, $params, $opts = []) use (&$captured) {
            $captured = ['id' => $id, 'params' => $params, 'opts' => $opts];

            return PaymentIntent::constructFrom(['id' => 'pi_x', 'object' => 'payment_intent', 'status' => 'canceled', 'currency' => 'usd', 'amount' => 1000]);
        });

    [$gateway] = makeGateway(['paymentIntents' => $service]);

    expect($gateway->void('pi_x')->status())->toBe(PaymentStatus::Canceled);
    expect($captured['id'])->toBe('pi_x')
        ->and($captured['params'])->toBe([])
        ->and($captured['opts'])->toBe(['idempotency_key' => 'void:pi_x']);
});

it('refund builds the request + a deterministic idempotency key and normalizes to the pi reference', function () {
    $captured = null;
    $service = Mockery::mock(RefundService::class);
    $service->shouldReceive('create')->once()->andReturnUsing(function ($params, $opts = []) use (&$captured) {
        $captured = ['params' => $params, 'opts' => $opts];

        return Refund::constructFrom(gwFixture('refund'));
    });

    [$gateway] = makeGateway(['refunds' => $service]);
    $response = $gateway->refund('pi_3Success0000000001', Money::ofMinor(5000, 'USD'), 'requested_by_customer');

    expect($captured['params']['payment_intent'])->toBe('pi_3Success0000000001')
        ->and($captured['params']['amount'])->toBe(5000)
        ->and($captured['params']['reason'])->toBe('requested_by_customer')
        ->and($captured['opts'])->toBe(['idempotency_key' => 'refund:pi_3Success0000000001:5000:requested_by_customer']);
    expect($response->gatewayReference())->toBe('pi_3Success0000000001')
        ->and($response->amountRefunded()?->minorUnits())->toBe(5000);
});

it('surfaces a client_secret redirect action for requires_action', function () {
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('create')->once()
        ->andReturn(PaymentIntent::constructFrom(gwFixture('payment_intent_requires_action')));

    [$gateway] = makeGateway(['paymentIntents' => $service]);
    $response = $gateway->createIntent(ctx(Money::of('50.00', 'EUR')));

    expect($response->status())->toBe(PaymentStatus::RequiresAction);
    expect($response->action())->not->toBeNull()
        ->and($response->action()->url)->toBe('https://hooks.stripe.com/3d_secure/authenticate?pi=pi_3Action000000000001')
        ->and($response->action()->clientSecret)->toBe('pi_3Action000000000001_secret_sca');
});

it('createCheckoutSession wraps the session url and normalizes the pi reference', function () {
    $captured = null;
    $sessions = Mockery::mock(SessionService::class);
    $sessions->shouldReceive('create')->once()->andReturnUsing(function ($params) use (&$captured) {
        $captured = $params;

        return CheckoutSession::constructFrom(gwFixture('checkout_session'));
    });

    [$gateway] = makeGateway(['checkout' => checkoutFactory($sessions)]);
    $response = $gateway->createCheckoutSession(ctx(
        Money::of('20.00', 'USD'),
        ['params' => ['mode' => 'payment', 'success_url' => '/ok', 'cancel_url' => '/no']],
    ));

    expect($captured['mode'])->toBe('payment')
        ->and($captured['success_url'])->toBe('/ok');
    expect($response->gatewayReference())->toBe('pi_3Checkout0000000001')
        ->and($response->action()?->url)->toBe('https://checkout.stripe.com/c/pay/cs_test_0000000000000001')
        ->and($response->status())->toBe(PaymentStatus::Processing);
});

it('maps a CardException thrown by the SDK to PaymentDeclinedException', function () {
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('create')->once()->andThrow(
        CardException::factory('declined', 402, null, null, null, 'card_declined', 'generic_decline'),
    );

    [$gateway] = makeGateway(['paymentIntents' => $service]);

    $gateway->createIntent(ctx(Money::of('10.00', 'USD')));
})->throws(PaymentDeclinedException::class);

// --- v2.0.0 Wave 4: the Connect charge-model branch of the frozen primitives ---

function captureCreate(): array
{
    $captured = null;
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('create')->once()->andReturnUsing(function ($params, $opts) use (&$captured) {
        $captured = ['params' => $params, 'opts' => $opts];

        return PaymentIntent::constructFrom(gwFixture('payment_intent_succeeded'));
    });

    [$gateway] = makeGateway(['paymentIntents' => $service]);

    return [$gateway, function () use (&$captured) {
        return $captured;
    }];
}

it('createIntent DIRECT charge sends application_fee_amount + the Stripe-Account header', function () {
    [$gateway, $captured] = captureCreate();

    // The idempotency key is already acct-dimensioned upstream by the manager.
    $connect = new ConnectContext(
        accountId: 'acct_seller',
        model: ChargeModel::Direct,
        applicationFee: Money::ofMinor(1000, 'USD'),
    );
    $gateway->createIntent(ctx(Money::of('100.00', 'USD'), [
        'idempotencyKey' => 'ord-1|a11:acct_seller',
        'connect' => $connect,
    ]));

    $c = $captured();
    expect($c['params']['application_fee_amount'])->toBe(1000)
        ->and($c['params'])->not->toHaveKey('transfer_data')
        ->and($c['params'])->not->toHaveKey('on_behalf_of')
        ->and($c['opts'])->toBe(['idempotency_key' => 'ord-1|a11:acct_seller', 'stripe_account' => 'acct_seller']);
});

it('createIntent DESTINATION charge sends transfer_data + on_behalf_of + fee and NO header', function () {
    [$gateway, $captured] = captureCreate();

    $connect = new ConnectContext(
        accountId: 'acct_seller',
        model: ChargeModel::Destination,
        applicationFee: Money::ofMinor(1000, 'USD'),
        onBehalfOf: 'acct_seller',
        transferAmount: Money::ofMinor(9000, 'USD'),
    );
    $gateway->createIntent(ctx(Money::of('100.00', 'USD'), ['connect' => $connect]));

    $c = $captured();
    expect($c['params']['transfer_data'])->toBe(['destination' => 'acct_seller', 'amount' => 9000])
        ->and($c['params']['on_behalf_of'])->toBe('acct_seller')
        ->and($c['params']['application_fee_amount'])->toBe(1000)
        ->and($c['opts'])->toBe(['idempotency_key' => 'idem-key-1'])
        ->and($c['opts'])->not->toHaveKey('stripe_account');
});

it('createIntent DESTINATION omits transfer_data[amount] when no transfer amount is given', function () {
    [$gateway, $captured] = captureCreate();

    $connect = new ConnectContext(
        accountId: 'acct_seller',
        model: ChargeModel::Destination,
        onBehalfOf: 'acct_seller',
    );
    $gateway->createIntent(ctx(Money::of('100.00', 'USD'), ['connect' => $connect]));

    expect($captured()['params']['transfer_data'])->toBe(['destination' => 'acct_seller']);
});

it('createIntent SEPARATE charge tags transfer_group and sends a normal platform charge (NO header)', function () {
    [$gateway, $captured] = captureCreate();

    $connect = new ConnectContext(
        accountId: '',
        model: ChargeModel::SeparateTransfer,
        transferGroup: 'grp_9',
    );
    $gateway->createIntent(ctx(Money::of('100.00', 'USD'), ['connect' => $connect]));

    $c = $captured();
    expect($c['params']['transfer_group'])->toBe('grp_9')
        ->and($c['params'])->not->toHaveKey('transfer_data')
        ->and($c['params'])->not->toHaveKey('application_fee_amount')
        ->and($c['opts'])->toBe(['idempotency_key' => 'idem-key-1'])
        ->and($c['opts'])->not->toHaveKey('stripe_account');
});

it('authorize DIRECT charge holds with manual capture + application_fee + the header', function () {
    $captured = null;
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('create')->once()->andReturnUsing(function ($params, $opts) use (&$captured) {
        $captured = ['params' => $params, 'opts' => $opts];

        return PaymentIntent::constructFrom(gwFixture('payment_intent_requires_capture'));
    });
    [$gateway] = makeGateway(['paymentIntents' => $service]);

    $connect = new ConnectContext(
        accountId: 'acct_seller',
        model: ChargeModel::Direct,
        applicationFee: Money::ofMinor(1000, 'USD'),
    );
    $gateway->authorize(ctx(Money::of('100.00', 'USD'), [
        'idempotencyKey' => 'hold-1|a11:acct_seller',
        'connect' => $connect,
    ]));

    expect($captured['params']['capture_method'])->toBe('manual')
        ->and($captured['params']['application_fee_amount'])->toBe(1000)
        ->and($captured['opts'])->toBe(['idempotency_key' => 'hold-1|a11:acct_seller', 'stripe_account' => 'acct_seller']);
});

it('createIntent is BYTE-IDENTICAL on the no-connect path (params + opts unchanged, no connect keys)', function () {
    [$gateway, $captured] = captureCreate();

    // Same call as the very first test, but connect === null: proves the additive
    // branch never perturbs the frozen no-connect path.
    $gateway->createIntent(ctx(
        Money::of('125.00', 'USD'),
        ['customer' => new Customer('cus_123'), 'metadata' => ['order_id' => 7]],
    ));

    $c = $captured();
    expect($c['params']['amount'])->toBe(12500)
        ->and($c['params']['currency'])->toBe('usd')
        ->and($c['params']['customer'])->toBe('cus_123')
        ->and($c['params']['capture_method'])->toBe('automatic')
        ->and($c['params'])->not->toHaveKey('application_fee_amount')
        ->and($c['params'])->not->toHaveKey('transfer_data')
        ->and($c['params'])->not->toHaveKey('on_behalf_of')
        ->and($c['params'])->not->toHaveKey('transfer_group')
        ->and($c['opts'])->toBe(['idempotency_key' => 'idem-key-1'])
        ->and($c['opts'])->not->toHaveKey('stripe_account');
});

it('DIRECT charge does NOT forward transfer_group (the pi_ is on the connected account — NIT)', function () {
    [$gateway, $captured] = captureCreate();

    // ->directTo()->transferGroup() composes a Direct ConnectContext carrying a
    // transferGroup; the driver must NOT forward it on the direct branch (funds are
    // the seller's; the platform never creates a transfer to group here).
    $connect = new ConnectContext(
        accountId: 'acct_seller',
        model: ChargeModel::Direct,
        applicationFee: Money::ofMinor(1000, 'USD'),
        transferGroup: 'grp_1',
    );
    $gateway->createIntent(ctx(Money::of('100.00', 'USD'), [
        'idempotencyKey' => 'ord-1|a11:acct_seller',
        'connect' => $connect,
    ]));

    $c = $captured();
    expect($c['params']['application_fee_amount'])->toBe(1000)
        ->and($c['params'])->not->toHaveKey('transfer_group')
        ->and($c['opts'])->toBe(['idempotency_key' => 'ord-1|a11:acct_seller', 'stripe_account' => 'acct_seller']);
});

// --- v2.0.0 Wave 4.1 (Ruling A): follow-up header replay via the one-shot scope ---

it('capture on a scoped DIRECT hold replays the header AND acct-dimensions the key', function () {
    $captured = null;
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('capture')->once()->andReturnUsing(function ($id, $params, $opts = []) use (&$captured) {
        $captured = $opts;

        return PaymentIntent::constructFrom(gwFixture('payment_intent_succeeded'));
    });
    [$gateway] = makeGateway(['paymentIntents' => $service]);

    $gateway->forConnectedAccount('acct_seller');
    $gateway->capture('pi_3Hold00000000000001', Money::ofMinor(10000, 'USD'));

    expect($captured)->toBe([
        'idempotency_key' => 'cap:acct_seller:pi_3Hold00000000000001:10000',
        'stripe_account' => 'acct_seller',
    ]);
});

it('void on a scoped DIRECT auth replays the header AND acct-dimensions the key', function () {
    $captured = null;
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('cancel')->once()->andReturnUsing(function ($id, $params, $opts = []) use (&$captured) {
        $captured = $opts;

        return PaymentIntent::constructFrom(['id' => 'pi_x', 'object' => 'payment_intent', 'status' => 'canceled', 'currency' => 'usd', 'amount' => 1000]);
    });
    [$gateway] = makeGateway(['paymentIntents' => $service]);

    $gateway->forConnectedAccount('acct_seller');
    $gateway->void('pi_x');

    expect($captured)->toBe(['idempotency_key' => 'void:acct_seller:pi_x', 'stripe_account' => 'acct_seller']);
});

it('legacy refund on a scoped DIRECT charge replays the header AND acct-dimensions the key', function () {
    $captured = null;
    $service = Mockery::mock(RefundService::class);
    $service->shouldReceive('create')->once()->andReturnUsing(function ($params, $opts = []) use (&$captured) {
        $captured = $opts;

        return Refund::constructFrom(gwFixture('refund'));
    });
    [$gateway] = makeGateway(['refunds' => $service]);

    $gateway->forConnectedAccount('acct_seller');
    $gateway->refund('pi_3Success0000000001', Money::ofMinor(5000, 'USD'), 'requested_by_customer');

    expect($captured)->toBe([
        'idempotency_key' => 'refund:acct_seller:pi_3Success0000000001:5000:requested_by_customer',
        'stripe_account' => 'acct_seller',
    ]);
});

it('retrieve on a scoped DIRECT row replays the Stripe-Account header (no key — a read)', function () {
    $captured = null;
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('retrieve')->once()->andReturnUsing(function ($id, $params = [], $opts = []) use (&$captured) {
        $captured = ['params' => $params, 'opts' => $opts];

        return PaymentIntent::constructFrom(gwFixture('payment_intent_succeeded'));
    });
    [$gateway] = makeGateway(['paymentIntents' => $service]);

    $gateway->forConnectedAccount('acct_seller');
    $gateway->retrieve('pi_x');

    expect($captured['opts'])->toBe(['stripe_account' => 'acct_seller'])
        ->and($captured['params'])->toBe(['expand' => ['latest_charge.balance_transaction']]);
});

it('the scope is ONE-SHOT: the second (unarmed) capture sends NO header and the BYTE-IDENTICAL key', function () {
    $captured = [];
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('capture')->twice()->andReturnUsing(function ($id, $params, $opts = []) use (&$captured) {
        $captured[] = $opts;

        return PaymentIntent::constructFrom(gwFixture('payment_intent_succeeded'));
    });
    [$gateway] = makeGateway(['paymentIntents' => $service]);

    $gateway->forConnectedAccount('acct_seller');
    $gateway->capture('pi_x', Money::ofMinor(10000, 'USD'));   // scoped
    $gateway->capture('pi_x', Money::ofMinor(10000, 'USD'));   // no fresh scope

    expect($captured[0])->toBe(['idempotency_key' => 'cap:acct_seller:pi_x:10000', 'stripe_account' => 'acct_seller'])
        ->and($captured[1])->toBe(['idempotency_key' => 'cap:pi_x:10000']);   // BYTE-IDENTICAL no-connect key
});

it('an exception during a scoped op still CLEARS the scope (finally) — the next op sends no header', function () {
    $captured = [];
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('capture')->twice()->andReturnUsing(function ($id, $params, $opts = []) use (&$captured) {
        $captured[] = $opts;

        if (count($captured) === 1) {
            throw CardException::factory('declined', 402, null, null, null, 'card_declined', 'generic_decline');
        }

        return PaymentIntent::constructFrom(gwFixture('payment_intent_succeeded'));
    });
    [$gateway] = makeGateway(['paymentIntents' => $service]);

    $gateway->forConnectedAccount('acct_seller');

    try {
        $gateway->capture('pi_x');
    } catch (PaymentDeclinedException) {
        // expected — the scope must still be cleared by the finally.
    }

    $gateway->capture('pi_x');

    expect($captured[0])->toBe(['idempotency_key' => 'cap:acct_seller:pi_x:full', 'stripe_account' => 'acct_seller'])
        ->and($captured[1])->toBe(['idempotency_key' => 'cap:pi_x:full']);   // scope was NOT stranded by the throw
});

// --- v2.1 MF-6: the `sca` flow param → payment_method_options.card.request_three_d_secure ---

it('sca => any forces request_three_d_secure = any on the PaymentIntent payload', function () {
    $captured = null;
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('create')
        ->once()
        ->andReturnUsing(function ($params, $opts) use (&$captured) {
            $captured = $params;

            return PaymentIntent::constructFrom(gwFixture('payment_intent_succeeded'));
        });

    [$gateway] = makeGateway(['paymentIntents' => $service]);

    $gateway->createIntent(ctx(Money::of('125.00', 'USD'), ['params' => ['sca' => 'any']]));

    expect($captured['payment_method_options'])->toBe(['card' => ['request_three_d_secure' => 'any']]);
});

it('an absent sca param omits payment_method_options entirely (Stripe automatic default)', function () {
    $captured = null;
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('create')
        ->once()
        ->andReturnUsing(function ($params, $opts) use (&$captured) {
            $captured = $params;

            return PaymentIntent::constructFrom(gwFixture('payment_intent_succeeded'));
        });

    [$gateway] = makeGateway(['paymentIntents' => $service]);

    $gateway->createIntent(ctx(Money::of('125.00', 'USD')));

    expect($captured)->not->toHaveKey('payment_method_options');
});

it('sca => required omits payment_method_options (only any is wired)', function () {
    $captured = null;
    $service = Mockery::mock(PaymentIntentService::class);
    $service->shouldReceive('create')
        ->once()
        ->andReturnUsing(function ($params, $opts) use (&$captured) {
            $captured = $params;

            return PaymentIntent::constructFrom(gwFixture('payment_intent_succeeded'));
        });

    [$gateway] = makeGateway(['paymentIntents' => $service]);

    $gateway->createIntent(ctx(Money::of('125.00', 'USD'), ['params' => ['sca' => 'required']]));

    expect($captured)->not->toHaveKey('payment_method_options');
});

it('sca => any is honored on the SetupIntent payload too (save_card symmetry)', function () {
    $captured = null;
    $service = Mockery::mock(SetupIntentService::class);
    $service->shouldReceive('create')
        ->once()
        ->andReturnUsing(function ($params, $opts) use (&$captured) {
            $captured = $params;

            return SetupIntent::constructFrom(['id' => 'seti_1', 'object' => 'setup_intent', 'status' => 'requires_payment_method']);
        });

    [$gateway] = makeGateway(['setupIntents' => $service]);

    $gateway->createSetupIntent(ctx(Money::ofMinor(0, 'USD'), ['params' => ['sca' => 'any']]));

    expect($captured['payment_method_options'])->toBe(['card' => ['request_three_d_secure' => 'any']]);
});
