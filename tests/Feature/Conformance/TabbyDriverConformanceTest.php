<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Feature\Conformance;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Contracts\PaymentRepository;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Gateways\Tabby\TabbyConfig;
use Gulf\Payments\Gateways\Tabby\TabbyErrorMapper;
use Gulf\Payments\Gateways\Tabby\TabbyGateway;
use Gulf\Payments\Gateways\Tabby\TabbyStatusMapper;
use Gulf\Payments\Gateways\Tabby\TabbyWebhookParser;
use Gulf\Payments\Testing\DriverConformanceTest;
use Illuminate\Support\Facades\Http;

/**
 * The REAL Tabby-driver conformance run (DESIGN §9), entirely network-free via
 * Laravel's Http::fake() (there is no SDK to stub). It exercises the pieces unique
 * to Tabby relative to Stripe/Paymob/MyFatoorah:
 *
 *  - the DISCLAIM half of the capability-honesty assertion actually RUNS —
 *    CreateIntent / Authorize are honestly false AND their primitives throw
 *    UnsupportedCapability (Tabby has no server authorize()/intent primitive; the
 *    AUTHORIZED landing is a transitioner concern the webhook reports);
 *  - BOTH status casings (webhook lowercase `authorized` + REST UPPERCASE
 *    `AUTHORIZED`) through one {status, captures, refunds} native shape, plus the
 *    three CLOSED disambiguations (Succeeded / Canceled / Refunded);
 *  - the SINGLE-AXIS reference round-trip: the row is keyed on payment.id at
 *    initiation and every channel's canonical reference IS that payment.id, so the
 *    round-trip is the strict canonical-equality degenerate ([] alternates);
 *  - the RETRIEVE-BASED return+webhook eventId COLLAPSE (Assertion 5b): the browser
 *    return recovers payment.id from the ledger (a faked read-only PaymentRepository)
 *    and its integrity signal is a server-side GET /payments/{id}, and the §5b
 *    fixed-sentinel dedupe key makes it synthesize the SAME eventId as the webhook.
 */
final class TabbyDriverConformanceTest extends DriverConformanceTest
{
    private const WEBHOOK_SECRET = 'tabby_conformance_secret_000001';

    private const SECRET_KEY = 'sk_test_conformance';

    private const MERCHANT_CODE = 'ae_store_conformance';

    /** The payment.id the faked /checkout echoes — the single ledger key (DESIGN §4). */
    private const PAYMENT_ID = 'a1b2c3d4-0000-4000-8000-000000000001';

    protected function makeDriver(): GatewayDriver
    {
        // Canned Tabby responses for every endpoint the probes / fixtures touch. The
        // MORE SPECIFIC capture/refund/close patterns MUST precede the generic
        // payments/* retrieve pattern (Http::fake matches the first pattern).
        Http::fake([
            '*/api/v2/checkout' => Http::response($this->checkoutResponse(), 200),
            '*/api/v2/payments/*/captures' => Http::response($this->captureResponse(), 200),
            '*/api/v2/payments/*/refunds' => Http::response($this->refundResponse(), 200),
            '*/api/v2/payments/*/close' => Http::response([], 200),
            '*/api/v2/payments/*' => Http::response($this->retrieveResponse(), 200),
        ]);

        $config = $this->config();
        $status = new TabbyStatusMapper;

        return new TabbyGateway(
            $config,
            $status,
            new TabbyErrorMapper,
            new TabbyWebhookParser($config, $status),
            $this->repository(),
        );
    }

    protected function capabilityProbes(): array
    {
        return [
            'HostedCheckout' => fn (GatewayDriver $driver) => $driver->createCheckoutSession($this->context('probe-checkout')),
            'Capture' => fn (GatewayDriver $driver) => $driver->capture('pay-uuid'),
            'Void' => fn (GatewayDriver $driver) => $driver->void('pay-uuid'),
            // Explicit amount keeps this one POST (no remaining-refund resolution).
            'Refund' => fn (GatewayDriver $driver) => $driver->refund('pay-uuid', Money::of('1.000', 'KWD')),
            // The disclaim half — supports() is false AND the primitive must throw.
            'CreateIntent' => fn (GatewayDriver $driver) => $driver->createIntent($this->context('probe-create-intent')),
            'Authorize' => fn (GatewayDriver $driver) => $driver->authorize($this->context('probe-authorize')),
        ];
    }

    protected function disclaimedCapabilities(): array
    {
        // Tabby has no server authorize()/intent primitive (DESIGN §2) — both honest false.
        return ['CreateIntent', 'Authorize'];
    }

