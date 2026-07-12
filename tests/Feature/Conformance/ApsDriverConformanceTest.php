<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Feature\Conformance;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Gateways\Aps\ApsConfig;
use Gulf\Payments\Gateways\Aps\ApsErrorMapper;
use Gulf\Payments\Gateways\Aps\ApsGateway;
use Gulf\Payments\Gateways\Aps\ApsSignature;
use Gulf\Payments\Gateways\Aps\ApsStatusMapper;
use Gulf\Payments\Gateways\Aps\ApsWebhookParser;
use Gulf\Payments\Testing\DriverConformanceTest;
use Illuminate\Support\Facades\Http;

/**
 * The REAL Amazon Payment Services (APS / ex-PayFort) conformance run (design §13),
 * network-free via Http::fake() (there is no SDK to stub, and NO PaymentRepository — the
 * return carries both gateway-side ids on its query). It exercises the APS-specific pieces:
 *
 *  - the DISCLAIM half of capability-honesty (CreateIntent is honestly false AND its
 *    primitive throws UnsupportedCapability; HostedCheckout/Authorize/Capture/Void/Refund are
 *    CLAIMED and their probes must NOT throw);
 *  - the 2-digit status table (response_code prefix wins) off the native param family;
 *  - the ALTERNATES-AWARE reference round-trip: the row is keyed on our merchant_reference at
 *    initiation but the confirmation's canonical reference is the fort_id, so the round-trip
 *    matches via the merchant_reference ALTERNATE (the Paymob mechanism) exactly as
 *    WebhookController::ingest() would re-key it;
 *  - the return+webhook eventId COLLAPSE (Assertion 5b): both channels carry the SAME signed
 *    param family → the SAME normalize owner → the identical fixed-sentinel eventId.
 */
final class ApsDriverConformanceTest extends DriverConformanceTest
{
    private const ACCESS_CODE = 'SILgpo7pWbmzuURp2qri';

    private const MERCHANT_ID = 'MxvOupuG';

    private const REQUEST_PHRASE = 'CONFORMANCE_REQUEST_PHRASE';

    private const RESPONSE_PHRASE = 'CONFORMANCE_RESPONSE_PHRASE';

    /** The fort_id the confirmations carry as their canonical ref (distinct from our ref). */
    private const FORT_ID = '149295435400084008';

    protected function makeDriver(): GatewayDriver
    {
        // The SINGLE APS maintenance endpoint serves CAPTURE/VOID/REFUND commands and the
        // CHECK_STATUS query; branch on the body. CHECK_STATUS reports captured == authorized
        // so the capture probe lands Succeeded. createCheckoutSession/authorize make NO HTTP.
        Http::fake(['*paymentApi*' => function ($request) {
            $body = $request->data();

            if (($body['query_command'] ?? null) === 'CHECK_STATUS') {
                return Http::response([
                    'response_code' => '12000',
                    'status' => '12',
                    'transaction_status' => '14',
                    'fort_id' => self::FORT_ID,
                    'currency' => 'SAR',
                    'authorized_amount' => '10000',
                    'captured_amount' => '10000',
                    'refunded_amount' => '0',
                ], 200);
            }

            $status2 = match ((string) ($body['command'] ?? '')) {
                'CAPTURE' => '04',
                'VOID_AUTHORIZATION' => '08',
                'REFUND' => '06',
                default => '00',
            };

            return Http::response(['response_code' => $status2.'000', 'status' => $status2, 'fort_id' => self::FORT_ID], 200);
        }]);

        $config = $this->config();
        $status = new ApsStatusMapper;

        return new ApsGateway(
            $config,
            $status,
            new ApsErrorMapper,
            new ApsWebhookParser($config, $status),
        );
    }

    protected function capabilityProbes(): array
    {
        return [
            'HostedCheckout' => fn (GatewayDriver $driver) => $driver->createCheckoutSession($this->context('probe-checkout')),
            'Authorize' => fn (GatewayDriver $driver) => $driver->authorize($this->context('probe-authorize')),
            'Capture' => fn (GatewayDriver $driver) => $driver->capture(self::FORT_ID, Money::of('100.00', 'SAR')),
            'Void' => fn (GatewayDriver $driver) => $driver->void(self::FORT_ID),
            // Explicit amount keeps this one POST (no remaining-refund pre-query).
            'Refund' => fn (GatewayDriver $driver) => $driver->refund(self::FORT_ID, Money::of('10.00', 'SAR')),
            // The disclaim half — supports() is false AND the primitive must throw.
            'CreateIntent' => fn (GatewayDriver $driver) => $driver->createIntent($this->context('probe-create-intent')),
        ];
    }

