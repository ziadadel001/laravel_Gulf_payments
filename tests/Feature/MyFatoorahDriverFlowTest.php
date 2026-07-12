<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\HostedCheckoutFlow;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahConfig;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahErrorMapper;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahGateway;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahHmac;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahStatusMapper;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahWebhookParser;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Support\ConfigValidator;
use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/**
 * v2.3.0 (MyFatoorah) — the END-TO-END driver proof through the REAL package
 * plumbing (facade → HostedCheckoutFlow → MyFatoorahGateway → WebhookController),
 * entirely network-free via Http::fake() and genuinely-signed MyFatoorahHmac
 * callbacks.
 *
 * It exercises the SINGLE-AXIS reference model (DESIGN §4): the row is keyed on the
 * InvoiceId at initiation and NEVER re-keyed — every channel's canonical reference
 * IS that InvoiceId. The retrieve-based browser return (the redirect is UNSIGNED —
 * a server-side GetPaymentStatus is the integrity signal) collapses onto the SAME
 * dedupe slot as the webhook (no double-apply), and refunds hit MakeRefund keyed by
 * the InvoiceId.
 */
const MF_WEBHOOK_SECRET = 'myfatoorah_feature_secret_000001';
const MF_INVOICE_ID = '6409988';
const MF_PAYMENT_ID = '07076409988323998875';
const MF_CREATED_AT = '2026-01-01T00:00:00.0000000Z';

beforeEach(function (): void {
    $config = new MyFatoorahConfig(
        apiToken: 'SK_KWT_feature',
        webhookSecret: MF_WEBHOOK_SECRET,
        baseUrl: 'https://apitest.myfatoorah.com',
        timeout: 30,
    );
    $status = new MyFatoorahStatusMapper;

    $this->driver = new MyFatoorahGateway(
        $config,
        $status,
        new MyFatoorahErrorMapper,
        new MyFatoorahWebhookParser($config, $status),
    );

    // Config presence for ConfigValidator; the live driver is the extended one.
    config()->set('payments.gateways.myfatoorah', ['driver' => MyFatoorahGateway::class]);
    config()->set('payments.flows.pay_link_myfatoorah', [
        'gateway' => 'myfatoorah',
        'strategy' => 'hosted_checkout',
        'params' => ['mode' => 'payment'],
    ]);

    $driver = $this->driver;
    Payments::extend('myfatoorah', fn () => $driver);

    $manager = $this->app->make(GatewayManager::class);
    $manager->registerFlow(HostedCheckoutFlow::name(), HostedCheckoutFlow::class);
    $manager->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class);

    Route::post('payments/webhook/{gateway}', WebhookController::class)
        ->middleware('api')->name('payments.webhook');
    Route::get('payments/webhook/{gateway}/return', [WebhookController::class, 'return'])
        ->middleware('api')->name('payments.webhook.return');
});

/** The faked SendPayment 200 envelope — its Data.InvoiceId is the ledger key. */
function mfFlowSendPaymentEnvelope(): array
{
    return [
        'IsSuccess' => true,
        'Message' => 'Invoice Created Successfully!',
        'ValidationErrors' => null,
        'Data' => [
            'InvoiceId' => (int) MF_INVOICE_ID,
            'InvoiceURL' => 'https://apitest.myfatoorah.com/ie/'.MF_INVOICE_ID,
            'CustomerReference' => 'feature',
        ],
    ];
}

/** The faked GetPaymentStatus 200 envelope (a Paid invoice, one matched attempt). */
function mfFlowGetPaymentStatusEnvelope(): array
{
    return [
        'IsSuccess' => true,
        'Message' => 'Success',
        'Data' => [
            'InvoiceId' => (int) MF_INVOICE_ID,
            'InvoiceStatus' => 'Paid',
            'InvoiceValue' => 10.0,
            'InvoiceTransactions' => [[
                'PaymentId' => MF_PAYMENT_ID,
                'TransactionStatus' => 'Succss',
                'TransactionDate' => MF_CREATED_AT,
                'Currency' => 'KWD',
                'PaidCurrency' => 'KWD',
            ]],
        ],
    ];
}