    protected function statusFixtures(): array
    {
        // BOTH casings + the three CLOSED disambiguations, all off the one payment shape.
        return [
            ['native' => ['status' => 'authorized'], 'expected' => PaymentStatus::RequiresCapture],
            ['native' => ['status' => 'AUTHORIZED'], 'expected' => PaymentStatus::RequiresCapture],
            ['native' => ['status' => 'rejected'], 'expected' => PaymentStatus::Failed],
            ['native' => ['status' => 'REJECTED'], 'expected' => PaymentStatus::Failed],
            ['native' => ['status' => 'expired'], 'expected' => PaymentStatus::Expired],
            ['native' => ['status' => 'closed', 'currency' => 'SAR', 'captures' => [['amount' => '300.00']]], 'expected' => PaymentStatus::Succeeded],
            ['native' => ['status' => 'CLOSED', 'currency' => 'SAR'], 'expected' => PaymentStatus::Canceled],
            ['native' => ['status' => 'closed', 'currency' => 'SAR', 'captures' => [['amount' => '300.00']], 'refunds' => [['amount' => '100.00']]], 'expected' => PaymentStatus::Refunded],
        ];
    }

    protected function mapNativeStatus(mixed $native): PaymentStatus
    {
        $shape = is_array($native) ? $native : [];

        return (new TabbyStatusMapper)->fromPayment($shape);
    }

    protected function unknownNativeStatus(): mixed
    {
        // A payment status Tabby never emits.
        return ['status' => 'TOTALLY_BOGUS'];
    }

    protected function determinismFixtures(): array
    {
        $payload = $this->authorizedPayload(self::PAYMENT_ID);

        return [
            ['payload' => $payload, 'headers' => $this->staticHeaders()],
        ];
    }

