<?php

declare(strict_types=1);

use Gulf\Payments\Data\Address;
use Gulf\Payments\Data\CustomerProfile;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Gateways\Stripe\StripeConfig;
use Gulf\Payments\Gateways\Stripe\StripeErrorMapper;
use Gulf\Payments\Gateways\Stripe\StripeGateway;
use Gulf\Payments\Gateways\Stripe\StripeStatusMapper;
use Stripe\Customer as StripeCustomer;
use Stripe\PaymentMethod as StripePaymentMethod;
use Stripe\SetupIntent;
use Stripe\StripeClient;

/**
 * The v2.0.0 Wave 2 Stripe customer/vault/SetupIntent mapping, exercised
 * network-free via anonymous service doubles (the same __get / __call pattern
 * StripeGatewayTest and the conformance run use — a Mockery client leaks into
 * live SDK service factories).
 *
 * @param  array<string, callable>  $handlers
 */
function custServiceDouble(array $handlers): object
{
    return new class($handlers)
    {
        /** @param array<string, callable> $handlers */
        public function __construct(private array $handlers) {}

        public function __call(string $name, array $args): mixed
        {
            if (! isset($this->handlers[$name])) {
                throw new RuntimeException("Unhandled Stripe service double call: {$name}");
            }

            return ($this->handlers[$name])(...$args);
        }
    };
}

/**
 * @param  array<string, object>  $services
 */
function custGateway(array $services): StripeGateway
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

    return new StripeGateway(
        $client,
        new StripeConfig(secret: 'sk_test', publishable: null, webhookSecret: 'whsec', apiVersion: StripeGateway::API_VERSION, timeout: 30),
        new StripeStatusMapper,
        new StripeErrorMapper,
    );
}

it('maps a CustomerProfile onto Stripe customers->create params and threads the pkg_idem idempotency key', function (): void {
    $captured = ['params' => null, 'opts' => null];

    $gateway = custGateway([
        'customers' => custServiceDouble([
            'create' => function (array $params, array $opts = []) use (&$captured): StripeCustomer {
                $captured['params'] = $params;
                $captured['opts'] = $opts;

                return StripeCustomer::constructFrom([
                    'id' => 'cus_new_1', 'object' => 'customer', 'email' => 'a@example.test',
                    'name' => 'Amina', 'phone' => '+965',
                    'invoice_settings' => ['default_payment_method' => 'pm_def'],
                ]);
            },
        ]),
    ]);

    $result = $gateway->createCustomer(new CustomerProfile(
        email: 'a@example.test',
        name: 'Amina',
        phone: '+965',
        address: new Address(line1: '1 St', city: 'Kuwait City', postalCode: '10000', country: 'KW'),
        preferredLocales: ['ar'],
        defaultPaymentMethod: 'pm_def',
        metadata: ['pkg_idem' => 'idem-cust-1', 'tier' => 'gold'],
    ));

    expect($result->reference)->toBe('cus_new_1')
        ->and($result->email)->toBe('a@example.test')
        ->and($result->defaultPaymentMethod)->toBe('pm_def')
        ->and($captured['params']['email'])->toBe('a@example.test')
        ->and($captured['params']['address'])->toBe(['line1' => '1 St', 'city' => 'Kuwait City', 'postal_code' => '10000', 'country' => 'KW'])
        ->and($captured['params']['preferred_locales'])->toBe(['ar'])
        ->and($captured['params']['invoice_settings'])->toBe(['default_payment_method' => 'pm_def'])
        ->and($captured['params']['metadata'])->toBe(['pkg_idem' => 'idem-cust-1', 'tier' => 'gold'])
        ->and($captured['opts'])->toBe(['idempotency_key' => 'idem-cust-1']);
});

