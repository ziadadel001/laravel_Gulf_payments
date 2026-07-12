<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Feature\Conformance;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Gateways\Fawry\FawryConfig;
use Gulf\Payments\Gateways\Fawry\FawryErrorMapper;
use Gulf\Payments\Gateways\Fawry\FawryGateway;
use Gulf\Payments\Gateways\Fawry\FawrySignature;
use Gulf\Payments\Gateways\Fawry\FawryStatusMapper;
use Gulf\Payments\Gateways\Fawry\FawryWebhookParser;
use Gulf\Payments\Testing\DriverConformanceTest;
use Illuminate\Support\Facades\Http;

/**
 * The REAL Fawry / FawryPay conformance run (design §9), network-free via Http::fake() (there is
 * no SDK to stub, and NO PaymentRepository — the browser return carries the merchantRefNumber and
 * retrieve-confirms). It exercises the Fawry-specific pieces:
 *
 *  - the DISCLAIM half of capability-honesty (CreateIntent is honestly false AND its primitive
 *    throws UnsupportedCapability; HostedCheckout/Authorize/Capture/Void/Refund are CLAIMED and
 *    their probes must NOT throw);
 *  - the orderStatus table (NEW/PENDING → Processing) off the native shape;
 *  - the SINGLE-AXIS reference round-trip: the row is keyed on merchantRefNum at initiation and
 *    the confirmation carries the SAME merchantRefNumber — no re-key, alternateReferences === [];
 *  - the return+webhook eventId COLLAPSE (Assertion 5b): the webhook (a signed body) and the
 *    retrieve-confirmed return carry the SAME orderAmount → the SAME normalize owner → the
 *    identical fixed-sentinel eventId.
 */
final class FawryDriverConformanceTest extends DriverConformanceTest
{
    private const MERCHANT_CODE = '770000017462';

    private const SECRET = 'CONFORMANCE_SECRET';

    private const FAWRY_REF = '9008137355';

    protected function makeDriver(): GatewayDriver
    {
        // The Fawry endpoints, network-free. The charge serves createCheckoutSession (PayAtFawry
        // → Processing) AND authorize (token → RequiresCapture); Status V2 echoes the requested
        // merchantRefNumber and reports PAID (so the capture probe lands Succeeded and the return
        // collapses onto the webhook slot); capture/cancel/refund return a clean success body.
        Http::fake([
            '*payments/status/v2*' => function ($request) {
                parse_str((string) parse_url((string) $request->url(), PHP_URL_QUERY), $query);
                $ref = is_string($query['merchantRefNumber'] ?? null) ? $query['merchantRefNumber'] : self::MERCHANT_CODE;

                return Http::response([
                    'statusCode' => 200,
                    'merchantRefNumber' => $ref,
                    'referenceNumber' => self::FAWRY_REF,
                    'orderStatus' => 'PAID',
                    'orderAmount' => '100.00',
                    'captureAmount' => '100.00',
                ], 200);
            },
            '*payments/charge*' => Http::response(['statusCode' => 200, 'referenceNumber' => self::FAWRY_REF, 'orderStatus' => 'NEW'], 200),
            '*api/payment/capture*' => Http::response(['statusCode' => 200], 200),
            '*api/payment/cancel*' => Http::response(['statusCode' => 200], 200),
            '*orders/cancel-unpaid-order*' => Http::response(['statusCode' => 200], 200),
            '*payments/refund*' => Http::response(['statusCode' => 200], 200),
        ]);

        $config = $this->config();
        $status = new FawryStatusMapper;

        return new FawryGateway(
            $config,
            $status,
            new FawryErrorMapper,
            new FawryWebhookParser($config, $status),
        );
    }

    protected function capabilityProbes(): array
    {
        return [
            'HostedCheckout' => fn (GatewayDriver $driver) => $driver->createCheckoutSession($this->context('probe-checkout')),
            'Authorize' => fn (GatewayDriver $driver) => $driver->authorize($this->authContext('probe-authorize')),
            'Capture' => fn (GatewayDriver $driver) => $driver->capture(self::MERCHANT_CODE, Money::of('100.00', 'EGP')),
            'Void' => fn (GatewayDriver $driver) => $driver->void(self::MERCHANT_CODE),
            'Refund' => fn (GatewayDriver $driver) => $driver->refund(self::MERCHANT_CODE, Money::of('10.00', 'EGP')),
            // The disclaim half — supports() is false AND the primitive must throw.
            'CreateIntent' => fn (GatewayDriver $driver) => $driver->createIntent($this->context('probe-create-intent')),
        ];
    }

