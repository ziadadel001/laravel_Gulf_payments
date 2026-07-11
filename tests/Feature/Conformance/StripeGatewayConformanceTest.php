<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Feature\Conformance;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Data\ConnectAccountRequest;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\RefundRequest;
use Gulf\Payments\Data\TransferRequest;
use Gulf\Payments\Enums\AccountType;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Enums\RefundReason;
use Gulf\Payments\Enums\RefundStatus;
use Gulf\Payments\Gateways\Stripe\StripeConfig;
use Gulf\Payments\Gateways\Stripe\StripeErrorMapper;
use Gulf\Payments\Gateways\Stripe\StripeGateway;
use Gulf\Payments\Gateways\Stripe\StripeStatusMapper;
use Gulf\Payments\Testing\DriverConformanceTest;
use Stripe\Account as StripeAccount;
use Stripe\Checkout\Session as CheckoutSession;
use Stripe\PaymentIntent;
use Stripe\Payout as StripePayout;
use Stripe\Refund;
use Stripe\SetupIntent;
use Stripe\StripeClient;
use Stripe\Transfer as StripeTransfer;

/**
 * The REAL-driver conformance run (WAVE4_BRIEF.md item A), entirely
 * network-free via a stubbed StripeClient (the same double-by-__get()
 * override pattern StripeGatewayTest uses — Stripe's service factories
 * resolve through a magic __get(), so a Mockery mock of the client itself
 * leaks into real SDK service objects that then attempt a live request).
 *
 * The second webhookFixtures() entry (createCheckoutSession, no
 * payment_intent yet) reproduces WAVE3_AUDIT.txt follow-up #1 verbatim: a
 * payment-mode Checkout Session has NO payment_intent at creation, so the row
 * is keyed on its own `cs_...` id. test_reference_round_trip_is_matchable_by_
 * parse_webhook() for that fixture depends on StripeWebhookParser falling back
 * to the session's own id when payment_intent is absent — this is the exact
 * assertion the brief calls "CRITICAL ... the assertion that would have
 * caught follow-up #1". Per WAVE4_BRIEF.md this file's pass/fail is gated on
 * that parser fix landing: "for your own self-verify run the kit against
 * FakeGatewayDriver (self-contained); the integrator verifies Stripe
 * conformance at the gate." If this test ever regresses to failing here, it
 * means that parser fallback broke — treat it as a release blocker, not a
 * flaky test.
 */
final class StripeGatewayConformanceTest extends DriverConformanceTest
{
    private const WEBHOOK_SECRET = 'whsec_conformance_test_secret_0000';

    private const CONNECT_WEBHOOK_SECRET = 'whsec_conformance_connect_secret_0';

    /**
     * Wave 4.1 (Ruling A): the Stripe-Account header the retrieve service double
     * last observed in its request opts — read by observeScopedOp() to prove the
     * one-shot connected-account scope round-trips through the real driver.
     */
    private ?string $observedRetrieveAccount = null;

