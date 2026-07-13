<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Feature\Conformance;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Gateways\PayPal\PayPalConfig;
use Gulf\Payments\Gateways\PayPal\PayPalErrorMapper;
use Gulf\Payments\Gateways\PayPal\PayPalGateway;
use Gulf\Payments\Gateways\PayPal\PayPalStatusMapper;
use Gulf\Payments\Gateways\PayPal\PayPalTokenProvider;
use Gulf\Payments\Gateways\PayPal\PayPalWebhookParser;
use Gulf\Payments\Gateways\PayPal\PayPalWebhookVerifier;
use Gulf\Payments\Testing\DriverConformanceTest;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Http;

/**
 * The REAL PayPal conformance run (design §11/§12), network-free via Http::fake() (there is no SDK
 * to stub, and NO PaymentRepository — the browser return carries the order id and retrieve-confirms).
 * It exercises the PayPal-specific pieces:
 *
 *  - the DISCLAIM half of capability-honesty (CreateIntent is honestly false AND its primitive
 *    throws UnsupportedCapability; HostedCheckout/Authorize/Capture/Void/Refund are CLAIMED and
 *    their probes must NOT throw);
 *  - the COMPOSITE status table off native order shapes (intent + status + nested captures/auths);
 *  - the SINGLE-AXIS reference round-trip: the row is keyed on the order id at initiation and every
 *    webhook resolves to the SAME order id — no re-key, alternateReferences === [];
 *  - the return+webhook eventId COLLAPSE (Assertion 5b): the webhook (verified via the faked-SUCCESS
 *    fallback) and the retrieve-confirmed return normalize the SAME retrieved order → the identical
 *    fixed-sentinel eventId.
 *
 * The asymmetric verify is kept tractable by driving the FALLBACK: the transmission headers carry a
 * NON-pinned cert URL so the offline path bails to the faked verify-webhook-signature = SUCCESS.
 */
final class PayPalDriverConformanceTest extends DriverConformanceTest
{
    private const ORDER_ID = 'ORDER-CONFORMANCE-0001';

    private const WEBHOOK_ID = 'WH-CONFORMANCE-0001';

