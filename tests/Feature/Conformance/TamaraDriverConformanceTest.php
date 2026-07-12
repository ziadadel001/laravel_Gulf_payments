<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Feature\Conformance;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Gateways\Tamara\TamaraConfig;
use Gulf\Payments\Gateways\Tamara\TamaraErrorMapper;
use Gulf\Payments\Gateways\Tamara\TamaraGateway;
use Gulf\Payments\Gateways\Tamara\TamaraJwtVerifier;
use Gulf\Payments\Gateways\Tamara\TamaraStatusMapper;
use Gulf\Payments\Gateways\Tamara\TamaraWebhookParser;
use Gulf\Payments\Testing\DriverConformanceTest;
use Illuminate\Support\Facades\Http;

/**
 * The REAL Tamara-driver conformance run (design §12.E), entirely network-free via
 * Laravel's Http::fake() (there is no SDK to stub). It exercises the pieces unique to
 * Tamara relative to Stripe/Paymob/MyFatoorah/Tabby:
 *
 *  - the DISCLAIM half of the capability-honesty assertion actually RUNS —
 *    CreateIntent / Authorize are honestly false AND their primitives throw
 *    UnsupportedCapability (Tamara's authorise is the webhook-driven side-interface,
 *    NOT the synchronous authorize(FlowContext) primitive);
 *  - status-mapping totality across the whole order vocabulary (fails LOUD on the unknown);
 *  - the SINGLE-AXIS reference round-trip: the row is keyed on order_id at initiation and
 *    every channel's canonical reference IS that order_id ([] alternates → strict canonical
 *    equality);
 *  - the RETRIEVE-BASED return+webhook eventId COLLAPSE (Assertion 5b): the webhook carries
 *    a genuinely-signed tamaraToken JWT, the return carries ?order_id, both perform a
 *    server-side GET /orders/{id} of the SAME order, and the fixed-sentinel dedupe key makes
 *    them synthesize the IDENTICAL eventId. No PaymentRepository coupling (Tamara has a
 *    first-class by-reference GET, so the recovery is gateway-side).
 */
final class TamaraDriverConformanceTest extends DriverConformanceTest
{
    private const NOTIFICATION_TOKEN = 'tamara_conformance_notification_token_000001';

    private const API_TOKEN = 'tamara_api_conformance';

    /** The order_id the faked /checkout echoes — the single ledger key (design §6.1). */
    private const ORDER_ID = 'ord_a1b2c3d4-0000-4000-8000-000000000001';

    protected function makeDriver(): GatewayDriver
    {
        // Canned Tamara responses for every endpoint the probes / fixtures touch. The MORE
        // SPECIFIC authorise/cancel/capture/refund/by-reference patterns MUST precede the
        // generic /orders/* retrieve pattern (Http::fake matches the first pattern).
        Http::fake([
            '*/checkout' => Http::response($this->checkoutResponse(), 200),
            '*/orders/*/authorise' => Http::response(['order_id' => self::ORDER_ID, 'status' => 'authorised'], 200),
            '*/orders/*/cancel' => Http::response([], 200),
            '*/payments/capture' => Http::response(['order_id' => self::ORDER_ID], 200),
            '*/payments/simplified-refund/*' => Http::response(['refund_id' => 're_conformance'], 200),
            '*/merchants/orders/reference-id/*' => Http::response($this->retrieveResponse(), 200),
            '*/orders/*' => Http::response($this->retrieveResponse(), 200),
        ]);

        $config = $this->config();
        $status = new TamaraStatusMapper;

        return new TamaraGateway(
            $config,
            $status,
            new TamaraErrorMapper,
            new TamaraWebhookParser($config, $status),
        );
    }

    protected function capabilityProbes(): array
    {
        return [
            'HostedCheckout' => fn (GatewayDriver $driver) => $driver->createCheckoutSession($this->context('probe-checkout')),
            'Capture' => fn (GatewayDriver $driver) => $driver->capture('ord-uuid'),
            'Void' => fn (GatewayDriver $driver) => $driver->void('ord-uuid'),
            // Explicit amount keeps this one POST (no remaining-refund resolution).
            'Refund' => fn (GatewayDriver $driver) => $driver->refund('ord-uuid', Money::of('100.00', 'SAR')),
            // The disclaim half — supports() is false AND the primitive must throw.
            'CreateIntent' => fn (GatewayDriver $driver) => $driver->createIntent($this->context('probe-create-intent')),
            'Authorize' => fn (GatewayDriver $driver) => $driver->authorize($this->context('probe-authorize')),
        ];
    }

    protected function disclaimedCapabilities(): array
    {
        // Tamara's authorise is the webhook-driven SupportsOrderAuthorization side-interface,
        // NOT the synchronous authorize()/createIntent() primitives — both honest false.
        return ['CreateIntent', 'Authorize'];
    }