    protected function makeDriver(): GatewayDriver
    {
        $paymentIntents = $this->serviceDouble([
            'create' => function (array $params, array $opts = []): PaymentIntent {
                $fixture = ($params['capture_method'] ?? null) === 'manual'
                    ? $this->fixture('payment_intent_requires_capture')
                    : $this->fixture('payment_intent_succeeded');

                return PaymentIntent::constructFrom($fixture);
            },
            'capture' => fn (string $id, array $params = [], array $opts = []): PaymentIntent => PaymentIntent::constructFrom($this->fixture('payment_intent_succeeded')),
            'cancel' => fn (string $id, array $params = [], array $opts = []): PaymentIntent => PaymentIntent::constructFrom([
                'id' => $id, 'object' => 'payment_intent', 'status' => 'canceled', 'currency' => 'usd', 'amount' => 1000,
            ]),
            'retrieve' => function (string $id, array $params = [], array $opts = []): PaymentIntent {
                // Wave 4.1 (Ruling A): record the Stripe-Account header the driver
                // replayed from the one-shot scope (null on the platform path).
                $this->observedRetrieveAccount = is_string($opts['stripe_account'] ?? null) ? $opts['stripe_account'] : null;

                return PaymentIntent::constructFrom($this->fixture('payment_intent_succeeded'));
            },
        ]);

        $sessions = $this->serviceDouble([
            'create' => fn (array $params, array $opts = []): CheckoutSession => CheckoutSession::constructFrom($this->checkoutSessionNoPaymentIntentFixture()),
        ]);

        $refunds = $this->serviceDouble([
            'create' => fn (array $params, array $opts = []): Refund => Refund::constructFrom($this->fixture('refund')),
        ]);

        $setupIntents = $this->serviceDouble([
            'create' => fn (array $params, array $opts = []): SetupIntent => SetupIntent::constructFrom([
                'id' => 'seti_test_conformance_0001',
                'object' => 'setup_intent',
                'status' => 'succeeded',
                'client_secret' => 'seti_test_conformance_0001_secret',
                'payment_method' => 'pm_test_conformance_0001',
            ]),
        ]);

        $accounts = $this->serviceDouble([
            'create' => fn (array $params, array $opts = []): StripeAccount => StripeAccount::constructFrom([
                'id' => 'acct_test_conformance_0001',
                'object' => 'account',
                'type' => $params['type'] ?? 'express',
                'charges_enabled' => false,
                'payouts_enabled' => false,
                'details_submitted' => false,
            ]),
        ]);

        // v2.1 (MF-7): the transfers double mints a deterministic tr_ so the
        // money-movement round-trip fixture can build a transfer.created event from
        // the id createTransfer() ACTUALLY produced.
        $transfers = $this->serviceDouble([
            'create' => fn (array $params, array $opts = []): StripeTransfer => StripeTransfer::constructFrom([
                'id' => 'tr_test_conformance_0001',
                'object' => 'transfer',
                'amount' => 9000,
                'currency' => 'usd',
                'amount_reversed' => 0,
                'destination' => 'acct_test_conformance_0001',
            ]),
        ]);

        // v2.1 (MF-7): the payouts double backs the Payouts capability probe.
        $payouts = $this->serviceDouble([
            'create' => fn (array $params, array $opts = []): StripePayout => StripePayout::constructFrom([
                'id' => 'po_test_conformance_0001',
                'object' => 'payout',
                'amount' => 9000,
                'currency' => 'usd',
                'status' => 'pending',
            ]),
        ]);

        $checkout = new class($sessions)
        {
            public function __construct(public object $sessions) {}
        };

        $client = new class($paymentIntents, $checkout, $refunds, $setupIntents, $accounts, $transfers, $payouts) extends StripeClient
        {
            public function __construct(
                private readonly object $paymentIntentsDouble,
                private readonly object $checkoutDouble,
                private readonly object $refundsDouble,
                private readonly object $setupIntentsDouble,
                private readonly object $accountsDouble,
                private readonly object $transfersDouble,
                private readonly object $payoutsDouble,
            ) {}

            public function __get($name)
            {
                return match ($name) {
                    'paymentIntents' => $this->paymentIntentsDouble,
                    'checkout' => $this->checkoutDouble,
                    'refunds' => $this->refundsDouble,
                    'setupIntents' => $this->setupIntentsDouble,
                    'accounts' => $this->accountsDouble,
                    'transfers' => $this->transfersDouble,
                    'payouts' => $this->payoutsDouble,
                    default => null,
                };
            }
        };

        return new StripeGateway($client, $this->config(), new StripeStatusMapper, new StripeErrorMapper);
    }