it('surfaces the deleted projection from customers->delete', function (): void {
    $gateway = custGateway([
        'customers' => custServiceDouble([
            'delete' => fn (string $id, array $params = []): StripeCustomer => StripeCustomer::constructFrom(['id' => $id, 'object' => 'customer', 'deleted' => true]),
        ]),
    ]);

    $result = $gateway->deleteCustomer('cus_del');

    expect($result->reference)->toBe('cus_del')->and($result->deleted)->toBeTrue();
});

it('retrievePaymentMethod surfaces brand/last4/exp/fingerprint (closes vault-null caveat #2)', function (): void {
    $gateway = custGateway([
        'paymentMethods' => custServiceDouble([
            'retrieve' => fn (string $id, array $params = []): StripePaymentMethod => StripePaymentMethod::constructFrom([
                'id' => $id, 'object' => 'payment_method', 'type' => 'card', 'customer' => 'cus_1',
                'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030, 'fingerprint' => 'fp_abc'],
            ]),
        ]),
    ]);

    $pm = $gateway->retrievePaymentMethod('pm_1');

    expect($pm->reference)->toBe('pm_1')
        ->and($pm->type)->toBe('card')
        ->and($pm->brand)->toBe('visa')
        ->and($pm->last4)->toBe('4242')
        ->and($pm->expMonth)->toBe(12)
        ->and($pm->expYear)->toBe(2030)
        ->and($pm->fingerprint)->toBe('fp_abc')
        ->and($pm->customerReference)->toBe('cus_1');
});

it('setDefaultPaymentMethod updates invoice_settings.default_payment_method (Fable change 5)', function (): void {
    $captured = null;

    $gateway = custGateway([
        'customers' => custServiceDouble([
            'update' => function (string $id, array $params, array $opts = []) use (&$captured): StripeCustomer {
                $captured = $params;

                return StripeCustomer::constructFrom(['id' => $id, 'object' => 'customer', 'invoice_settings' => ['default_payment_method' => 'pm_default']]);
            },
        ]),
    ]);

    $result = $gateway->setDefaultPaymentMethod('cus_1', 'pm_default');

    expect($result->defaultPaymentMethod)->toBe('pm_default')
        ->and($captured)->toBe(['invoice_settings' => ['default_payment_method' => 'pm_default']]);
});

it('createSetupIntent wraps a seti_ with a RedirectAction and maps the status', function (): void {
    $gateway = custGateway([
        'setupIntents' => custServiceDouble([
            'create' => fn (array $params, array $opts = []): SetupIntent => SetupIntent::constructFrom([
                'id' => 'seti_1', 'object' => 'setup_intent', 'status' => 'requires_action',
                'client_secret' => 'seti_1_secret',
                'next_action' => ['type' => 'redirect_to_url', 'redirect_to_url' => ['url' => 'https://3ds.test/x']],
            ]),
        ]),
    ]);

    $response = $gateway->createSetupIntent(new FlowContext(amount: Money::ofMinor(0, 'USD'), idempotencyKey: 'seti-idem'));

    expect($response->gatewayReference())->toBe('seti_1')
        ->and($response->status())->toBe(PaymentStatus::RequiresAction)
        ->and($response->action())->not->toBeNull()
        ->and($response->action()->url)->toBe('https://3ds.test/x')
        ->and($response->action()->clientSecret)->toBe('seti_1_secret');
});

it('rejects a non-null connectedAccountId on any customer op (PLATFORM-ONLY, v2.0.0)', function (): void {
    $gateway = custGateway([]);

    expect(fn () => $gateway->createCustomer(new CustomerProfile(email: 'x@example.test'), 'acct_connected'))
        ->toThrow(GatewayConfigurationException::class);

    expect(fn () => $gateway->retrievePaymentMethod('pm_1', 'acct_connected'))
        ->toThrow(GatewayConfigurationException::class);

    expect(fn () => $gateway->setDefaultPaymentMethod('cus_1', 'pm_1', 'acct_connected'))
        ->toThrow(GatewayConfigurationException::class);
});
