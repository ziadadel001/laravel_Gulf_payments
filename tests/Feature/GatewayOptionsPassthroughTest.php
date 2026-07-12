<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\HostedCheckoutFlow;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Gateways\Stripe\StripeConfig;
use Gulf\Payments\Gateways\Stripe\StripeErrorMapper;
use Gulf\Payments\Gateways\Stripe\StripeGateway;
use Gulf\Payments\Gateways\Stripe\StripeStatusMapper;
use Stripe\Checkout\Session as CheckoutSession;
use Stripe\PaymentIntent;
use Stripe\StripeClient;

/**
 * v2.1 END-TO-END coverage for the zero-code passthrough seams. These drive the
 * REAL StripeGateway (backed by a network-free capturing StripeClient stub)
 * through the PUBLIC facade path — Payments::flow()->charge()->execute() —
 * exactly as a zero-code integrator would, and assert the option reached the
 * Stripe PaymentIntent / Checkout Session payload:
 *
 *   - B-1: `gateway_options` set config-only ('payments.flows.<name>.params.
 *     gateway_options') AND via the builder ->withGatewayOptions() both reach the
 *     driver payload (PaymentManager::buildContext folds them into
 *     FlowContext::$gatewayOptions, which the driver merges into the payload);
 *     the builder wins on a key conflict.
 *   - MF-6: the config-declared `sca => 'any'` flow param produces
 *     payment_method_options.card.request_three_d_secure = 'any' in the
 *     PaymentIntent payload, and an absent `sca` omits it entirely.
 *
 * StripeGatewayTest.php covers these at the gateway boundary directly; this file
 * is the disjoint END-TO-END proof that the CONFIG/BUILDER surfaces actually
 * thread through PaymentManager to that boundary.
 */
beforeEach(function (): void {
    // A shared holder the service doubles capture the outbound Stripe params into.
    $this->captured = new stdClass;
    $this->captured->pi = null;
    $this->captured->session = null;

    $captured = $this->captured;

    $paymentIntents = new class($captured)
    {
        public function __construct(private object $captured) {}

        /**
         * @param  array<string, mixed>  $params
         * @param  array<string, mixed>  $opts
         */
        public function create(array $params, array $opts = []): PaymentIntent
        {
            $this->captured->pi = $params;

            return PaymentIntent::constructFrom([
                'id' => 'pi_e2e_0001',
                'object' => 'payment_intent',
                'status' => 'succeeded',
                'currency' => 'usd',
                'amount' => 12500,
                'amount_received' => 12500,
            ]);
        }
    };

    $sessions = new class($captured)
    {
        public function __construct(private object $captured) {}

        /**
         * @param  array<string, mixed>  $params
         * @param  array<string, mixed>  $opts
         */
        public function create(array $params, array $opts = []): CheckoutSession
        {
            $this->captured->session = $params;

            return CheckoutSession::constructFrom([
                'id' => 'cs_e2e_0001',
                'object' => 'checkout.session',
                'status' => 'open',
                'mode' => 'payment',
                'currency' => 'usd',
                'payment_intent' => 'pi_e2e_link_0001',
                'url' => 'https://checkout.stripe.com/c/pay/cs_e2e_0001',
                'expires_at' => 1893456000,
            ]);
        }
    };

    $checkout = new class($sessions)
    {
        public object $sessions;

        public function __construct(object $sessions)
        {
            $this->sessions = $sessions;
        }
    };

    $client = new class($paymentIntents, $checkout) extends StripeClient
    {
        public function __construct(
            private readonly object $paymentIntentsDouble,
            private readonly object $checkoutDouble,
        ) {}

        public function __get($name)
        {
            return match ($name) {
                'paymentIntents' => $this->paymentIntentsDouble,
                'checkout' => $this->checkoutDouble,
                default => null,
            };
        }
    };

    $gateway = new StripeGateway(
        $client,
        new StripeConfig(
            secret: 'sk_test_x',
            publishable: 'pk_test_x',
            webhookSecret: 'whsec_x',
            apiVersion: StripeGateway::API_VERSION,
            timeout: 30,
        ),
        new StripeStatusMapper,
        new StripeErrorMapper,
    );

    config()->set('payments.gateways.stripe_e2e', ['driver' => StripeGateway::class]);
    Payments::extend('stripe_e2e', fn () => $gateway);

    $this->app->make(GatewayManager::class)
        ->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class)
        ->registerFlow(HostedCheckoutFlow::name(), HostedCheckoutFlow::class);
});

