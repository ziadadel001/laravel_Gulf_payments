<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Feature\Conformance;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahConfig;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahErrorMapper;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahGateway;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahHmac;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahStatusMapper;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahWebhookParser;
use Gulf\Payments\Testing\DriverConformanceTest;
use Illuminate\Support\Facades\Http;

/**
 * The REAL MyFatoorah-driver conformance run (DESIGN §9), entirely network-free via
 * Laravel's Http::fake() (there is no SDK to stub). It exercises the pieces unique
 * to MyFatoorah relative to Stripe/Paymob:
 *
 *  - the DISCLAIM half of the capability-honesty assertion actually RUNS —
 *    CreateIntent / Authorize / Capture / Void are honestly false AND their
 *    primitives throw UnsupportedCapability (v2 has no capture/void/intent endpoint);
 *  - BOTH status vocabularies (webhook table A + REST inquiry table B) through one
 *    {channel, invoice, transaction} native shape;
 *  - the SINGLE-AXIS reference round-trip: the row is keyed on the InvoiceId at
 *    initiation and every channel's canonical reference IS that same InvoiceId, so
 *    the round-trip is the strict canonical-equality degenerate ([] alternates);
 *  - the RETRIEVE-BASED return+webhook eventId COLLAPSE (Assertion 5b): the browser
 *    return's integrity signal is a server-side GetPaymentStatus, and the §5b
 *    fixed-sentinel dedupe key makes it synthesize the SAME eventId as the webhook.
 */
final class MyFatoorahDriverConformanceTest extends DriverConformanceTest
{
    private const WEBHOOK_SECRET = 'myfatoorah_conformance_secret_00';

    private const API_TOKEN = 'SK_KWT_conformance';

    /** The InvoiceId the faked SendPayment echoes — the single ledger key (DESIGN §4). */
    private const INVOICE_ID = 6409988;

    /** The per-attempt PaymentId — the return's query input AND a dedupe component. */
    private const PAYMENT_ID = '07076409988323998875';

    private const CREATED_AT = '2026-01-01T00:00:00.0000000Z';

    protected function makeDriver(): GatewayDriver
    {
        // Canned v2 envelopes for the three endpoints the probes / fixtures touch.
        // The disclaimed probes (capture/void/create-intent/authorize) throw BEFORE
        // any HTTP, and the claimed Refund probe passes an explicit amount, so no
        // GetPaymentStatus is triggered by it.
        Http::fake([
            '*/v2/SendPayment' => Http::response($this->sendPaymentResponse(), 200),
            '*/v2/GetPaymentStatus' => Http::response($this->getPaymentStatusResponse(), 200),
            '*/v2/MakeRefund' => Http::response($this->makeRefundResponse(), 200),
        ]);

        $config = $this->config();
        $status = new MyFatoorahStatusMapper;

        return new MyFatoorahGateway(
            $config,
            $status,
            new MyFatoorahErrorMapper,
            new MyFatoorahWebhookParser($config, $status),
        );
    }

    protected function capabilityProbes(): array
    {
        return [
            'HostedCheckout' => fn (GatewayDriver $driver) => $driver->createCheckoutSession($this->context('probe-checkout')),
            // Explicit amount keeps this one POST (no GetPaymentStatus resolution).
            'Refund' => fn (GatewayDriver $driver) => $driver->refund('123456', Money::of('1.000', 'KWD')),
            // The disclaim half — supports() is false AND the primitive must throw.
            'CreateIntent' => fn (GatewayDriver $driver) => $driver->createIntent($this->context('probe-create-intent')),
            'Authorize' => fn (GatewayDriver $driver) => $driver->authorize($this->context('probe-authorize')),
            'Capture' => fn (GatewayDriver $driver) => $driver->capture('123456'),
            'Void' => fn (GatewayDriver $driver) => $driver->void('123456'),
        ];
    }

    protected function disclaimedCapabilities(): array
    {
        // v2 is capture-on-pay with no CapturePayment/VoidPayment endpoint and no
        // embedded/intent primitive (DESIGN §2) — all four are honest false.
        return ['CreateIntent', 'Authorize', 'Capture', 'Void'];
    }