    protected function makeDriver(): GatewayDriver
    {
        // The PayPal endpoints, network-free. The order GET echoes the requested id and reports an
        // AUTHORIZE order that carries BOTH an active (voidable) authorization AND a completed
        // (refundable) capture, so the capture/void/refund probes all land without throwing; create
        // returns an approve-link body; the OAuth mint + verify-webhook-signature fallback are faked.
        Http::fake([
            '*/v2/checkout/orders/*/capture' => Http::response($this->order(self::ORDER_ID), 201),
            '*/v2/checkout/orders/*/authorize' => Http::response($this->order(self::ORDER_ID), 201),
            '*/v2/payments/authorizations/*/capture' => Http::response(['id' => 'CAP-NEW', 'status' => 'COMPLETED'], 201),
            '*/v2/payments/authorizations/*/void' => Http::response('', 204),
            '*/v2/payments/captures/*/refund' => Http::response(['id' => 'RF-1', 'status' => 'COMPLETED'], 201),
            '*/v2/checkout/orders' => Http::response($this->createBody(self::ORDER_ID), 201),
            '*/v2/checkout/orders/*' => function ($request) {
                $path = (string) parse_url((string) $request->url(), PHP_URL_PATH);

                return Http::response($this->order(basename($path)), 200);
            },
            '*/v1/oauth2/token' => Http::response(['access_token' => 'A21-conformance', 'expires_in' => 32000], 200),
            '*/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS'], 200),
        ]);

        $config = $this->config();
        $cache = new CacheRepository(new ArrayStore);
        $status = new PayPalStatusMapper;
        $tokens = new PayPalTokenProvider($config, $cache);

        return new PayPalGateway(
            $config,
            $tokens,
            $status,
            new PayPalErrorMapper,
            new PayPalWebhookParser($status),
            new PayPalWebhookVerifier($config, $cache, $tokens),
        );
    }

    protected function capabilityProbes(): array
    {
        return [
            'HostedCheckout' => fn (GatewayDriver $driver) => $driver->createCheckoutSession($this->context('probe-checkout')),
            'Authorize' => fn (GatewayDriver $driver) => $driver->authorize($this->context('probe-authorize')),
            'Capture' => fn (GatewayDriver $driver) => $driver->capture(self::ORDER_ID, Money::of('100.00', 'USD')),
            'Void' => fn (GatewayDriver $driver) => $driver->void(self::ORDER_ID),
            'Refund' => fn (GatewayDriver $driver) => $driver->refund(self::ORDER_ID, Money::of('10.00', 'USD')),
            // The disclaim half — supports() is false AND the primitive must throw.
            'CreateIntent' => fn (GatewayDriver $driver) => $driver->createIntent($this->context('probe-create-intent')),
        ];
    }

    protected function disclaimedCapabilities(): array
    {
        // PayPal has no client_secret/inline-confirm model, and Orders-create ≡ createCheckoutSession
        // (design §0.4) — CreateIntent is honestly false.
        return ['CreateIntent'];
    }

    protected function statusFixtures(): array
    {
        return [
            ['native' => $this->orderShape('CAPTURE', 'APPROVED'), 'expected' => PaymentStatus::Processing],
            ['native' => $this->orderShape('CAPTURE', 'COMPLETED', [$this->capture('COMPLETED')]), 'expected' => PaymentStatus::Succeeded],
            ['native' => $this->orderShape('CAPTURE', 'COMPLETED', [$this->capture('PARTIALLY_REFUNDED')]), 'expected' => PaymentStatus::PartiallyRefunded],
            ['native' => $this->orderShape('CAPTURE', 'COMPLETED', [$this->capture('REFUNDED')]), 'expected' => PaymentStatus::Refunded],
            ['native' => $this->orderShape('CAPTURE', 'COMPLETED', [$this->capture('DECLINED')]), 'expected' => PaymentStatus::Failed],
            ['native' => $this->orderShape('AUTHORIZE', 'COMPLETED', [], [$this->auth('CREATED')]), 'expected' => PaymentStatus::RequiresCapture],
            ['native' => $this->orderShape('AUTHORIZE', 'COMPLETED', [], [$this->auth('VOIDED')]), 'expected' => PaymentStatus::Canceled],
            ['native' => $this->orderShape('AUTHORIZE', 'COMPLETED', [], [$this->auth('EXPIRED')]), 'expected' => PaymentStatus::Canceled],
            ['native' => $this->orderShape('CAPTURE', 'VOIDED'), 'expected' => PaymentStatus::Canceled],
        ];
    }

    protected function mapNativeStatus(mixed $native): PaymentStatus
    {
        $order = is_array($native) ? $native : [];

        return (new PayPalStatusMapper)->fromOrder($order) ?? PaymentStatus::Created;
    }

    protected function unknownNativeStatus(): mixed
    {
        // A capture status PayPal never emits → UnmappedGatewayStatus.
        return $this->orderShape('CAPTURE', 'COMPLETED', [$this->capture('TOTALLY_BOGUS')]);
    }

    protected function determinismFixtures(): array
    {
        return [
            ['payload' => $this->approvedEvent(self::ORDER_ID), 'headers' => $this->transmissionHeaders()],
        ];
    }

    protected function webhookFixtures(): array
    {
        // The single-axis round-trip: createCheckoutSession keys the row on the order id; a verified
        // webhook resolves to the SAME order id (no re-key) → matched by the canonical reference.
        return [
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-roundtrip'),
                'payload' => fn (string $ref): string => $this->approvedEvent($ref),
                'headers' => $this->transmissionHeaders(),
            ],
        ];
    }

    protected function returnFixtures(): array
    {
        // The RETURN+WEBHOOK COLLAPSE: the webhook (verified via the fallback) and the retrieve-
        // confirmed return, both normalizing the SAME retrieved order, synthesize the IDENTICAL
        // eventId (same order id + status component + fixed sentinel).
        return [
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-collapse'),
                'webhook' => [
                    'payload' => fn (string $ref): string => $this->approvedEvent($ref),
                    'headers' => $this->transmissionHeaders(),
                ],
                'return' => [
                    'query' => fn (string $ref): array => ['token' => $ref],
                    'headers' => [],
                ],
            ],
        ];
    }

    private function context(string $idempotencyKey): FlowContext
    {
        return new FlowContext(
            amount: Money::of('100.00', 'USD'),
            idempotencyKey: $idempotencyKey,
        );
    }

    private function config(): PayPalConfig
    {
        return PayPalConfig::fromArray([
            'client_id' => 'AY-conformance-client',
            'client_secret' => 'EL-conformance-secret',
            'webhook_id' => self::WEBHOOK_ID,
            'base_url' => 'https://api-m.sandbox.paypal.com',
            'currencies' => ['USD'],
        ]);
    }

    /**
     * The five transmission headers with a NON-pinned cert URL (forces the offline verify to bail
     * to the faked-SUCCESS verify-webhook-signature fallback).
     *
     * @return array<string, string>
     */
    private function transmissionHeaders(): array
    {
        return [
            'PAYPAL-TRANSMISSION-ID' => 'txn-conformance-1',
            'PAYPAL-TRANSMISSION-TIME' => '2024-06-01T12:00:00Z',
            'PAYPAL-TRANSMISSION-SIG' => base64_encode('opaque-signature'),
            'PAYPAL-CERT-URL' => 'https://cert.example.com/not-pinned',
            'PAYPAL-AUTH-ALGO' => 'SHA256withRSA',
        ];
    }

    /**
     * A CHECKOUT.ORDER.APPROVED envelope carrying the order id.
     */
    private function approvedEvent(string $orderId): string
    {
        return (string) json_encode([
            'id' => 'WH-'.$orderId,
            'event_type' => 'CHECKOUT.ORDER.APPROVED',
            'resource' => ['id' => $orderId],
        ]);
    }

    /**
     * A create-order 201 body with an approve link.
     *
     * @return array<string, mixed>
     */
    private function createBody(string $orderId): array
    {
        return [
            'id' => $orderId,
            'status' => 'CREATED',
            'links' => [
                ['rel' => 'approve', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token='.$orderId, 'method' => 'GET'],
            ],
        ];
    }

    /**
     * The retrieved order the follow-up GETs return: an AUTHORIZE order with a voidable auth AND a
     * refundable capture so every follow-up probe lands (design §12).
     *
     * @return array<string, mixed>
     */
    private function order(string $orderId): array
    {
        $shape = $this->orderShape('AUTHORIZE', 'COMPLETED', [$this->capture('COMPLETED')], [$this->auth('CREATED')]);
        $shape['id'] = $orderId;

        return $shape;
    }

    /**
     * @param  list<array<string, mixed>>  $captures
     * @param  list<array<string, mixed>>  $auths
     * @return array<string, mixed>
     */
    private function orderShape(string $intent, string $status, array $captures = [], array $auths = []): array
    {
        $payments = [];
        if ($captures !== []) {
            $payments['captures'] = $captures;
        }
        if ($auths !== []) {
            $payments['authorizations'] = $auths;
        }

        return [
            'id' => self::ORDER_ID,
            'intent' => $intent,
            'status' => $status,
            'update_time' => '2024-06-01T12:00:00Z',
            'purchase_units' => [[
                'amount' => ['currency_code' => 'USD', 'value' => '100.00'],
                'payments' => $payments,
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function capture(string $status): array
    {
        return ['id' => 'CAP-1', 'status' => $status, 'amount' => ['currency_code' => 'USD', 'value' => '100.00']];
    }

    /**
     * @return array<string, mixed>
     */
    private function auth(string $status): array
    {
        return ['id' => 'AUTH-1', 'status' => $status, 'amount' => ['currency_code' => 'USD', 'value' => '100.00']];
    }
}
