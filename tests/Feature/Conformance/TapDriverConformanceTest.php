<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Feature\Conformance;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Gateways\Tap\TapConfig;
use Gulf\Payments\Gateways\Tap\TapErrorMapper;
use Gulf\Payments\Gateways\Tap\TapGateway;
use Gulf\Payments\Gateways\Tap\TapHashstring;
use Gulf\Payments\Gateways\Tap\TapStatusMapper;
use Gulf\Payments\Gateways\Tap\TapWebhookParser;
use Gulf\Payments\Testing\DriverConformanceTest;
use Illuminate\Support\Facades\Http;

/**
 * The REAL Tap-driver conformance run (design §9), entirely network-free via
 * Laravel's Http::fake() (there is no SDK to stub, and NO PaymentRepository — the
 * return carries the gateway-side tap_id on its query). It exercises the pieces
 * unique to Tap relative to the BNPL drivers:
 *
 *  - the DISCLAIM half of the capability-honesty assertion actually RUNS —
 *    CreateIntent is honestly false AND its primitive throws UnsupportedCapability
 *    (Authorize/Capture/Void are CLAIMED and their probes must NOT throw);
 *  - the UPPERCASE charge/authorize status table + the VOID/CANCELLED/ABANDONED/
 *    FAILED buckets, off the one {status[, transactions]} native shape;
 *  - the SINGLE-AXIS reference round-trip: the row is keyed on the charge id at
 *    initiation and every channel's canonical reference IS that chg_ ([] alternates);
 *  - the RETRIEVE-BASED return+webhook eventId COLLAPSE (Assertion 5b): the browser
 *    return carries only ?tap_id, and its integrity signal is a server-side
 *    GET /v2/charges/{id}, and the §3.5 fixed-sentinel dedupe key makes it synthesize
 *    the SAME eventId as the signed webhook.
 */
final class TapDriverConformanceTest extends DriverConformanceTest
{
    private const SECRET_KEY = 'sk_test_tap_conformance_000001';

    /** The charge id the faked POST /v2/charges echoes — the single ledger key. */
    private const CHARGE_ID = 'chg_TAPconformance00000000001';

    protected function makeDriver(): GatewayDriver
    {
        // Canned Tap responses for every endpoint the probes / fixtures touch. The
        // MORE SPECIFIC authorize/charges sub-resource patterns MUST precede the
        // generic create endpoints (Http::fake matches the first pattern).
        Http::fake([
            '*/v2/authorize/*/void' => Http::response(['id' => 'auth_x', 'status' => 'VOID'], 200),
            '*/v2/authorize/*' => Http::response($this->authorizeObject(), 200),
            '*/v2/authorize' => Http::response($this->authorizeInitiated(), 200),
            '*/v2/charges/*' => Http::response($this->capturedCharge(), 200),
            '*/v2/charges' => Http::response($this->chargeInitiated(), 200),
            '*/v2/refunds' => Http::response($this->refundResponse(), 200),
        ]);

        $config = $this->config();
        $status = new TapStatusMapper;

        return new TapGateway(
            $config,
            $status,
            new TapErrorMapper,
            new TapWebhookParser($config, $status),
        );
    }

    protected function capabilityProbes(): array
    {
        return [
            'HostedCheckout' => fn (GatewayDriver $driver) => $driver->createCheckoutSession($this->context('probe-checkout')),
            'Authorize' => fn (GatewayDriver $driver) => $driver->authorize($this->context('probe-authorize')),
            'Capture' => fn (GatewayDriver $driver) => $driver->capture('auth_x'),
            'Void' => fn (GatewayDriver $driver) => $driver->void('auth_x'),
            // Explicit amount keeps this one POST (no remaining-refund resolution).
            'Refund' => fn (GatewayDriver $driver) => $driver->refund('chg_x', Money::of('1.000', 'KWD')),
            // The disclaim half — supports() is false AND the primitive must throw.
            'CreateIntent' => fn (GatewayDriver $driver) => $driver->createIntent($this->context('probe-create-intent')),
        ];
    }

    protected function disclaimedCapabilities(): array
    {
        // Tap has no PaymentIntent/client_secret model (design §0.4) — honest false.
        return ['CreateIntent'];
    }

    protected function statusFixtures(): array
    {
        return [
            ['native' => ['status' => 'CAPTURED'], 'expected' => PaymentStatus::Succeeded],
            ['native' => ['status' => 'AUTHORIZED'], 'expected' => PaymentStatus::RequiresCapture],
            ['native' => ['status' => 'VOID'], 'expected' => PaymentStatus::Canceled],
            ['native' => ['status' => 'CANCELLED'], 'expected' => PaymentStatus::Canceled],
            ['native' => ['status' => 'ABANDONED'], 'expected' => PaymentStatus::Expired],
            ['native' => ['status' => 'TIMEDOUT'], 'expected' => PaymentStatus::Expired],
            ['native' => ['status' => 'FAILED'], 'expected' => PaymentStatus::Failed],
            ['native' => ['status' => 'DECLINED'], 'expected' => PaymentStatus::Failed],
            ['native' => ['status' => 'RESTRICTED'], 'expected' => PaymentStatus::Failed],
        ];
    }