    protected function statusFixtures(): array
    {
        // Table A (webhook vocab) + table B (REST inquiry vocab) + the create status.
        return [
            ['native' => ['channel' => 'webhook', 'transaction' => 'SUCCESS'], 'expected' => PaymentStatus::Succeeded],
            ['native' => ['channel' => 'webhook', 'transaction' => 'FAILED'], 'expected' => PaymentStatus::Failed],
            ['native' => ['channel' => 'webhook', 'transaction' => 'CANCELED'], 'expected' => PaymentStatus::Canceled],
            ['native' => ['channel' => 'webhook', 'invoice' => 'PAID'], 'expected' => PaymentStatus::Succeeded],
            ['native' => ['channel' => 'webhook', 'invoice' => 'PENDING'], 'expected' => PaymentStatus::Processing],
            ['native' => ['channel' => 'inquiry', 'invoice' => 'Paid'], 'expected' => PaymentStatus::Succeeded],
            ['native' => ['channel' => 'inquiry', 'invoice' => 'Expired'], 'expected' => PaymentStatus::Expired],
            ['native' => ['channel' => 'inquiry', 'invoice' => 'Canceled'], 'expected' => PaymentStatus::Canceled],
            ['native' => ['channel' => 'inquiry', 'invoice' => 'Pending', 'transaction' => 'Succss'], 'expected' => PaymentStatus::Succeeded],
            ['native' => ['channel' => 'inquiry', 'invoice' => 'Pending', 'transaction' => 'Success'], 'expected' => PaymentStatus::Succeeded],
            ['native' => ['channel' => 'inquiry', 'invoice' => 'Pending', 'transaction' => 'Failed'], 'expected' => PaymentStatus::Failed],
            ['native' => ['channel' => 'inquiry', 'invoice' => 'Pending', 'transaction' => 'InProgress'], 'expected' => PaymentStatus::Processing],
            ['native' => ['channel' => 'create'], 'expected' => PaymentStatus::Created],
        ];
    }

    protected function mapNativeStatus(mixed $native): PaymentStatus
    {
        $mapper = new MyFatoorahStatusMapper;
        $shape = is_array($native) ? $native : [];
        $channel = $shape['channel'] ?? 'webhook';

        if ($channel === 'create') {
            return $mapper->fromCreate();
        }

        if ($channel === 'inquiry') {
            return $mapper->fromInquiry(
                (string) ($shape['invoice'] ?? ''),
                isset($shape['transaction']) ? (string) $shape['transaction'] : null,
            );
        }

        return $mapper->fromWebhook(
            isset($shape['invoice']) ? (string) $shape['invoice'] : null,
            isset($shape['transaction']) ? (string) $shape['transaction'] : null,
        );
    }

    protected function unknownNativeStatus(): mixed
    {
        // A transaction status vocab MyFatoorah never emits.
        return ['channel' => 'webhook', 'transaction' => 'TOTALLY_BOGUS'];
    }

    protected function determinismFixtures(): array
    {
        $payload = $this->signedPaymentPayload($this->paymentData((string) self::INVOICE_ID));

        return [
            ['payload' => $payload, 'headers' => $this->paymentHeaders($payload)],
        ];
    }