    protected function webhookFixtures(): array
    {
        // Single-axis round-trip: createCheckoutSession keys the row on payment.id; a
        // webhook whose top-level `id` IS that payment.id round-trips it directly
        // (alternateReferences === [] → strict canonical equality).
        return [
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-roundtrip'),
                'payload' => fn (string $ref): string => $this->authorizedPayload($ref),
                'headers' => $this->staticHeaders(),
            ],
        ];
    }

    protected function returnFixtures(): array
    {
        // The RETRIEVE-BASED collapse (Assertion 5b): the webhook side carries the static
        // header; the return side carries only the baked tabby_ref, and the faked
        // repository + faked GET /payments/{id} resolve the SAME payment.id + authorized
        // state, so both channels synthesize the IDENTICAL eventId (payment.id +
        // "requires_capture" + fixed sentinel).
        return [
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-collapse'),
                'webhook' => [
                    'payload' => fn (string $ref): string => $this->authorizedPayload($ref),
                    'headers' => $this->staticHeaders(),
                ],
                'return' => [
                    'query' => fn (string $ref): array => ['tabby_ref' => 'conformance-collapse'],
                    'headers' => [],
                ],
            ],
        ];
    }

    private function context(string $idempotencyKey): FlowContext
    {
        return new FlowContext(
            amount: Money::of('1.000', 'KWD'),
            idempotencyKey: $idempotencyKey,
        );
    }

    private function config(): TabbyConfig
    {
        return TabbyConfig::fromArray([
            'secret_key' => self::SECRET_KEY,
            'merchant_code' => self::MERCHANT_CODE,
            'webhook_secret' => self::WEBHOOK_SECRET,
            'base_url' => 'https://api.tabby.ai',
        ]);
    }

    /**
     * A read-only PaymentRepository whose idempotency-key lookup always resolves a row
     * carrying the stored payment.id — the §3.7 Design A return-channel recovery.
     */
    private function repository(): PaymentRepository
    {
        $record = $this->record(self::PAYMENT_ID);

        return new class($record) implements PaymentRepository
        {
            public function __construct(private readonly PaymentRecord $record) {}

            public function findByReference(string $gatewayReference): ?PaymentRecord
            {
                return null;
            }

            public function findByIdempotencyKey(string $idempotencyKey, ?string $tenantId = null): ?PaymentRecord
            {
                return $this->record;
            }

            public function findByUuid(string $uuid): ?PaymentRecord
            {
                return null;
            }

            public function create(array $attributes): PaymentRecord
            {
                return $this->record;
            }

            public function save(PaymentRecord $record): PaymentRecord
            {
                return $record;
            }
        };
    }

    /**
     * A minimal PaymentRecord double — only gatewayReference()/idempotencyKey() are read
     * by parseReturn(); the rest are inert stubs.
     */
    private function record(string $gatewayReference): PaymentRecord
    {
        return new class($gatewayReference) implements PaymentRecord
        {
            public function __construct(private ?string $gatewayReference) {}

            public function id(): int|string|null
            {
                return 1;
            }

            public function uuid(): string
            {
                return 'uuid-conformance';
            }

            public function status(): PaymentStatus
            {
                return PaymentStatus::Created;
            }

            public function setStatus(PaymentStatus $status): void {}

            public function currency(): string
            {
                return 'KWD';
            }

            public function amountAuthorized(): Money
            {
                return Money::ofMinor(0, 'KWD');
            }

            public function setAmountAuthorized(Money $amount): void {}

            public function amountCaptured(): Money
            {
                return Money::ofMinor(0, 'KWD');
            }

            public function setAmountCaptured(Money $amount): void {}

            public function amountRefunded(): Money
            {
                return Money::ofMinor(0, 'KWD');
            }

            public function setAmountRefunded(Money $amount): void {}

            public function idempotencyKey(): ?string
            {
                return 'conformance-collapse';
            }

            public function gatewayReference(): ?string
            {
                return $this->gatewayReference;
            }

            public function setGatewayReference(?string $reference): void
            {
                $this->gatewayReference = $reference;
            }

            public function flow(): string
            {
                return 'hosted_checkout';
            }

            public function gateway(): string
            {
                return 'tabby';
            }

            public function strategy(): string
            {
                return 'hosted_checkout';
            }

            public function tenantId(): ?string
            {
                return null;
            }

            public function connectedAccountId(): ?string
            {
                return null;
            }

            public function lastEventAt(): ?\DateTimeInterface
            {
                return null;
            }

            public function setLastEventAt(?\DateTimeInterface $at): void {}

            public function metadata(): array
            {
                return [];
            }

            public function setMetadata(array $metadata): void {}

            public function expiresAt(): ?\DateTimeInterface
            {
                return null;
            }

            public function setExpiresAt(?\DateTimeInterface $at): void {}

            public function balanceDue(): ?Money
            {
                return null;
            }

            public function setBalanceDue(?Money $amount): void {}

            public function balanceDueAt(): ?\DateTimeInterface
            {
                return null;
            }

            public function setBalanceDueAt(?\DateTimeInterface $at): void {}

            public function savedPaymentMethod(): ?string
            {
                return null;
            }

            public function setSavedPaymentMethod(?string $paymentMethod): void {}

            public function customerReference(): ?string
            {
                return null;
            }

            public function setCustomerReference(?string $customerReference): void {}

            public function parentId(): int|string|null
            {
                return null;
            }

            public function setParentId(int|string|null $parentId): void {}
        };
    }

    /**
     * A faked /checkout 200 body — created + installments available + a usable web_url;
     * its payment.id is the ledger key createCheckoutSession() produces (DESIGN §4).
     *
     * @return array<string, mixed>
     */
    private function checkoutResponse(): array
    {
        return [
            'id' => 'session-conformance',
            'status' => 'created',
            'payment' => [
                'id' => self::PAYMENT_ID,
                'status' => 'CREATED',
                'amount' => '1.000',
                'currency' => 'KWD',
            ],
            'configuration' => [
                'available_products' => [
                    'installments' => [['web_url' => 'https://checkout.tabby.ai/'.self::PAYMENT_ID]],
                ],
                'products' => [
                    'installments' => ['is_available' => true, 'rejection_reason' => null],
                ],
            ],
        ];
    }

    /**
     * A faked GET /payments/{id} 200 body — an AUTHORIZED payment whose id is the stored
     * payment.id, so parseReturn()'s retrieve synthesizes the SAME eventId as the webhook.
     *
     * @return array<string, mixed>
     */
    private function retrieveResponse(): array
    {
        return [
            'id' => self::PAYMENT_ID,
            'status' => 'AUTHORIZED',
            'amount' => '1.000',
            'currency' => 'KWD',
            'created_at' => '2026-01-01T00:00:00Z',
            'order' => ['reference_id' => 'conformance-collapse'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function captureResponse(): array
    {
        return ['id' => 'cap_conformance', 'amount' => '1.000', 'reference_id' => 'gp_x'];
    }

    /**
     * @return array<string, mixed>
     */
    private function refundResponse(): array
    {
        return ['id' => 're_conformance', 'amount' => '1.000', 'reference_id' => 'gp_y'];
    }

    /**
     * An authorized webhook payload (the payload IS the payment object) whose top-level
     * `id` is the stored payment.id.
     */
    private function authorizedPayload(string $paymentId): string
    {
        return (string) json_encode([
            'id' => $paymentId,
            'status' => 'authorized',
            'amount' => '1.000',
            'currency' => 'KWD',
            'created_at' => '2026-01-01T00:00:00Z',
            'order' => ['reference_id' => 'conformance-collapse'],
        ]);
    }

    /**
     * The static shared-secret header, Laravel-shaped.
     *
     * @return array<string, list<string>>
     */
    private function staticHeaders(): array
    {
        return ['x-tabby-webhook-secret' => [self::WEBHOOK_SECRET]];
    }
}