    protected function disclaimedCapabilities(): array
    {
        // Fawry has no PaymentIntent/client_secret model (design §0.6) — honest false.
        return ['CreateIntent'];
    }

    protected function statusFixtures(): array
    {
        return [
            ['native' => ['orderStatus' => 'PAID'], 'expected' => PaymentStatus::Succeeded],
            ['native' => ['orderStatus' => 'NEW'], 'expected' => PaymentStatus::Processing],
            ['native' => ['orderStatus' => 'PENDING'], 'expected' => PaymentStatus::Processing],
            ['native' => ['orderStatus' => 'EXPIRED'], 'expected' => PaymentStatus::Expired],
            ['native' => ['orderStatus' => 'CANCELED'], 'expected' => PaymentStatus::Canceled],
            ['native' => ['orderStatus' => 'FAILED'], 'expected' => PaymentStatus::Failed],
            ['native' => ['orderStatus' => 'REFUNDED'], 'expected' => PaymentStatus::Refunded],
            ['native' => ['orderStatus' => 'PARTIAL_REFUNDED'], 'expected' => PaymentStatus::PartiallyRefunded],
        ];
    }

    protected function mapNativeStatus(mixed $native): PaymentStatus
    {
        $shape = is_array($native) ? $native : [];
        $orderStatus = is_string($shape['orderStatus'] ?? null) ? $shape['orderStatus'] : '';

        return (new FawryStatusMapper)->map($orderStatus);
    }

    protected function unknownNativeStatus(): mixed
    {
        // An orderStatus Fawry never emits.
        return ['orderStatus' => 'TOTALLY_BOGUS'];
    }

    protected function determinismFixtures(): array
    {
        return [
            ['payload' => $this->signedWebhook('conformance-determinism'), 'headers' => []],
        ];
    }

    protected function webhookFixtures(): array
    {
        // The single-axis round-trip: createCheckoutSession keys the row on merchantRefNum; a
        // signed PAID notification carries the SAME merchantRefNumber (no re-key) → matched
        // directly by the canonical gatewayReference.
        return [
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-roundtrip'),
                'payload' => fn (string $ref): string => $this->signedWebhook($ref),
                'headers' => [],
            ],
        ];
    }

    protected function returnFixtures(): array
    {
        // The RETURN+WEBHOOK COLLAPSE: the webhook (signed body) and the retrieve-confirmed
        // return, both built from the SAME stored merchantRefNum, synthesize the IDENTICAL
        // eventId (same merchantRefNum + status component + fixed sentinel).
        return [
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-collapse'),
                'webhook' => [
                    'payload' => fn (string $ref): string => $this->signedWebhook($ref),
                    'headers' => [],
                ],
                'return' => [
                    'query' => fn (string $ref): array => ['merchantRefNumber' => $ref],
                    'headers' => [],
                ],
            ],
        ];
    }

    private function context(string $idempotencyKey): FlowContext
    {
        return new FlowContext(
            amount: Money::of('100.00', 'EGP'),
            idempotencyKey: $idempotencyKey,
        );
    }

    private function authContext(string $idempotencyKey): FlowContext
    {
        return new FlowContext(
            amount: Money::of('100.00', 'EGP'),
            idempotencyKey: $idempotencyKey,
            gatewayOptions: ['card_token' => 'tok_conformance', 'cvv' => '123'],
        );
    }

    private function config(): FawryConfig
    {
        return FawryConfig::fromArray([
            'merchant_code' => self::MERCHANT_CODE,
            'secure_key' => self::SECRET,
            'base_url' => 'https://atfawry.fawrystaging.com',
            'currencies' => ['EGP'],
        ]);
    }

    /**
     * A signed Notification V2 body carrying the stored merchantRefNum — PAID, orderAmount
     * 100.00 (matching the faked Status V2 so the return collapses onto the webhook slot).
     */
    private function signedWebhook(string $merchantRef): string
    {
        $fields = [
            'fawryRefNumber' => self::FAWRY_REF,
            'merchantRefNumber' => $merchantRef,
            'paymentAmount' => '100.00',
            'orderAmount' => '100.00',
            'orderStatus' => 'PAID',
            'paymentMethod' => 'PayAtFawry',
            'paymentRefrenceNumber' => 'PMT-'.$merchantRef,
            'paymentTime' => 1704067200000,
        ];
        $fields['messageSignature'] = (new FawrySignature(self::SECRET))->signNotification($fields);

        return (string) json_encode($fields);
    }
}