/** A canonical succeeded PAYMENT_STATUS_CHANGED `Data` node (webhook vocab). */
function mfFlowPaymentData(): array
{
    return [
        'Invoice' => ['Id' => MF_INVOICE_ID, 'Status' => 'PAID', 'ExternalIdentifier' => 'feature'],
        'Transaction' => ['Status' => 'SUCCESS', 'PaymentId' => MF_PAYMENT_ID],
        'Amount' => ['BaseCurrency' => 'KWD', 'ValueInBaseCurrency' => '10'],
    ];
}

/** The full signed Webhook V2 body (Event envelope + Data node). */
function mfFlowWebhookBody(): array
{
    return [
        'Event' => [
            'Code' => 1,
            'Name' => 'PAYMENT_STATUS_CHANGED',
            'CreationDate' => MF_CREATED_AT,
            'Reference' => 'WH-128044',
        ],
        'Data' => mfFlowPaymentData(),
    ];
}

/** The MyFatoorah-Signature header for a payment webhook (genuinely computed). */
function mfFlowWebhookHeaders(?string $signature = null): array
{
    $signature ??= (new MyFatoorahHmac(MF_WEBHOOK_SECRET))->signPayment(mfFlowPaymentData());

    return ['MyFatoorah-Signature' => $signature];
}

function initiateMyFatoorahCheckout(string $idem): Payment
{
    Http::fake(['*/v2/SendPayment' => Http::response(mfFlowSendPaymentEnvelope(), 200)]);

    Payments::flow('pay_link_myfatoorah')
        ->charge(Money::of('10.000', 'KWD'))
        ->idempotencyKey($idem)
        ->execute();

    return Payment::query()->where('idempotency_key', $idem)->firstOrFail();
}

it('initiates a hosted checkout redirect to the InvoiceURL and keys the row on the InvoiceId', function (): void {
    Http::fake(['*/v2/SendPayment' => Http::response(mfFlowSendPaymentEnvelope(), 200)]);

    $pending = Payments::flow('pay_link_myfatoorah')
        ->charge(Money::of('10.000', 'KWD'))
        ->idempotencyKey('mf-init')
        ->execute();

    expect($pending->requiresAction())->toBeTrue()
        ->and($pending->redirectUrl())->toContain('/ie/'.MF_INVOICE_ID)
        ->and($pending->status())->toBe(PaymentStatus::Created);

    $row = Payment::query()->where('idempotency_key', 'mf-init')->firstOrFail();
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and($row->gatewayReference())->toBe(MF_INVOICE_ID);

    // The SendPayment body carried the MAJOR-unit decimal string, currency, the
    // LNK notification option, the idempotency key as CustomerReference, and the
    // self-wired webhook route.
    Http::assertSent(function ($request): bool {
        $body = $request->data();

        return str_ends_with($request->url(), '/v2/SendPayment')
            && $body['InvoiceValue'] === '10.000'
            && $body['DisplayCurrencyIso'] === 'KWD'
            && $body['NotificationOption'] === 'LNK'
            && $body['CustomerReference'] === 'mf-init'
            && str_ends_with((string) $body['WebhookUrl'], '/payments/webhook/myfatoorah');
    });
});

it('advances to Succeeded on a valid-signature PAYMENT_STATUS_CHANGED webhook (single-axis, no re-key)', function (): void {
    $row = initiateMyFatoorahCheckout('mf-webhook');
    expect($row->gatewayReference())->toBe(MF_INVOICE_ID);

    $this->postJson('payments/webhook/myfatoorah', mfFlowWebhookBody(), mfFlowWebhookHeaders())->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->gatewayReference())->toBe(MF_INVOICE_ID)   // never re-keyed (single axis)
        ->and(WebhookEvent::query()->count())->toBe(1);
});

