<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Feature\Conformance;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Gateways\Paymob\PaymobAuthTokenProvider;
use Gulf\Payments\Gateways\Paymob\PaymobConfig;
use Gulf\Payments\Gateways\Paymob\PaymobErrorMapper;
use Gulf\Payments\Gateways\Paymob\PaymobGateway;
use Gulf\Payments\Gateways\Paymob\PaymobHmac;
use Gulf\Payments\Gateways\Paymob\PaymobStatusMapper;
use Gulf\Payments\Gateways\Paymob\PaymobWebhookParser;
use Gulf\Payments\Testing\DriverConformanceTest;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Http;

/**
 * The REAL Paymob-driver conformance run (DESIGN §8), entirely network-free via
 * Laravel's Http::fake() (there is no SDK to stub). It exercises the two pieces
 * unique to Paymob relative to Stripe:
 *
 *  - the DISCLAIM half of the capability-honesty assertion (CreateIntent /
 *    Authorize are honestly false AND their primitives throw UnsupportedCapability
 *    — Stripe/Fake return [] disclaims, so this is the first driver to prove it);
 *  - the ALTERNATES-AWARE reference round-trip: the row is keyed on the Paymob
 *    ORDER id at initiation but the callback's canonical reference is the
 *    TRANSACTION id, so the round-trip matches via the order-id alternate exactly
 *    as WebhookController::ingest() would (Assertion 5), plus the return+webhook
 *    eventId COLLAPSE (Assertion 5b via returnFixtures()).
 */
final class PaymobDriverConformanceTest extends DriverConformanceTest
{
    private const HMAC_SECRET = 'paymob_conformance_hmac_secret_00';

    private const SECRET_KEY = 'sk_test_conformance';

    /** The order id the faked Create-Intention response echoes as its ledger key. */
    private const ORDER_ID = 265715202;

    /** The (distinct) transaction id the callbacks carry as their canonical ref. */
    private const TXN_ID = 192036465;

    /** HMAC-covered, identical across both channels so the eventId collapses. */
    private const CREATED_AT = '2024-06-13T11:33:44.592345';

    protected function makeDriver(): GatewayDriver
    {
        // Canned Create-Intention 201 + child-txn 200s for capture/void/refund. No
        // retrieve() endpoint is faked because the probes pass explicit amounts, so
        // no legacy-token inquiry is ever triggered (DESIGN §8).
        Http::fake([
            '*/v1/intention/' => Http::response($this->intentionResponse(), 201),
            '*/api/acceptance/capture' => Http::response($this->captureChild(), 200),
            '*/api/acceptance/void_refund/void' => Http::response($this->voidChild(), 200),
            '*/api/acceptance/void_refund/refund' => Http::response($this->refundChild(), 200),
        ]);

        $config = $this->config();
        $status = new PaymobStatusMapper;

        return new PaymobGateway(
            $config,
            $status,
            new PaymobErrorMapper,
            new PaymobWebhookParser($config, $status),
            // retrieve() is never exercised here (probes pass explicit amounts), so a
            // container-free array cache keeps makeDriver() independent of the bare
            // Orchestra TestCase's cache config.
            new PaymobAuthTokenProvider($config, new CacheRepository(new ArrayStore)),
        );
    }

    protected function capabilityProbes(): array
    {
        return [
            'HostedCheckout' => fn (GatewayDriver $driver) => $driver->createCheckoutSession($this->context('probe-checkout')),
            // Explicit amounts keep these one POST each (no retrieve() inquiry path).
            'Capture' => fn (GatewayDriver $driver) => $driver->capture((string) self::TXN_ID, Money::ofMinor(4000, 'EGP')),
            'Void' => fn (GatewayDriver $driver) => $driver->void((string) self::TXN_ID),
            'Refund' => fn (GatewayDriver $driver) => $driver->refund((string) self::TXN_ID, Money::ofMinor(1000, 'EGP')),
            // The disclaim half — supports() is false AND the primitive must throw.
            'CreateIntent' => fn (GatewayDriver $driver) => $driver->createIntent($this->context('probe-create-intent')),
            'Authorize' => fn (GatewayDriver $driver) => $driver->authorize($this->context('probe-authorize')),
        ];
    }