    protected function disclaimedCapabilities(): array
    {
        // APS has no PaymentIntent/client_secret model (design §0.8) — honest false.
        return ['CreateIntent'];
    }

    protected function statusFixtures(): array
    {
        return [
            ['native' => ['status' => '14'], 'expected' => PaymentStatus::Succeeded],
            ['native' => ['status' => '02'], 'expected' => PaymentStatus::RequiresCapture],
            ['native' => ['status' => '20'], 'expected' => PaymentStatus::Processing],
            ['native' => ['status' => '06'], 'expected' => PaymentStatus::Refunded],
            ['native' => ['status' => '08'], 'expected' => PaymentStatus::Canceled],
            ['native' => ['status' => '04'], 'expected' => PaymentStatus::Succeeded],
            ['native' => ['status' => '03'], 'expected' => PaymentStatus::Failed],
            // The response_code prefix WINS over a disagreeing status field.
            ['native' => ['response_code' => '14000', 'status' => '02'], 'expected' => PaymentStatus::Succeeded],
        ];
    }

    protected function mapNativeStatus(mixed $native): PaymentStatus
    {
        $shape = is_array($native) ? $native : [];

        return (new ApsStatusMapper)->fromFeedback($shape);
    }

    protected function unknownNativeStatus(): mixed
    {
        // A 2-digit status APS's payment vocabulary never emits (12 is the query envelope).
        return ['status' => '99'];
    }

    protected function determinismFixtures(): array
    {
        return [
            ['payload' => $this->signedWebhook('conformance-determinism'), 'headers' => []],
        ];
    }

    protected function webhookFixtures(): array
    {
        // The alternates-aware round-trip: createCheckoutSession keys the row on our
        // merchant_reference; a signed notification whose canonical reference is the DISTINCT
        // fort_id carries that merchant_reference as an alternate — matchable exactly as the
        // ingress fallback re-keys merchant_reference -> fort_id.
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
        // The RETURN+WEBHOOK COLLAPSE: both channels, built from the SAME stored
        // (merchant_reference) ref, round-trip it via the alternate AND synthesize the
        // IDENTICAL eventId (same canonical fort_id + status component + fixed sentinel).
        return [
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-collapse'),
                'webhook' => [
                    'payload' => fn (string $ref): string => $this->signedWebhook($ref),
                    'headers' => [],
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

    private function config(): ApsConfig
    {
        return ApsConfig::fromArray([
            'access_code' => self::ACCESS_CODE,
            'merchant_identifier' => self::MERCHANT_ID,
            'sha_request_phrase' => self::REQUEST_PHRASE,
            'sha_response_phrase' => self::RESPONSE_PHRASE,
            'sha_type' => 'sha256',
            'currencies' => ['SAR', 'AED', 'EGP', 'USD'],
            'defaults' => ['customer_email' => 'conformance@example.com', 'order_description' => 'Conformance'],
        ]);
    }

    /**
     * The base APS feedback param family carrying the stored merchant_reference + the distinct
     * fort_id — signed with the RESPONSE phrase (what APS would append).
     *
     * @return array<string, mixed>
     */
    private function feedback(string $merchantRef): array
    {
        $fields = [
            'command' => 'PURCHASE',
            'merchant_reference' => $merchantRef,
            'fort_id' => self::FORT_ID,
            'amount' => '10000',
            'currency' => 'SAR',
            'response_code' => '14000',
            'status' => '14',
            'response_message' => 'Success',
        ];
        $fields['signature'] = (new ApsSignature(self::REQUEST_PHRASE, self::RESPONSE_PHRASE))->signResponse($fields);

        return $fields;
    }

    /** A signed notification body (the signature is a body field). */
    private function signedWebhook(string $merchantRef): string
    {
        return (string) json_encode($this->feedback($merchantRef));
    }

    /**
     * A signed return query — the SAME param family as the webhook so both channels collapse.
     *
     * @return array<string, mixed>
     */
    private function signedReturn(string $merchantRef): array
    {
        return $this->feedback($merchantRef);
    }
}