it('collapses the retrieve-confirmed browser return onto the webhook dedupe slot (no double-apply)', function (): void {
    $row = initiateMyFatoorahCheckout('mf-collapse');

    // Webhook first: claims the slot, advances to Succeeded.
    $this->postJson('payments/webhook/myfatoorah', mfFlowWebhookBody(), mfFlowWebhookHeaders())->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and(WebhookEvent::query()->count())->toBe(1);

    // The UNSIGNED browser return performs a SERVER-SIDE GetPaymentStatus and
    // synthesizes the IDENTICAL eventId → a clean duplicate no-op (200), NOT a
    // second application.
    Http::fake(['*/v2/GetPaymentStatus' => Http::response(mfFlowGetPaymentStatusEnvelope(), 200)]);

    $this->get('payments/webhook/myfatoorah/return?paymentId='.MF_PAYMENT_ID)->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and(WebhookEvent::query()->count())->toBe(1); // still ONE slot — collapsed
});

it('400s a bad-signature webhook and leaves the row untouched', function (): void {
    $row = initiateMyFatoorahCheckout('mf-badsig');

    $this->postJson('payments/webhook/myfatoorah', mfFlowWebhookBody(), mfFlowWebhookHeaders('deadbeefdeadbeefdeadbeef'))
        ->assertStatus(400);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and($row->gatewayReference())->toBe(MF_INVOICE_ID)
        ->and(WebhookEvent::query()->count())->toBe(0);
});

it('sends a partial and a full refund to MakeRefund keyed by the InvoiceId', function (): void {
    initiateMyFatoorahCheckout('mf-refund');

    Http::fake([
        '*/v2/GetPaymentStatus' => Http::response(mfFlowGetPaymentStatusEnvelope(), 200),
        '*/v2/MakeRefund' => Http::response([
            'IsSuccess' => true,
            'Message' => 'Refund Created Successfully!',
            'Data' => ['Key' => MF_INVOICE_ID, 'RefundId' => 246275, 'Amount' => 4.0],
        ], 200),
    ]);

    // Partial: an explicit amount → MakeRefund directly (no inquiry).
    $partial = $this->driver->refund(MF_INVOICE_ID, Money::of('4.000', 'KWD'), 'customer_request');
    expect($partial->status())->toBe(PaymentStatus::Refunded)
        ->and($partial->amountRefunded()?->minorUnits())->toBe(4000)
        ->and($partial->amountRefunded()?->currency())->toBe('KWD');

    // Full: null amount → resolve InvoiceValue via one GetPaymentStatus, then MakeRefund.
    $full = $this->driver->refund(MF_INVOICE_ID, null);
    expect($full->status())->toBe(PaymentStatus::Refunded);

    Http::assertSent(fn ($r): bool => str_ends_with($r->url(), '/v2/MakeRefund')
        && $r->data()['Key'] === MF_INVOICE_ID
        && $r->data()['KeyType'] === 'InvoiceId'
        && $r->data()['Amount'] === '4.000');
    Http::assertSent(fn ($r): bool => str_ends_with($r->url(), '/v2/GetPaymentStatus')
        && $r->data()['Key'] === MF_INVOICE_ID
        && $r->data()['KeyType'] === 'InvoiceId');
});

/**
 * Build a signed REFUND_STATUS_CHANGED (Code 2) delivery for the InvoiceId:
 * [body array, headers]. $perRefundAmount is the SINGLE refund's amount — the
 * value the pre-fix bug used to overwrite the cumulative ledger absolutely.
 *
 * @return array{0: array<string, mixed>, 1: array<string, string>}
 */
