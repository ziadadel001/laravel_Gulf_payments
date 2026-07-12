<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\HostedCheckoutFlow;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Gateways\Paymob\PaymobAuthTokenProvider;
use Gulf\Payments\Gateways\Paymob\PaymobConfig;
use Gulf\Payments\Gateways\Paymob\PaymobErrorMapper;
use Gulf\Payments\Gateways\Paymob\PaymobGateway;
use Gulf\Payments\Gateways\Paymob\PaymobHmac;
use Gulf\Payments\Gateways\Paymob\PaymobStatusMapper;
use Gulf\Payments\Gateways\Paymob\PaymobWebhookParser;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Support\ConfigValidator;
use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/**
 * v2.2.0 (Paymob) — the END-TO-END driver proof through the REAL package plumbing
 * (facade → HostedCheckoutFlow → PaymobGateway → WebhookController), entirely
 * network-free via Http::fake() and genuinely-signed PaymobHmac callbacks.
 *
 * It exercises the make-or-break reference progression (DESIGN §4): the row is
 * keyed on the Paymob ORDER id at initiation, then the FIRST Transaction-Processed
 * webhook (canonical reference = the TXN id) re-keys it order-id → txn-id via the
 * alternate-reference fallback and advances it to Succeeded; the browser return for
 * the same transaction collapses onto the SAME dedupe slot (no double-apply); and
 * refund/void/capture off the confirmed row hit the right endpoint with the txn id.
 */
const PAYMOB_HMAC = 'paymob_feature_hmac_secret_000001';
const PAYMOB_ORDER_ID = '265715202';
const PAYMOB_TXN_ID = '192036465';
const PAYMOB_CREATED_AT = '2024-06-13T11:33:44.592345';

beforeEach(function (): void {
    $config = new PaymobConfig(
        secretKey: 'sk_test_feature',
        publicKey: 'pk_test_feature',
        apiKey: 'legacy_feature',
        hmacSecret: PAYMOB_HMAC,
        baseUrl: 'https://accept.paymob.com',
        integrationIds: ['card' => 4097558, 'wallet' => null],
        timeout: 30,
    );
    $status = new PaymobStatusMapper;

    $this->driver = new PaymobGateway(
        $config,
        $status,
        new PaymobErrorMapper,
        new PaymobWebhookParser($config, $status),
        new PaymobAuthTokenProvider($config, $this->app->make(CacheRepository::class)),
    );

    // Config presence for ConfigValidator; the live driver is the extended one.
    config()->set('payments.gateways.paymob', ['driver' => PaymobGateway::class]);
    config()->set('payments.flows.pay_link_paymob', [
        'gateway' => 'paymob',
        'strategy' => 'hosted_checkout',
        'params' => ['mode' => 'payment'],
    ]);

    $driver = $this->driver;
    Payments::extend('paymob', fn () => $driver);

    $manager = $this->app->make(GatewayManager::class);
    $manager->registerFlow(HostedCheckoutFlow::name(), HostedCheckoutFlow::class);
    $manager->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class);

    Route::post('payments/webhook/{gateway}', WebhookController::class)
        ->middleware('api')->name('payments.webhook');
    Route::get('payments/webhook/{gateway}/return', [WebhookController::class, 'return'])
        ->middleware('api')->name('payments.webhook.return');
});

/** A canonical succeeded Transaction-Processed `obj` node (nested, POST webhook). */
function paymobSucceededObj(): array
{
    return [
        'id' => (int) PAYMOB_TXN_ID,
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
        'created_at' => PAYMOB_CREATED_AT,
        'currency' => 'EGP',
        'source_data' => ['pan' => '2346', 'type' => 'card', 'sub_type' => 'MasterCard'],
        'order' => ['id' => (int) PAYMOB_ORDER_ID, 'merchant_order_id' => 'feature'],
        'parent_transaction' => null,
    ];
}

/** The signed POST webhook body (hmac top-level). */
function paymobWebhookBody(?string $hmac = null): array
{
    $obj = paymobSucceededObj();
    $hmac ??= (new PaymobHmac(PAYMOB_HMAC))->signWebhook($obj);

    return ['type' => 'TRANSACTION', 'obj' => $obj, 'hmac' => $hmac];
}