    protected function statusFixtures(): array
    {
        // The whole order vocabulary through the one case-folded mapper.
        return [
            ['native' => 'approved', 'expected' => PaymentStatus::Processing],
            ['native' => 'authorised', 'expected' => PaymentStatus::RequiresCapture],
            ['native' => 'partially_captured', 'expected' => PaymentStatus::RequiresCapture],
            ['native' => 'fully_captured', 'expected' => PaymentStatus::Succeeded],
            ['native' => 'partially_refunded', 'expected' => PaymentStatus::PartiallyRefunded],
            ['native' => 'fully_refunded', 'expected' => PaymentStatus::Refunded],
            ['native' => 'canceled', 'expected' => PaymentStatus::Canceled],
            ['native' => 'updated', 'expected' => PaymentStatus::RequiresCapture],
            ['native' => 'declined', 'expected' => PaymentStatus::Failed],
            // The 72h approved-expiry landing — the one new state-machine edge's terminal.
            ['native' => 'expired', 'expected' => PaymentStatus::Expired],
        ];
    }

    protected function mapNativeStatus(mixed $native): PaymentStatus
    {
        return (new TamaraStatusMapper)->fromOrderStatus(is_string($native) ? $native : '');
    }

    protected function unknownNativeStatus(): mixed
    {
        // An order status Tamara never emits.
        return 'totally_bogus';
    }

    protected function determinismFixtures(): array
    {
        return [
            ['payload' => $this->webhookBody(self::ORDER_ID), 'headers' => $this->signedHeaders()],
        ];
    }

    protected function webhookFixtures(): array
    {
        // Single-axis round-trip: createCheckoutSession keys the row on order_id; a webhook
        // whose signal body carries that order_id round-trips it directly through the
        // retrieve (alternateReferences === [] → strict canonical equality).
        return [
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-roundtrip'),
                'payload' => fn (string $ref): string => $this->webhookBody($ref),
                'headers' => $this->signedHeaders(),
            ],
        ];
    }

    protected function returnFixtures(): array
    {
        // The RETRIEVE-BASED collapse (Assertion 5b): the webhook side carries the signed
        // tamaraToken; the return side carries ?order_id, and both perform the server-side
        // GET /orders/{id} of the SAME approved order, so both synthesize the IDENTICAL
        // eventId (order_id + "approved" + the fixed sentinel).
        return [
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-collapse'),
                'webhook' => [
                    'payload' => fn (string $ref): string => $this->webhookBody($ref),
                    'headers' => $this->signedHeaders(),
                ],
                'return' => [
                    'query' => fn (string $ref): array => ['order_id' => $ref],
                    'headers' => [],
                ],
            ],
        ];
    }

    private function context(string $idempotencyKey): FlowContext
    {
        return new FlowContext(
            amount: Money::of('300.00', 'SAR'),
            idempotencyKey: $idempotencyKey,
        );
    }

    private function config(): TamaraConfig
    {
        return TamaraConfig::fromArray([
            'api_token' => self::API_TOKEN,
            'notification_token' => self::NOTIFICATION_TOKEN,
            'base_url' => 'https://api-sandbox.tamara.co',
        ]);
    }

    /**
     * A faked POST /checkout 200 body — order_id is the ledger key createCheckoutSession()
     * produces (design §6.1).
     *
     * @return array<string, mixed>
     */
    private function checkoutResponse(): array
    {
        return [
            'order_id' => self::ORDER_ID,
            'checkout_id' => 'chk_conformance',
            'checkout_url' => 'https://checkout.tamara.co/'.self::ORDER_ID,
            'status' => 'new',
        ];
    }

    /**
     * A faked GET /orders/{id} 200 body — an `approved` order whose order_id is the stored
     * key, so both channels synthesize the SAME eventId.
     *
     * @return array<string, mixed>
     */
    private function retrieveResponse(): array
    {
        return [
            'order_id' => self::ORDER_ID,
            'status' => 'approved',
            'total_amount' => ['amount' => '300.00', 'currency' => 'SAR'],
            'updated_at' => '2026-01-01T00:00:00Z',
            'created_at' => '2026-01-01T00:00:00Z',
        ];
    }

    /**
     * The webhook SIGNAL body (order_id + event_type + a poisoned data[] the driver ignores).
     */
    private function webhookBody(string $orderId): string
    {
        return (string) json_encode([
            'order_id' => $orderId,
            'order_reference_id' => 'conformance',
            'event_type' => 'order_approved',
            'data' => [],
        ]);
    }

    /**
     * A genuinely-signed tamaraToken bearer header, Laravel-shaped (lower-cased key,
     * array-wrapped value), signed with the conformance notification token.
     *
     * @return array<string, list<string>>
     */
    private function signedHeaders(): array
    {
        $token = (new TamaraJwtVerifier(self::NOTIFICATION_TOKEN))->sign([
            'order_id' => self::ORDER_ID,
            'event_type' => 'order_approved',
        ]);

        return ['authorization' => ['Bearer '.$token]];
    }
}
