<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Feature\Conformance;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Gateways\PayTabs\PayTabsConfig;
use Gulf\Payments\Gateways\PayTabs\PayTabsErrorMapper;
use Gulf\Payments\Gateways\PayTabs\PayTabsGateway;
use Gulf\Payments\Gateways\PayTabs\PayTabsSignature;
use Gulf\Payments\Gateways\PayTabs\PayTabsStatusMapper;
use Gulf\Payments\Gateways\PayTabs\PayTabsWebhookParser;
use Gulf\Payments\Testing\DriverConformanceTest;
use Illuminate\Support\Facades\Http;

/**
 * The REAL PayTabs-driver conformance run (design §9), entirely network-free via
 * Laravel's Http::fake() (there is no SDK to stub, and NO PaymentRepository — the
 * return carries the gateway-side tranRef on its query). It exercises the pieces
 * unique to PayTabs relative to the BNPL drivers:
 *
 *  - the DISCLAIM half of the capability-honesty assertion actually RUNS —
 *    CreateIntent is honestly false AND its primitive throws UnsupportedCapability
 *    (Authorize/Capture/Void are CLAIMED and their probes must NOT throw);
 *  - the (response_status × tran_type) status table off the {tran_type,
 *    payment_result.response_status} native shape;
 *  - the SINGLE-AXIS reference round-trip: the row is keyed on the tran_ref at
 *    initiation and every channel's canonical reference IS that tran_ref ([] alternates);
 *  - the SIGNED + RETRIEVE-CONFIRMED return + webhook eventId COLLAPSE (Assertion 5b):
 *    the browser return carries a signed camelCase field set, its integrity signal is the
 *    sorted-querystring HMAC, and the /payment/query retrieve-confirm normalizes through
 *    the SAME owner as the webhook, so the §3.5 fixed-sentinel dedupe key makes it
 *    synthesize the SAME eventId as the signed IPN.
 */
final class PayTabsDriverConformanceTest extends DriverConformanceTest
{
    private const SERVER_KEY = 'SBJNCONFORMANCE0000000000000DZ';

    private const PROFILE_ID = '83061';

    private const BASE_URL = 'https://secure.paytabs.sa';

    /** The tran_ref the faked POST /payment/request echoes — the single ledger key. */
    private const TRAN_REF = 'TSTconformance0000000000001';

    protected function makeDriver(): GatewayDriver
    {
        // Canned PayTabs responses for every endpoint the probes / fixtures touch. The
        // create body carries {tran_ref, redirect_url}; every Direct op (capture/void/
        // refund) reads a NON-E/D payment_result; the /payment/query response supplies
        // the cart fields + the cumulative captured for the capture follow-up AND the
        // return's retrieve-confirm.
        Http::fake([
            '*/payment/request' => Http::response([
                'tran_ref' => self::TRAN_REF,
                'redirect_url' => 'https://secure.paytabs.sa/payment/page/'.self::TRAN_REF,
                'payment_result' => ['response_status' => 'A'],
            ], 200),
            '*/payment/query' => Http::response($this->queryObject(), 200),
        ]);

        $config = $this->config();
        $status = new PayTabsStatusMapper;

        return new PayTabsGateway(
            $config,
            $status,
            new PayTabsErrorMapper,
            new PayTabsWebhookParser($config, $status),
        );
    }

    protected function capabilityProbes(): array
    {
        return [
            'HostedCheckout' => fn (GatewayDriver $driver) => $driver->createCheckoutSession($this->context('probe-checkout')),
            'Authorize' => fn (GatewayDriver $driver) => $driver->authorize($this->context('probe-authorize')),
            'Capture' => fn (GatewayDriver $driver) => $driver->capture('TST_AUTH'),
            'Void' => fn (GatewayDriver $driver) => $driver->void('TST_AUTH'),
            // Explicit amount keeps this one POST (no remaining-refund resolution).
            'Refund' => fn (GatewayDriver $driver) => $driver->refund('TST_SALE', Money::of('10.00', 'SAR')),
            // The disclaim half — supports() is false AND the primitive must throw.
            'CreateIntent' => fn (GatewayDriver $driver) => $driver->createIntent($this->context('probe-create-intent')),
        ];
    }

    protected function disclaimedCapabilities(): array
    {
        // PayTabs has no PaymentIntent/client_secret model (design §0.4) — honest false.
        return ['CreateIntent'];
    }