    protected function disclaimedCapabilities(): array
    {
        // Paymob's honest disclaims (DESIGN §2): the intention is not a client-
        // confirm intent, and Auth mode is a dashboard Integration-ID property.
        return ['CreateIntent', 'Authorize'];
    }

    protected function statusFixtures(): array
    {
        // Every row of the DESIGN §3 tuple table, plus the create-response status.
        return [
            ['native' => ['pending' => true], 'expected' => PaymentStatus::Processing],
            ['native' => ['success' => true, 'is_voided' => true], 'expected' => PaymentStatus::Canceled],
            ['native' => ['success' => true, 'is_refunded' => true], 'expected' => PaymentStatus::Refunded],
            ['native' => ['success' => true, 'is_auth' => true, 'is_capture' => false], 'expected' => PaymentStatus::RequiresCapture],
            ['native' => ['success' => true], 'expected' => PaymentStatus::Succeeded],
            ['native' => ['success' => false, 'pending' => false], 'expected' => PaymentStatus::Failed],
            ['native' => ['intention_status' => 'intended'], 'expected' => PaymentStatus::Created],
        ];
    }

    protected function mapNativeStatus(mixed $native): PaymentStatus
    {
        $mapper = new PaymobStatusMapper;
        $tuple = is_array($native) ? $native : [];

        if (array_key_exists('intention_status', $tuple)) {
            return $mapper->fromIntentionStatus((string) $tuple['intention_status']);
        }

        return $mapper->fromCallback(
            success: (bool) ($tuple['success'] ?? false),
            pending: (bool) ($tuple['pending'] ?? false),
            isAuth: (bool) ($tuple['is_auth'] ?? false),
            isCapture: (bool) ($tuple['is_capture'] ?? false),
            isRefunded: (bool) ($tuple['is_refunded'] ?? false),
            isVoided: (bool) ($tuple['is_voided'] ?? false),
        );
    }

    protected function unknownNativeStatus(): mixed
    {
        // The impossible tuple: a settled transaction cannot also be pending.
        return ['success' => true, 'pending' => true];
    }

    protected function determinismFixtures(): array
    {
        $payload = $this->signedWebhook($this->succeededObj((string) self::ORDER_ID));

        return [
            ['payload' => $payload, 'headers' => []],
        ];
    }