    protected function mapNativeStatus(mixed $native): PaymentStatus
    {
        $shape = is_array($native) ? $native : [];

        return (new TapStatusMapper)->fromObject($shape);
    }

    protected function unknownNativeStatus(): mixed
    {
        // A charge status Tap never emits.
        return ['status' => 'TOTALLY_BOGUS'];
    }

    protected function determinismFixtures(): array
    {
        $payload = $this->capturedPayload(self::CHARGE_ID);

        return [
            ['payload' => $payload, 'headers' => $this->signedHeaders($payload)],
        ];
    }

    protected function webhookFixtures(): array
    {
        // Single-axis round-trip: createCheckoutSession keys the row on the charge id;
        // a CAPTURED webhook whose top-level `id` IS that chg_ round-trips it directly
        // (alternateReferences === [] → strict canonical equality). The hashstring is
        // computed FROM the final payload bytes.
        return [
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-roundtrip'),
                'payload' => fn (string $ref): string => $this->capturedPayload($ref),
                'headers' => fn (string $payload): array => $this->signedHeaders($payload),
            ],
        ];
    }

    protected function returnFixtures(): array
    {
        // The RETRIEVE-BASED collapse (Assertion 5b): the webhook side carries the
        // signed hashstring; the return side carries only ?tap_id, and the faked
        // GET /v2/charges/{id} resolves the SAME CAPTURED charge, so both channels
        // synthesize the IDENTICAL eventId (chg_ + "succeeded:{minor}" + fixed sentinel).
        return [
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-collapse'),
                'webhook' => [
                    'payload' => fn (string $ref): string => $this->capturedPayload($ref),
                    'headers' => fn (string $payload): array => $this->signedHeaders($payload),
                ],
                'return' => [
                    'query' => fn (string $ref): array => ['tap_id' => $ref],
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

    private function config(): TapConfig
    {
        return TapConfig::fromArray([
            'secret_key' => self::SECRET_KEY,
            'base_url' => 'https://api.tap.company',
        ]);
    }

    /**
     * The faked POST /v2/charges body — an INITIATED hosted charge whose id is the
     * ledger key createCheckoutSession() produces (design §3.1).
     *
     * @return array<string, mixed>
     */
    private function chargeInitiated(): array
    {
        return [
            'id' => self::CHARGE_ID,
            'status' => 'INITIATED',
            'amount' => '1.000',
            'currency' => 'KWD',
            'transaction' => ['url' => 'https://checkout.tap.company/'.self::CHARGE_ID],
        ];
    }

    /**
     * The faked POST /v2/authorize body — an INITIATED hold with a transaction.url.
     *
     * @return array<string, mixed>
     */
    private function authorizeInitiated(): array
    {
        return [
            'id' => 'auth_x',
            'status' => 'INITIATED',
            'amount' => '1.000',
            'currency' => 'KWD',
            'transaction' => ['url' => 'https://checkout.tap.company/auth_x'],
        ];
    }

    /**
     * The faked GET /v2/authorize/{id} — an un-captured hold (the capture probe's
     * remaining-resolution + follow-up source of truth).
     *
     * @return array<string, mixed>
     */
    private function authorizeObject(): array
    {
        return [
            'id' => 'auth_x',
            'status' => 'AUTHORIZED',
            'amount' => '1.000',
            'currency' => 'KWD',
        ];
    }

    /**
     * The faked GET /v2/charges/{id} — a CAPTURED charge whose id is the stored chg_,
     * so parseReturn()'s retrieve synthesizes the SAME eventId as the webhook.
     *
     * @return array<string, mixed>
     */
    private function capturedCharge(): array
    {
        return [
            'id' => self::CHARGE_ID,
            'status' => 'CAPTURED',
            'amount' => '1.000',
            'currency' => 'KWD',
            'reference' => ['gateway' => '', 'payment' => ''],
            'transaction' => ['created' => '1662544525491'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function refundResponse(): array
    {
        return ['id' => 're_conformance', 'status' => 'REFUNDED', 'amount' => '1.000'];
    }

    /**
     * A CAPTURED webhook payload (the payload IS the charge object) whose top-level
     * `id` is the stored charge id.
     */
    private function capturedPayload(string $chargeId): string
    {
        return (string) json_encode([
            'id' => $chargeId,
            'status' => 'CAPTURED',
            'amount' => '1.000',
            'currency' => 'KWD',
            'reference' => ['gateway' => '', 'payment' => ''],
            'transaction' => ['created' => '1662544525491'],
        ]);
    }

    /**
     * The genuinely-signed `hashstring` header computed FROM the final payload bytes
     * (Laravel-shaped bag).
     *
     * @return array<string, list<string>>
     */
    private function signedHeaders(string $payload): array
    {
        /** @var array<string, mixed> $object */
        $object = (array) json_decode($payload, true);

        return ['hashstring' => [(new TapHashstring(self::SECRET_KEY))->sign($object)]];
    }
}