    protected function statusFixtures(): array
    {
        return [
            ['native' => ['tran_type' => 'sale', 'payment_result' => ['response_status' => 'A']], 'expected' => PaymentStatus::Succeeded],
            ['native' => ['tran_type' => 'auth', 'payment_result' => ['response_status' => 'A']], 'expected' => PaymentStatus::RequiresCapture],
            ['native' => ['tran_type' => 'void', 'payment_result' => ['response_status' => 'A']], 'expected' => PaymentStatus::Canceled],
            ['native' => ['tran_type' => 'refund', 'payment_result' => ['response_status' => 'A']], 'expected' => PaymentStatus::Refunded],
            ['native' => ['tran_type' => 'sale', 'payment_result' => ['response_status' => 'H']], 'expected' => PaymentStatus::Processing],
            ['native' => ['tran_type' => 'sale', 'payment_result' => ['response_status' => 'P']], 'expected' => PaymentStatus::Processing],
            ['native' => ['tran_type' => 'auth', 'payment_result' => ['response_status' => 'V']], 'expected' => PaymentStatus::Canceled],
            ['native' => ['tran_type' => 'sale', 'payment_result' => ['response_status' => 'E']], 'expected' => PaymentStatus::Failed],
            ['native' => ['tran_type' => 'sale', 'payment_result' => ['response_status' => 'D']], 'expected' => PaymentStatus::Failed],
            ['native' => ['tran_type' => 'sale', 'payment_result' => ['response_status' => 'X']], 'expected' => PaymentStatus::Expired],
        ];
    }

    protected function mapNativeStatus(mixed $native): PaymentStatus
    {
        $shape = is_array($native) ? $native : [];

        return (new PayTabsStatusMapper)->fromTransaction($shape);
    }

    protected function unknownNativeStatus(): mixed
    {
        // A response_status PayTabs never emits.
        return ['tran_type' => 'sale', 'payment_result' => ['response_status' => 'Z']];
    }

    protected function determinismFixtures(): array
    {
        $payload = $this->salePayload(self::TRAN_REF);

        return [
            ['payload' => $payload, 'headers' => $this->signedHeaders($payload)],
        ];
    }

    protected function webhookFixtures(): array
    {
        // Single-axis round-trip: createCheckoutSession keys the row on the tran_ref; a
        // sale IPN whose top-level tran_ref IS that ref round-trips it directly
        // (alternateReferences === [] → strict canonical equality). The Signature is
        // computed FROM the final payload bytes.
        return [
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-roundtrip'),
                'payload' => fn (string $ref): string => $this->salePayload($ref),
                'headers' => fn (string $payload): array => $this->signedHeaders($payload),
            ],
        ];
    }

    protected function returnFixtures(): array
    {
        // The SIGNED + RETRIEVE-CONFIRMED collapse (Assertion 5b): the webhook side carries
        // the signed Signature header; the return side carries a signed camelCase field set,
        // and the faked /payment/query resolves the SAME sale transaction, so both channels
        // synthesize the IDENTICAL eventId (tran_ref + "succeeded:{minor}" + fixed sentinel).
        return [
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-collapse'),
                'webhook' => [
                    'payload' => fn (string $ref): string => $this->salePayload($ref),
                    'headers' => fn (string $payload): array => $this->signedHeaders($payload),
                ],
                'return' => [
                    'query' => fn (string $ref): array => $this->signedReturn($ref),
                    'headers' => [],
                ],
            ],
        ];
    }

    private function context(string $idempotencyKey): FlowContext
    {
        return new FlowContext(
            amount: Money::of('100.00', 'SAR'),
            idempotencyKey: $idempotencyKey,
        );
    }

    private function config(): PayTabsConfig
    {
        return PayTabsConfig::fromArray([
            'profile_id' => self::PROFILE_ID,
            'server_key' => self::SERVER_KEY,
            'base_url' => self::BASE_URL,
        ]);
    }

    /**
     * The faked /payment/query transaction — the SALE object whose tran_ref is the stored
     * ledger key, so the return's retrieve-confirm synthesizes the SAME eventId as the
     * webhook; also supplies the cart fields + cumulative captured for the capture probe.
     *
     * @return array<string, mixed>
     */
    private function queryObject(): array
    {
        return [
            'tran_ref' => self::TRAN_REF,
            'tran_type' => 'sale',
            'cart_currency' => 'SAR',
            'cart_amount' => '100.00',
            'captured_amount' => '100.00',
            'payment_result' => ['response_status' => 'A', 'transaction_time' => '2023-05-01T10:00:00Z'],
        ];
    }

    /**
     * A sale IPN payload (the body IS the transaction object) whose top-level tran_ref is
     * the stored ref.
     */
    private function salePayload(string $tranRef): string
    {
        return (string) json_encode([
            'tran_ref' => $tranRef,
            'tran_type' => 'sale',
            'cart_id' => 'CART-CONF',
            'cart_currency' => 'SAR',
            'cart_amount' => '100.00',
            'payment_result' => ['response_status' => 'A', 'transaction_time' => '2023-05-01T10:00:00Z'],
        ]);
    }

    /**
     * The genuinely-signed `Signature` header computed FROM the final raw payload bytes
     * (Laravel-shaped bag).
     *
     * @return array<string, list<string>>
     */
    private function signedHeaders(string $payload): array
    {
        return ['signature' => [(new PayTabsSignature(self::SERVER_KEY))->signRawBody($payload)]];
    }

    /**
     * A signed camelCase return field set carrying the stored tranRef.
     *
     * @return array<string, mixed>
     */
    private function signedReturn(string $tranRef): array
    {
        $fields = ['tranRef' => $tranRef, 'respStatus' => 'A', 'cartId' => 'CART-CONF'];
        $fields['signature'] = (new PayTabsSignature(self::SERVER_KEY))->signReturnFields($fields);

        return $fields;
    }
}