    protected function capabilityProbes(): array
    {
        return [
            'CreateIntent' => fn (GatewayDriver $driver) => $driver->createIntent($this->context('probe-create-intent')),
            'HostedCheckout' => fn (GatewayDriver $driver) => $driver->createCheckoutSession($this->context('probe-checkout')),
            'Authorize' => fn (GatewayDriver $driver) => $driver->authorize($this->context('probe-authorize')),
            'Capture' => fn (GatewayDriver $driver) => $driver->capture('pi_conformance_probe'),
            'Void' => fn (GatewayDriver $driver) => $driver->void('pi_conformance_probe'),
            'Refund' => fn (GatewayDriver $driver) => $driver->refund('pi_conformance_probe'),
            'ConnectedAccounts' => fn (GatewayDriver $driver) => $driver->createAccount(new ConnectAccountRequest(type: AccountType::Express)),
            // v2.1 (MF-7, D6-3 fold-in): the Wave-5 money-movement capabilities now
            // have direct 1:1 primitive probes backed by the transfers/payouts doubles.
            'Transfers' => fn (GatewayDriver $driver) => $driver->createTransfer(new TransferRequest(
                amount: Money::ofMinor(9000, 'USD'),
                currency: 'USD',
                destinationAccount: 'acct_test_conformance_0001',
            )),
            'Payouts' => fn (GatewayDriver $driver) => $driver->createPayout('acct_test_conformance_0001', Money::ofMinor(9000, 'USD')),
        ];
    }

    protected function disclaimedCapabilities(): array
    {
        // StripeGateway::supports() is unconditionally true (SPEC §6.1: "the
        // fullest-featured reference driver") — it disclaims nothing.
        return [];
    }

    protected function statusFixtures(): array
    {
        return [
            ['native' => 'requires_payment_method', 'expected' => PaymentStatus::Created],
            ['native' => 'requires_confirmation', 'expected' => PaymentStatus::Created],
            ['native' => 'requires_action', 'expected' => PaymentStatus::RequiresAction],
            ['native' => 'processing', 'expected' => PaymentStatus::Processing],
            ['native' => 'requires_capture', 'expected' => PaymentStatus::RequiresCapture],
            ['native' => 'succeeded', 'expected' => PaymentStatus::Succeeded],
            ['native' => 'canceled', 'expected' => PaymentStatus::Canceled],
        ];
    }

    protected function mapNativeStatus(mixed $native): PaymentStatus
    {
        return (new StripeStatusMapper)->fromPaymentIntentStatus((string) $native);
    }

    protected function unknownNativeStatus(): mixed
    {
        return 'a_status_stripe_has_never_shipped';
    }

    protected function determinismFixtures(): array
    {
        $payload = (string) $this->fixtureJson('event_payment_intent_succeeded');

        return [
            [
                'payload' => $payload,
                'headers' => ['Stripe-Signature' => $this->sign($payload)],
            ],
        ];
    }