/**
 * The flat GET-return twin. Deliberately DOT-FREE (no source_data.* keys): PHP's
 * query-string parser rewrites '.' in a param NAME to '_', so a return carrying
 * source_data.pan would arrive mangled through the HTTP layer. The eventId collapse
 * does NOT depend on source_data (it is txn-id + status + created_at), so omitting
 * it here proves the collapse through the real route without fighting the framework
 * (the parser's dotted-key handling is covered directly in the conformance test).
 */
function paymobFlowReturnQuery(): array
{
    $query = [
        'id' => PAYMOB_TXN_ID,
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
        'created_at' => PAYMOB_CREATED_AT,
        'currency' => 'EGP',
        'order_id' => PAYMOB_ORDER_ID,
    ];
    $query['hmac'] = (new PaymobHmac(PAYMOB_HMAC))->signReturn($query);

    return $query;
}

function initiatePaymobCheckout(string $idem): Payment
{
    Http::fake([
        '*/v1/intention/' => Http::response([
            'intention_order_id' => (int) PAYMOB_ORDER_ID,
            'id' => 'pi_test_feature_0001',
            'client_secret' => 'egy_csk_test_feature_0001',
            'status' => 'intended',
        ], 201),
    ]);

    Payments::flow('pay_link_paymob')
        ->charge(Money::ofMinor(4000, 'EGP'))
        ->idempotencyKey($idem)
        ->execute();

    return Payment::query()->where('idempotency_key', $idem)->firstOrFail();
}

it('initiates a hosted checkout as a Unified Checkout redirect and keys the row on the order id', function (): void {
    Http::fake([
        '*/v1/intention/' => Http::response([
            'intention_order_id' => (int) PAYMOB_ORDER_ID,
            'id' => 'pi_test_feature_0001',
            'client_secret' => 'egy_csk_test_feature_0001',
            'status' => 'intended',
        ], 201),
    ]);

    $pending = Payments::flow('pay_link_paymob')
        ->charge(Money::ofMinor(4000, 'EGP'))
        ->idempotencyKey('pm-init')
        ->execute();

    expect($pending->requiresAction())->toBeTrue()
        ->and($pending->redirectUrl())->toContain('/unifiedcheckout/')
        ->and($pending->redirectUrl())->toContain('clientSecret=egy_csk_test_feature_0001')
        ->and($pending->redirectUrl())->toContain('publicKey=pk_test_feature')
        ->and($pending->status())->toBe(PaymentStatus::Created);

    $row = Payment::query()->where('idempotency_key', 'pm-init')->firstOrFail();
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and($row->gatewayReference())->toBe(PAYMOB_ORDER_ID);

    // The intention body carried the minor amount, currency, special_reference and
    // the configured integration id as payment_methods.
    Http::assertSent(function ($request): bool {
        $body = $request->data();

        return str_ends_with($request->url(), '/v1/intention/')
            && $body['amount'] === 4000
            && $body['currency'] === 'EGP'
            && $body['special_reference'] === 'pm-init'
            && $body['payment_methods'] === [4097558]
            && str_ends_with((string) $body['notification_url'], '/payments/webhook/paymob');
    });
});

it('re-keys order-id → txn-id and advances to Succeeded on a valid-HMAC Transaction Processed webhook', function (): void {
    $row = initiatePaymobCheckout('pm-webhook');
    expect($row->gatewayReference())->toBe(PAYMOB_ORDER_ID);

    $this->postJson('payments/webhook/paymob', paymobWebhookBody())->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->gatewayReference())->toBe(PAYMOB_TXN_ID)   // upgraded order-id → txn-id
        ->and($row->amountCaptured()->minorUnits())->toBe(4000)
        ->and(WebhookEvent::query()->count())->toBe(1);
});