function e2ePayNow(): void
{
    config()->set('payments.flows.pay_now.gateway', 'stripe_e2e');
    config()->set('payments.flows.pay_now.strategy', 'payment_intent');
}

// --- B-1: gateway_options passthrough (PaymentIntent) -----------------------

it('B-1 config-only gateway_options reach the PaymentIntent payload', function (): void {
    e2ePayNow();
    config()->set('payments.flows.pay_now.params.gateway_options', [
        'statement_descriptor' => 'ACME STORE',
        'receipt_email' => 'buyer@example.test',
    ]);

    Payments::flow('pay_now')
        ->charge(Money::of('125.00', 'USD'))
        ->idempotencyKey('b1-config')
        ->execute();

    expect($this->captured->pi['statement_descriptor'])->toBe('ACME STORE')
        ->and($this->captured->pi['receipt_email'])->toBe('buyer@example.test');
});

it('B-1 builder withGatewayOptions() reach the PaymentIntent payload', function (): void {
    e2ePayNow();

    Payments::flow('pay_now')
        ->charge(Money::of('125.00', 'USD'))
        ->withGatewayOptions(['statement_descriptor' => 'BUILDER DESC'])
        ->idempotencyKey('b1-builder')
        ->execute();

    expect($this->captured->pi['statement_descriptor'])->toBe('BUILDER DESC');
});

it('B-1 the builder wins over config on a conflicting gateway_options key', function (): void {
    e2ePayNow();
    config()->set('payments.flows.pay_now.params.gateway_options', [
        'statement_descriptor' => 'CONFIG DESC',
        'receipt_email' => 'config@example.test',
    ]);

    Payments::flow('pay_now')
        ->charge(Money::of('125.00', 'USD'))
        ->withGatewayOptions(['statement_descriptor' => 'BUILDER WINS'])
        ->idempotencyKey('b1-merge')
        ->execute();

    // Builder overrides the conflicting key; the non-conflicting config key survives.
    expect($this->captured->pi['statement_descriptor'])->toBe('BUILDER WINS')
        ->and($this->captured->pi['receipt_email'])->toBe('config@example.test');
});

it('B-1 leaves the payload untouched when no gateway_options are set', function (): void {
    e2ePayNow();

    Payments::flow('pay_now')
        ->charge(Money::of('125.00', 'USD'))
        ->idempotencyKey('b1-none')
        ->execute();

    expect($this->captured->pi)
        ->not->toHaveKey('statement_descriptor')
        ->not->toHaveKey('gateway_options');
});

// --- B-1: gateway_options passthrough (Checkout Session) --------------------

it('B-1 config-only gateway_options reach the Checkout Session payload', function (): void {
    config()->set('payments.flows.pay_link', [
        'gateway' => 'stripe_e2e',
        'strategy' => 'hosted_checkout',
        'params' => [
            'mode' => 'payment',
            'success_url' => 'https://shop.test/ok',
            'cancel_url' => 'https://shop.test/no',
            'gateway_options' => [
                'customer_email' => 'buyer@example.test',
                'allow_promotion_codes' => true,
            ],
        ],
    ]);

    Payments::flow('pay_link')
        ->charge(Money::of('20.00', 'USD'))
        ->idempotencyKey('b1-link')
        ->execute();

    expect($this->captured->session['customer_email'])->toBe('buyer@example.test')
        ->and($this->captured->session['allow_promotion_codes'])->toBeTrue();
});

// --- MF-6: the `sca` flow param → request_three_d_secure --------------------

it('MF-6 sca => any produces request_three_d_secure on the PaymentIntent payload (config-only)', function (): void {
    e2ePayNow();
    config()->set('payments.flows.pay_now.params.sca', 'any');

    Payments::flow('pay_now')
        ->charge(Money::of('125.00', 'USD'))
        ->idempotencyKey('mf6-any')
        ->execute();

    expect($this->captured->pi['payment_method_options'])->toBe(['card' => ['request_three_d_secure' => 'any']]);
});

it('MF-6 an absent sca omits payment_method_options entirely', function (): void {
    e2ePayNow();

    Payments::flow('pay_now')
        ->charge(Money::of('125.00', 'USD'))
        ->idempotencyKey('mf6-absent')
        ->execute();

    expect($this->captured->pi)->not->toHaveKey('payment_method_options');
});