    protected function webhookFixtures(): array
    {
        return [
            // The already-working path: createIntent()'s pi_... reference is
            // matched by a payment_intent.succeeded event on the SAME id.
            [
                'initiator' => 'createIntent',
                'context' => $this->context('conformance-roundtrip-intent'),
                'payload' => fn (string $ref): string => (string) json_encode([
                    'id' => 'evt_conformance_'.substr(md5($ref), 0, 12),
                    'object' => 'event',
                    'type' => 'payment_intent.succeeded',
                    'created' => 1700000000,
                    'data' => ['object' => [
                        'id' => $ref,
                        'object' => 'payment_intent',
                        'amount' => 12500,
                        'amount_received' => 12500,
                        'currency' => 'usd',
                        'status' => 'succeeded',
                    ]],
                ]),
                'headers' => fn (string $payload): array => ['Stripe-Signature' => $this->sign($payload)],
            ],
            // WAVE3_AUDIT.txt follow-up #1: a payment-mode Checkout Session has
            // NO payment_intent at creation, so createCheckoutSession()/wrap
            // keys the row on the session's own cs_... id. This fixture proves
            // that checkout.session.completed (payment_intent still null) is
            // matchable back to that SAME cs_... reference — the exact
            // round-trip the Wave-3 bug violated. PASSES once the parser falls
            // back to the session id when payment_intent is absent.
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-roundtrip-checkout-no-pi'),
                'payload' => fn (string $ref): string => (string) json_encode([
                    'id' => 'evt_conformance_cs_'.substr(md5($ref), 0, 12),
                    'object' => 'event',
                    'type' => 'checkout.session.completed',
                    'created' => 1700000000,
                    'data' => ['object' => [
                        'id' => $ref,
                        'object' => 'checkout.session',
                        'status' => 'complete',
                        'payment_intent' => null,
                        'currency' => 'usd',
                    ]],
                ]),
                'headers' => fn (string $payload): array => ['Stripe-Signature' => $this->sign($payload)],
            ],
        ];
    }

    protected function refundRoundTripFixtures(): array
    {
        // The refund service double's create() returns the refund.json fixture
        // (payment_intent pi_3Success0000000001, status succeeded), so the
        // RefundDetail must round-trip to that parent pi_ and RefundStatus::Succeeded.
        return [
            [
                'request' => new RefundRequest(
                    paymentIntentReference: 'pi_3Success0000000001',
                    amount: Money::ofMinor(5000, 'USD'),
                    reason: RefundReason::RequestedByCustomer,
                    idempotencyKey: 'refund-roundtrip-stripe',
                ),
                'expectedStatus' => RefundStatus::Succeeded,
                'expectedGatewayReference' => 'pi_3Success0000000001',
            ],
        ];
    }

    protected function setupIntentRoundTripFixtures(): array
    {
        // The setupIntents service double's create() returns a seti_ with id
        // seti_test_conformance_0001; a setup_intent.succeeded event on that SAME
        // id must be matchable by StripeWebhookParser (object.object === 'setup_intent'
        // keys on object.id) — the seti_ REFERENCE ROUND-TRIP for save_card.
        return [
            [
                'context' => $this->context('conformance-roundtrip-seti'),
                'payload' => fn (string $ref): string => (string) json_encode([
                    'id' => 'evt_conformance_seti_'.substr(md5($ref), 0, 12),
                    'object' => 'event',
                    'type' => 'setup_intent.succeeded',
                    'created' => 1700000000,
                    'data' => ['object' => [
                        'id' => $ref,
                        'object' => 'setup_intent',
                        'status' => 'succeeded',
                        'payment_method' => 'pm_test_conformance_0001',
                    ]],
                ]),
                'headers' => fn (string $payload): array => ['Stripe-Signature' => $this->sign($payload)],
            ],
        ];
    }

    protected function connectWebhookFixtures(): array
    {
        // account.updated on the SEPARATE connect stream — signed with the CONNECT
        // secret. parseConnectWebhook must lift connectedAccountId from the event's
        // top-level 'account' (NOT data.object.id, which for deauthorized would be
        // the Application). This is the ONLY producer of a non-null connectedAccountId.
        $payload = (string) json_encode([
            'id' => 'evt_connect_conformance_1',
            'object' => 'event',
            'type' => 'account.updated',
            'account' => 'acct_test_conformance_0001',
            'created' => 1700000000,
            'data' => ['object' => [
                'id' => 'acct_test_conformance_0001',
                'object' => 'account',
                'charges_enabled' => true,
                'payouts_enabled' => true,
            ]],
        ]);

        return [
            [
                'payload' => $payload,
                'headers' => fn (string $p): array => ['Stripe-Signature' => $this->signConnect($p)],
                'expectedAccount' => 'acct_test_conformance_0001',
            ],
        ];
    }

    protected function moneyMovementWebhookFixtures(): array
    {
        // The transfers double's create() mints tr_test_conformance_0001; a
        // transfer.created event on that SAME id must be matchable by
        // StripeWebhookParser (object.object === 'transfer' keys on object.id) — the
        // tr_ REFERENCE ROUND-TRIP for the Wave-5 money-movement side branch.
        return [
            [
                'initiate' => fn (GatewayDriver $driver): GatewayResponse => $driver->createTransfer(new TransferRequest(
                    amount: Money::ofMinor(9000, 'USD'),
                    currency: 'USD',
                    destinationAccount: 'acct_test_conformance_0001',
                    transferGroup: 'grp_conformance',
                )),
                'payload' => fn (string $ref): string => (string) json_encode([
                    'id' => 'evt_conformance_tr_'.substr(md5($ref), 0, 12),
                    'object' => 'event',
                    'type' => 'transfer.created',
                    'created' => 1700000000,
                    'data' => ['object' => [
                        'id' => $ref,
                        'object' => 'transfer',
                        'amount' => 9000,
                        'currency' => 'usd',
                        'amount_reversed' => 0,
                        'destination' => 'acct_test_conformance_0001',
                    ]],
                ]),
                'headers' => fn (string $payload): array => ['Stripe-Signature' => $this->sign($payload)],
            ],
        ];
    }

    protected function observeScopedOp(): ?\Closure
    {
        // retrieve() consumes the driver's one-shot scope and replays it as the
        // Stripe-Account header, which the retrieve double records into
        // $observedRetrieveAccount — proving the real driver's scope round-trip.
        return function (GatewayDriver $driver): ?string {
            $this->observedRetrieveAccount = null;
            $driver->retrieve('pi_scope_probe');

            return $this->observedRetrieveAccount;
        };
    }

    /**
     * @param  array<string, callable>  $handlers  method name => callable
     */
    private function serviceDouble(array $handlers): object
    {
        return new class($handlers)
        {
            /** @param array<string, callable> $handlers */
            public function __construct(private array $handlers) {}

            public function __call(string $name, array $args): mixed
            {
                if (! isset($this->handlers[$name])) {
                    throw new \RuntimeException("Unhandled Stripe service double call: {$name}");
                }

                return ($this->handlers[$name])(...$args);
            }
        };
    }

    private function context(string $idempotencyKey): FlowContext
    {
        return new FlowContext(
            amount: Money::of('10.00', 'USD'),
            idempotencyKey: $idempotencyKey,
        );
    }

    private function config(): StripeConfig
    {
        return new StripeConfig(
            secret: 'sk_test_conformance',
            publishable: null,
            webhookSecret: self::WEBHOOK_SECRET,
            apiVersion: StripeGateway::API_VERSION,
            timeout: 30,
            connectWebhookSecret: self::CONNECT_WEBHOOK_SECRET,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(string $name): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($this->fixtureJson($name), true);

        return $decoded;
    }

    private function fixtureJson(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/../../Fixtures/stripe/'.$name.'.json');
    }

    /**
     * A checkout.session Stripe object as returned by the SDK for a
     * payment-mode session with NO payment_intent yet (WAVE3_AUDIT.txt follow-up #1).
     *
     * @return array<string, mixed>
     */
    private function checkoutSessionNoPaymentIntentFixture(): array
    {
        return [
            'id' => 'cs_test_conformance_0001',
            'object' => 'checkout.session',
            'status' => 'open',
            'mode' => 'payment',
            'currency' => 'usd',
            'payment_intent' => null,
            'url' => 'https://checkout.stripe.com/c/pay/cs_test_conformance_0001',
            'expires_at' => 1893456000,
        ];
    }

    /**
     * A valid Stripe-Signature header value for $payload: "t=<ts>,v1=<hmac>".
     */
    private function sign(string $payload, ?int $timestamp = null): string
    {
        // The tolerance check compares the signature header's OWN timestamp
        // against wall-clock now — it never inspects the payload body's
        // "created" field — so this must default to the current time, not a
        // fixed value (a fixed-past timestamp would fail
        // WebhookSignatureException's tolerance-window check regardless of
        // the fixture content).
        $timestamp ??= time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, self::WEBHOOK_SECRET);

        return "t={$timestamp},v1={$signature}";
    }

    /**
     * A valid Stripe-Signature header value for $payload against the CONNECT
     * signing secret (parseConnectWebhook verifies against this, never the main
     * webhook secret).
     */
    private function signConnect(string $payload, ?int $timestamp = null): string
    {
        $timestamp ??= time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, self::CONNECT_WEBHOOK_SECRET);

        return "t={$timestamp},v1={$signature}";
    }
}