function mfFlowRefundDelivery(string $refundId, string $perRefundAmount): array
{
    $data = [
        'Refund' => ['Id' => $refundId, 'Status' => 'REFUNDED'],
        'Amount' => ['ValueInBaseCurrency' => $perRefundAmount, 'BaseCurrency' => 'KWD'],
        'ReferencedInvoice' => ['Id' => MF_INVOICE_ID], // the ORIGINAL invoice — the row key
    ];

    $body = [
        'Event' => [
            'Code' => 2,
            'Name' => 'REFUND_STATUS_CHANGED',
            'CreationDate' => '2026-01-02T00:00:00.0000000Z', // newer than the payment → not stale
            'Reference' => 'WH-REFUND-'.$refundId,
        ],
        'Data' => $data,
    ];

    $sig = (new MyFatoorahHmac(MF_WEBHOOK_SECRET))->signRefund($data);

    return [$body, ['MyFatoorah-Signature' => $sig]];
}

it('does NOT regress the cumulative refund ledger when a signed Code-2 webhook replays a per-refund amount', function (): void {
    // REGRESSION for the v2.3.0 pre-tag BLOCKER (judge M2): MyFatoorah's Code-2
    // refund webhook carries a PER-REFUND amount. Before the fix it flowed through
    // the main transitioner and set amount_refunded ABSOLUTELY, regressing the
    // cumulative on the 2nd+ partial (8.000 -> 4.000) and demoting the row. The
    // parser now emits NO amountRefunded on a refund event (status confirmation
    // only), so the API-owned cumulative is preserved.
    $row = initiateMyFatoorahCheckout('mf-refund-regression');

    // Confirm via the retrieve-based return so amount_captured = 10.000 (fromInquiry
    // emits it) — the base the refund-status resolution reads. lastEventAt becomes
    // 2026-01-01, older than the refund webhook below.
    Http::fake(['*/v2/GetPaymentStatus' => Http::response(mfFlowGetPaymentStatusEnvelope(), 200)]);
    $this->get('payments/webhook/myfatoorah/return?paymentId='.MF_PAYMENT_ID)->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->amountCaptured()?->minorUnits())->toBe(10000);

    // Two REAL 4.000 KWD partial refunds through the facade → cumulative 8.000.
    Http::fake(['*/v2/MakeRefund' => Http::response([
        'IsSuccess' => true,
        'Message' => 'Refund Created Successfully!',
        'Data' => ['Key' => MF_INVOICE_ID, 'RefundId' => 1, 'Amount' => 4.0],
    ], 200)]);
    Payments::refund($row->uuid(), Money::of('4.000', 'KWD'), 'partial_1');
    Payments::refund($row->uuid(), Money::of('4.000', 'KWD'), 'partial_2');
    $row->refresh();
    expect($row->amountRefunded()?->minorUnits())->toBe(8000)
        ->and($row->status())->toBe(PaymentStatus::PartiallyRefunded);

    // The signed Code-2 webhook for the 2nd partial (per-refund 4.000) now arrives.
    // Pre-fix this overwrote amount_refunded 8.000 -> 4.000; post-fix it is a pure
    // status confirmation that touches no amount.
    [$body, $headers] = mfFlowRefundDelivery('111148', '4');
    $this->postJson('payments/webhook/myfatoorah', $body, $headers)->assertStatus(200);

    $row->refresh();
    expect($row->amountRefunded()?->minorUnits())->toBe(8000)          // PRESERVED, not regressed
        ->and($row->status())->toBe(PaymentStatus::PartiallyRefunded); // never demoted
});

it('fails a disclaimed-capability flow (payment_intent on myfatoorah) LOUDLY at ConfigValidator boot', function (): void {
    // pay_now requires Capability::CreateIntent, which MyFatoorah honestly disclaims
    // (v2 has no embedded/intent primitive) — pointing it at myfatoorah must fail
    // the boot-time validation, not a live charge.
    config()->set('payments.flows.pay_now', [
        'gateway' => 'myfatoorah',
        'strategy' => 'payment_intent',
        'params' => [],
    ]);

    $validator = $this->app->make(ConfigValidator::class);

    expect(fn () => $validator->validate())->toThrow(UnsupportedCapability::class);
});