    protected function webhookFixtures(): array
    {
        // Single-axis round-trip: createCheckoutSession keys the row on the InvoiceId;
        // a PAYMENT_STATUS_CHANGED webhook whose Data.Invoice.Id IS that InvoiceId
        // round-trips it directly (alternateReferences === [] → strict canonical
        // equality, exactly right for a single-axis driver).
        return [
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-roundtrip'),
                'payload' => fn (string $ref): string => $this->signedPaymentPayload($this->paymentData($ref)),
                'headers' => fn (string $payload): array => $this->paymentHeaders($payload),
            ],
        ];
    }

    protected function returnFixtures(): array
    {
        // The RETRIEVE-BASED collapse (Assertion 5b): the webhook side is signed; the
        // return side carries only ?paymentId, and the faked GetPaymentStatus resolves
        // the SAME InvoiceId + matched attempt, so both channels synthesize the
        // IDENTICAL eventId (same InvoiceId + "succeeded:{PaymentId}" + fixed sentinel).
        return [
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-collapse'),
                'webhook' => [
                    'payload' => fn (string $ref): string => $this->signedPaymentPayload($this->paymentData($ref)),
                    'headers' => fn (string $payload): array => $this->paymentHeaders($payload),
                ],
                'return' => [
                    'query' => fn (string $ref): array => ['paymentId' => self::PAYMENT_ID],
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

    private function config(): MyFatoorahConfig
    {
        return new MyFatoorahConfig(
            apiToken: self::API_TOKEN,
            webhookSecret: self::WEBHOOK_SECRET,
            baseUrl: 'https://apitest.myfatoorah.com',
            timeout: 30,
        );
    }

    /**
     * The faked SendPayment 200 envelope — its Data.InvoiceId is the ledger key
     * createCheckoutSession() produces (DESIGN §4).
     *
     * @return array<string, mixed>
     */
    private function sendPaymentResponse(): array
    {
        return [
            'IsSuccess' => true,
            'Message' => 'Invoice Created Successfully!',
            'ValidationErrors' => null,
            'Data' => [
                'InvoiceId' => self::INVOICE_ID,
                'InvoiceURL' => 'https://apitest.myfatoorah.com/ie/'.self::INVOICE_ID,
                'CustomerReference' => 'conformance',
                'UserDefinedField' => null,
            ],
        ];
    }

    /**
     * The faked GetPaymentStatus 200 envelope for the return confirmation — a Paid
     * invoice with one attempt whose PaymentId matches the return's ?paymentId.
     *
     * @return array<string, mixed>
     */
    private function getPaymentStatusResponse(): array
    {
        return [
            'IsSuccess' => true,
            'Message' => 'Success',
            'Data' => [
                'InvoiceId' => self::INVOICE_ID,
                'InvoiceStatus' => 'Paid',
                'InvoiceValue' => 100.0,
                'CustomerReference' => 'conformance',
                'InvoiceTransactions' => [[
                    'PaymentId' => self::PAYMENT_ID,
                    'TransactionStatus' => 'Succss',
                    'TransactionDate' => '2026-01-01T00:00:05.000Z',
                    'Currency' => 'KWD',
                    'PaidCurrency' => 'KWD',
                ]],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function makeRefundResponse(): array
    {
        return [
            'IsSuccess' => true,
            'Message' => 'Refund Created Successfully!',
            'ValidationErrors' => null,
            'Data' => [
                'Key' => (string) self::INVOICE_ID,
                'RefundId' => 246275,
                'RefundReference' => '2026000012',
                'Amount' => 1.0,
                'Comment' => null,
            ],
        ];
    }

    /**
     * A canonical succeeded PAYMENT_STATUS_CHANGED `Data` node whose Invoice.Id is
     * the stored InvoiceId (the ONE reference for every channel).
     *
     * @return array<string, mixed>
     */
    private function paymentData(string $invoiceId): array
    {
        return [
            'Invoice' => ['Id' => $invoiceId, 'Status' => 'PAID', 'ExternalIdentifier' => 'conformance'],
            'Transaction' => ['Status' => 'SUCCESS', 'PaymentId' => self::PAYMENT_ID],
            'Amount' => ['BaseCurrency' => 'KWD', 'ValueInBaseCurrency' => '100'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function signedPaymentPayload(array $data): string
    {
        return (string) json_encode([
            'Event' => [
                'Code' => 1,
                'Name' => 'PAYMENT_STATUS_CHANGED',
                'CreationDate' => self::CREATED_AT,
                'Reference' => 'WH-128044',
            ],
            'Data' => $data,
        ]);
    }

    /**
     * Compute the MyFatoorah-Signature header FROM the final payload bytes (the
     * Stripe-style computed-header case): decode the payload, sign its Data node.
     *
     * @return array<string, mixed>
     */
    private function paymentHeaders(string $payload): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($payload, true);
        $data = is_array($decoded['Data'] ?? null) ? $decoded['Data'] : [];

        return ['myfatoorah-signature' => [(new MyFatoorahHmac(self::WEBHOOK_SECRET))->signPayment($data)]];
    }
}