it('collapses the browser return onto the same dedupe slot as the webhook (no double-apply)', function (): void {
    $row = initiatePaymobCheckout('pm-collapse');

    // Webhook first: claims the slot, re-keys + advances to Succeeded.
    $this->postJson('payments/webhook/paymob', paymobWebhookBody())->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->gatewayReference())->toBe(PAYMOB_TXN_ID);
    $slotCount = WebhookEvent::query()->count();
    expect($slotCount)->toBe(1);

    // The browser return for the SAME transaction synthesizes the IDENTICAL eventId
    // → a clean duplicate no-op (200), NOT a second application.
    $this->get('payments/webhook/paymob/return?'.http_build_query(paymobFlowReturnQuery()))
        ->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and(WebhookEvent::query()->count())->toBe(1); // still ONE slot — collapsed
});

it('400s a bad-HMAC callback and leaves the row untouched', function (): void {
    $row = initiatePaymobCheckout('pm-badhmac');

    $this->postJson('payments/webhook/paymob', paymobWebhookBody(hmac: 'deadbeefdeadbeef'))
        ->assertStatus(400);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and($row->gatewayReference())->toBe(PAYMOB_ORDER_ID)
        ->and(WebhookEvent::query()->count())->toBe(0);
});

it('sends refund / void / capture off the confirmed row to the right endpoint with the txn id', function (): void {
    $row = initiatePaymobCheckout('pm-ops');
    $this->postJson('payments/webhook/paymob', paymobWebhookBody())->assertStatus(200);
    $row->refresh();
    $txn = $row->gatewayReference();
    expect($txn)->toBe(PAYMOB_TXN_ID);

    Http::fake([
        '*/api/acceptance/void_refund/refund' => Http::response(['id' => 900001, 'is_refund' => true, 'parent_transaction' => (int) PAYMOB_TXN_ID, 'amount_cents' => 1000, 'currency' => 'EGP'], 200),
        '*/api/acceptance/void_refund/void' => Http::response(['id' => 900002, 'is_void' => true, 'parent_transaction' => (int) PAYMOB_TXN_ID, 'currency' => 'EGP'], 200),
        '*/api/acceptance/capture' => Http::response(['id' => 900003, 'is_capture' => true, 'parent_transaction' => (int) PAYMOB_TXN_ID, 'amount_cents' => 4000, 'currency' => 'EGP'], 200),
    ]);

    $refund = $this->driver->refund($txn, Money::ofMinor(1000, 'EGP'), 'customer_request');
    expect($refund->status())->toBe(PaymentStatus::Refunded)
        ->and($refund->amountRefunded()->minorUnits())->toBe(1000);

    $void = $this->driver->void($txn);
    expect($void->status())->toBe(PaymentStatus::Canceled);

    $capture = $this->driver->capture($txn, Money::ofMinor(4000, 'EGP'));
    expect($capture->status())->toBe(PaymentStatus::Succeeded)
        ->and($capture->amountCaptured()->minorUnits())->toBe(4000);

    Http::assertSent(fn ($r): bool => str_ends_with($r->url(), '/api/acceptance/void_refund/refund') && $r->data()['transaction_id'] === PAYMOB_TXN_ID && $r->data()['amount_cents'] === 1000);
    Http::assertSent(fn ($r): bool => str_ends_with($r->url(), '/api/acceptance/void_refund/void') && $r->data()['transaction_id'] === PAYMOB_TXN_ID);
    Http::assertSent(fn ($r): bool => str_ends_with($r->url(), '/api/acceptance/capture') && $r->data()['transaction_id'] === PAYMOB_TXN_ID && $r->data()['amount_cents'] === 4000);
});

it('fails a disclaimed-capability flow (payment_intent on paymob) LOUDLY at ConfigValidator boot', function (): void {
    // pay_now requires Capability::CreateIntent, which Paymob honestly disclaims —
    // pointing it at paymob must fail the boot-time validation, not a live charge.
    config()->set('payments.flows.pay_now', [
        'gateway' => 'paymob',
        'strategy' => 'payment_intent',
        'params' => [],
    ]);

    $validator = $this->app->make(ConfigValidator::class);

    expect(fn () => $validator->validate())->toThrow(UnsupportedCapability::class);
});