    protected function webhookFixtures(): array
    {
        return [
            // The CRITICAL alternates-aware round-trip: createCheckoutSession keys
            // the row on the ORDER id; a Transaction-Processed webhook whose canonical
            // reference is a DISTINCT txn id (obj.id) carries that order id as
            // obj.order.id — matchable via the order-id ALTERNATE exactly as the
            // ingress fallback would re-key order-id -> txn-id.
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-roundtrip-checkout'),
                'payload' => fn (string $ref): string => $this->signedWebhook($this->succeededObj($ref)),
                'headers' => [],
            ],
        ];
    }

    protected function returnFixtures(): array
    {
        // The RETURN+WEBHOOK COLLAPSE: both channels, built from the SAME stored
        // (order) reference, round-trip it via the order-id alternate AND synthesize
        // the IDENTICAL eventId (same canonical txn id + status + covered created_at).
        return [
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-collapse-checkout'),
                'webhook' => [
                    'payload' => fn (string $ref): string => $this->signedWebhook($this->succeededObj($ref)),
                    'headers' => [],
                ],
                'return' => [
                    'query' => fn (string $ref): array => $this->signedReturn($this->succeededQuery($ref)),
                    'headers' => [],
                ],
            ],
        ];
    }

    private function context(string $idempotencyKey): FlowContext
    {
        return new FlowContext(
            amount: Money::ofMinor(4000, 'EGP'),
            idempotencyKey: $idempotencyKey,
        );
    }

    private function config(): PaymobConfig
    {
        return new PaymobConfig(
            secretKey: self::SECRET_KEY,
            publicKey: 'pk_test_conformance',
            apiKey: 'legacy_api_key_conformance',
            hmacSecret: self::HMAC_SECRET,
            baseUrl: 'https://accept.paymob.com',
            integrationIds: ['card' => 4097558, 'wallet' => null],
            timeout: 30,
        );
    }

    /**
     * The faked Create-Intention 201 body — its intention_order_id is the ledger
     * key createCheckoutSession() produces (DESIGN §4).
     *
     * @return array<string, mixed>
     */
    private function intentionResponse(): array
    {
        return [
            'intention_order_id' => self::ORDER_ID,
            'id' => 'pi_test_conformance_0001',
            'client_secret' => 'egy_csk_test_conformance_0001',
            'status' => 'intended',
            'payment_keys' => [['integration' => 4097558, 'order_id' => self::ORDER_ID]],
            'special_reference' => 'conformance',
        ];
    }

    /**
     * The child transaction a capture / void / refund returns (a NEW txn id whose
     * parent_transaction points back at the original) — enough for the probe wraps.
     *
     * @return array<string, mixed>
     */
    private function captureChild(): array
    {
        return ['id' => 900003, 'is_capture' => true, 'success' => true, 'parent_transaction' => self::TXN_ID, 'amount_cents' => 4000, 'currency' => 'EGP'];
    }

    /**
     * @return array<string, mixed>
     */
    private function voidChild(): array
    {
        return ['id' => 900002, 'is_void' => true, 'success' => true, 'parent_transaction' => self::TXN_ID, 'currency' => 'EGP'];
    }

    /**
     * @return array<string, mixed>
     */
    private function refundChild(): array
    {
        return ['id' => 900001, 'is_refund' => true, 'success' => true, 'parent_transaction' => self::TXN_ID, 'amount_cents' => 1000, 'currency' => 'EGP'];
    }

    /**
     * A canonical succeeded Transaction-Processed `obj` node whose order.id is the
     * stored (order) reference and whose obj.id is the distinct txn id.
     *
     * @return array<string, mixed>
     */
    private function succeededObj(string $orderReference): array
    {
        return [
            'id' => self::TXN_ID,
            'pending' => false,
            'amount_cents' => 4000,
            'success' => true,
            'is_auth' => false,
            'is_capture' => false,
            'is_standalone_payment' => true,
            'is_voided' => false,
            'is_refunded' => false,
            'is_3d_secure' => true,
            'integration_id' => 4097558,
            'has_parent_transaction' => false,
            'error_occured' => false,
            'owner' => 302852,
            'created_at' => self::CREATED_AT,
            'currency' => 'EGP',
            'source_data' => ['pan' => '2346', 'type' => 'card', 'sub_type' => 'MasterCard'],
            'order' => ['id' => (int) $orderReference, 'merchant_order_id' => 'conformance'],
            'parent_transaction' => null,
        ];
    }

    /**
     * The flat GET-return twin of succeededObj() — identical VALUES so both
     * channels' HMAC concatenations and eventIds match.
     *
     * @return array<string, mixed>
     */
    private function succeededQuery(string $orderReference): array
    {
        return [
            'id' => (string) self::TXN_ID,
            'pending' => 'false',
            'amount_cents' => '4000',
            'success' => 'true',
            'is_auth' => 'false',
            'is_capture' => 'false',
            'is_standalone_payment' => 'true',
            'is_voided' => 'false',
            'is_refunded' => 'false',
            'is_3d_secure' => 'true',
            'integration_id' => '4097558',
            'has_parent_transaction' => 'false',
            'error_occured' => 'false',
            'owner' => '302852',
            'created_at' => self::CREATED_AT,
            'currency' => 'EGP',
            'source_data.pan' => '2346',
            'source_data.type' => 'card',
            'source_data.sub_type' => 'MasterCard',
            'order_id' => $orderReference,
        ];
    }

    /**
     * @param  array<string, mixed>  $obj
     */
    private function signedWebhook(array $obj): string
    {
        $hmac = (new PaymobHmac(self::HMAC_SECRET))->signWebhook($obj);

        return (string) json_encode(['type' => 'TRANSACTION', 'obj' => $obj, 'hmac' => $hmac]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function signedReturn(array $query): array
    {
        $query['hmac'] = (new PaymobHmac(self::HMAC_SECRET))->signReturn($query);

        return $query;
    }
}
