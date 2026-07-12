<?php

declare(strict_types=1);

use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\AuthorizeCaptureFlow;
use Gulf\Payments\Flows\HostedCheckoutFlow;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\Flows\SaveCardFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Gateways\PayTabs\PayTabsConfig;
use Gulf\Payments\Gateways\PayTabs\PayTabsErrorMapper;
use Gulf\Payments\Gateways\PayTabs\PayTabsGateway;
use Gulf\Payments\Gateways\PayTabs\PayTabsSignature;
use Gulf\Payments\Gateways\PayTabs\PayTabsStatusMapper;
use Gulf\Payments\Gateways\PayTabs\PayTabsWebhookParser;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Support\ConfigValidator;
use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/**
 * v2.8.0 (PayTabs) — the END-TO-END driver proof through the REAL package plumbing
 * (facade → HostedCheckoutFlow / AuthorizeCaptureFlow → PayTabsGateway →
 * WebhookController), entirely network-free via Http::fake() and genuinely-signed
 * `Signature`-header IPNs (PayTabsSignature::signRawBody over the EXACT raw bytes) +
 * signed sorted-query returns (PayTabsSignature::signReturnFields).
 *
 * It exercises the SINGLE-AXIS tran_ref reference model (design §3.1) — the sale/auth
 * tran_ref keys the row end to end, NEVER re-keyed — plus the full lifecycle: a sale IPN
 * → Succeeded; authorize → RequiresCapture → capture full → Succeeded (cumulative) /
 * partial same-state / two sequential partials reach the cumulative (the MyFatoorah-
 * analogue); void → Canceled; refund increment accumulation; the signed return +
 * /payment/query retrieve-confirm collapsing onto the webhook dedupe slot; the loud
 * fail-closed / disclaimed-capability boundaries; and the hostile-gatewayOptions
 * protected-key re-assertion.
 */
const PAYTABS_FEATURE_KEY = 'SBJNFEATUREKEY000000000000000DZ';
const PAYTABS_PROFILE = '83061';
const PAYTABS_BASE = 'https://secure.paytabs.sa';
const PAYTABS_SALE_REF = 'TSTsale00000000000000001';
const PAYTABS_AUTH_REF = 'TSTauth00000000000000001';

beforeEach(function (): void {
    $config = PayTabsConfig::fromArray([
        'profile_id' => PAYTABS_PROFILE,
        'server_key' => PAYTABS_FEATURE_KEY,
        'base_url' => PAYTABS_BASE,
        'currencies' => ['SAR', 'AED', 'EGP', 'USD'],
    ]);
    $status = new PayTabsStatusMapper;

    $this->driver = new PayTabsGateway(
        $config,
        $status,
        new PayTabsErrorMapper,
        new PayTabsWebhookParser($config, $status),
    );

    config()->set('payments.gateways.paytabs', ['driver' => PayTabsGateway::class]);
    config()->set('payments.flows.pay_link_paytabs', [
        'gateway' => 'paytabs',
        'strategy' => 'hosted_checkout',
        'params' => ['mode' => 'payment'],
    ]);
    config()->set('payments.flows.pay_auth_paytabs', [
        'gateway' => 'paytabs',
        'strategy' => 'authorize_capture',
        'params' => ['capture' => 'manual'],
    ]);

    $driver = $this->driver;
    Payments::extend('paytabs', fn () => $driver);

    $manager = $this->app->make(GatewayManager::class);
    $manager->registerFlow(HostedCheckoutFlow::name(), HostedCheckoutFlow::class);
    $manager->registerFlow(AuthorizeCaptureFlow::name(), AuthorizeCaptureFlow::class);
    $manager->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class);
    $manager->registerFlow(SaveCardFlow::name(), SaveCardFlow::class);

    Route::post('payments/webhook/{gateway}', WebhookController::class)
        ->middleware('api')->name('payments.webhook');
    Route::get('payments/webhook/{gateway}/return', [WebhookController::class, 'return'])
        ->middleware('api')->name('payments.webhook.return');
});

/** The faked POST /payment/request body for a hosted-checkout sale initiation. */
function paytabsSaleInitiated(): array
{
    return ['tran_ref' => PAYTABS_SALE_REF, 'redirect_url' => 'https://secure.paytabs.sa/payment/page/'.PAYTABS_SALE_REF];
}

/** The faked POST /payment/request body for an authorize initiation. */
function paytabsAuthInitiated(): array
{
    return ['tran_ref' => PAYTABS_AUTH_REF, 'redirect_url' => 'https://secure.paytabs.sa/payment/page/'.PAYTABS_AUTH_REF];
}

/**
 * A snake_case IPN transaction object (the body IS the object).
 *
 * @param  array<string, mixed>  $overrides
 */
function paytabsFeatureIpn(array $overrides = []): array
{
    return array_merge([
        'tran_ref' => PAYTABS_SALE_REF,
        'tran_type' => 'sale',
        'cart_id' => 'CART-FEATURE',
        'cart_currency' => 'SAR',
        'cart_amount' => '200.00',
        'payment_result' => [
            'response_status' => 'A',
            'response_code' => 'G10046',
            'response_message' => 'Authorised',
            'transaction_time' => '2023-05-01T10:00:00Z',
        ],
    ], $overrides);
}

/**
 * A faked /payment/query response for the capture follow-up: the authorized total +
 * the CUMULATIVE captured amount (a first-class field the driver reads).
 */
function paytabsCaptureQuery(string $capturedAmount, string $cartAmount = '200.00'): array
{
    return [
        'tran_ref' => PAYTABS_AUTH_REF,
        'tran_type' => 'auth',
        'cart_currency' => 'SAR',
        'cart_amount' => $cartAmount,
        'captured_amount' => $capturedAmount,
        'payment_result' => ['response_status' => 'A'],
    ];
}

/** POST a genuinely-signed IPN over the EXACT raw bytes (the raw-body scheme). */
function paytabsPostIpn(object $test, array $object, ?string $signature = null): TestResponse
{
    $raw = (string) json_encode($object);
    $sig = $signature ?? (new PayTabsSignature(PAYTABS_FEATURE_KEY))->signRawBody($raw);

    return $test->call(
        'POST',
        'payments/webhook/paytabs',
        [], [], [],
        ['HTTP_SIGNATURE' => $sig, 'CONTENT_TYPE' => 'application/json'],
        $raw,
    );
}

/** A signed camelCase return field set (the sorted-query scheme). */
function paytabsReturnQuery(string $tranRef, string $respStatus = 'A'): array
{
    $fields = ['tranRef' => $tranRef, 'respStatus' => $respStatus, 'cartId' => 'CART-FEATURE'];
    $fields['signature'] = (new PayTabsSignature(PAYTABS_FEATURE_KEY))->signReturnFields($fields);

    return $fields;
}

function initiatePaytabsSale(string $idem): Payment
{
    Http::fake(['*/payment/request' => Http::response(paytabsSaleInitiated(), 200)]);

    Payments::flow('pay_link_paytabs')
        ->charge(Money::of('200.00', 'SAR'))
        ->idempotencyKey($idem)
        ->execute();

    return Payment::query()->where('idempotency_key', $idem)->firstOrFail();
}

function initiatePaytabsAuth(string $idem): Payment
{
    Http::fake(['*/payment/request' => Http::response(paytabsAuthInitiated(), 200)]);

    Payments::flow('pay_auth_paytabs')
        ->charge(Money::of('200.00', 'SAR'))
        ->idempotencyKey($idem)
        ->execute();

    return Payment::query()->where('idempotency_key', $idem)->firstOrFail();
}

it('initiates a hosted sale redirect to redirect_url and keys the row on tran_ref', function (): void {
    Http::fake(['*/payment/request' => Http::response(paytabsSaleInitiated(), 200)]);

    $pending = Payments::flow('pay_link_paytabs')
        ->charge(Money::of('200.00', 'SAR'))
        ->idempotencyKey('pt-init')
        ->execute();

    expect($pending->requiresAction())->toBeTrue()
        ->and($pending->redirectUrl())->toContain('secure.paytabs.sa/payment/page/'.PAYTABS_SALE_REF)
        ->and($pending->status())->toBe(PaymentStatus::Created);

    $row = Payment::query()->where('idempotency_key', 'pt-init')->firstOrFail();
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and($row->gatewayReference())->toBe(PAYTABS_SALE_REF);

    // The create body carried the MAJOR-unit DECIMAL amount (never minor), currency,
    // sale tran_type, profile_id, the cart_id idempotency correlation, and the callback.
    Http::assertSent(function ($request): bool {
        $body = $request->data();

        return str_ends_with($request->url(), '/payment/request')
            && ($body['tran_type'] ?? null) === 'sale'
            && ($body['cart_amount'] ?? null) === '200.00'
            && ($body['cart_currency'] ?? null) === 'SAR'
            && ($body['profile_id'] ?? null) === PAYTABS_PROFILE
            && ($body['cart_id'] ?? null) === 'pt-init'
            && str_contains((string) ($body['callback'] ?? ''), 'payments/webhook/paytabs');
    });
});

it('sends the RAW server key in the authorization header — NOT Bearer', function (): void {
    Http::fake(['*/payment/request' => Http::response(paytabsSaleInitiated(), 200)]);

    Payments::flow('pay_link_paytabs')->charge(Money::of('200.00', 'SAR'))->idempotencyKey('pt-auth-hdr')->execute();

    Http::assertSent(function ($request): bool {
        $authorization = $request->header('authorization')[0] ?? '';

        return $authorization === PAYTABS_FEATURE_KEY
            && ! str_starts_with($authorization, 'Bearer ');
    });
});

it('protects driver-owned create keys from hostile gatewayOptions, passing overridable ones through', function (): void {
    Http::fake(['*/payment/request' => Http::response(paytabsSaleInitiated(), 200)]);

    Payments::flow('pay_link_paytabs')
        ->charge(Money::of('200.00', 'SAR'))
        ->idempotencyKey('pt-hostile')
        ->returnUrl('https://merchant.example/thanks')
        ->withGatewayOptions([
            // Hostile attempts at the PROTECTED driver-owned keys:
            'cart_amount' => '0.01',
            'cart_currency' => 'USD',
            'profile_id' => 'attacker-profile',
            'tran_type' => 'refund',
            'cart_id' => 'attacker-cart',
            'callback' => 'https://evil.example/ipn',
            'return' => 'https://evil.example/return',
            // Legitimate Tier-3 overrides:
            'paypage_lang' => 'ar',
            'customer_details' => ['name' => 'Override Buyer', 'email' => 'override@merchant.example'],
        ])
        ->execute();

    Http::assertSent(function ($request): bool {
        if (! str_ends_with($request->url(), '/payment/request')) {
            return false;
        }
        $body = $request->data();

        return
            // PROTECTED — the driver-owned values win over every hostile override.
            ($body['cart_amount'] ?? null) === '200.00'
            && ($body['cart_currency'] ?? null) === 'SAR'
            && ($body['profile_id'] ?? null) === PAYTABS_PROFILE
            && ($body['tran_type'] ?? null) === 'sale'
            && ($body['cart_id'] ?? null) === 'pt-hostile'
            && ($body['return'] ?? null) === 'https://merchant.example/thanks'
            && str_contains((string) ($body['callback'] ?? ''), 'payments/webhook/paytabs')
            && ! str_contains((string) json_encode($body), 'evil.example')
            // OVERRIDABLE — landed as intended.
            && ($body['paypage_lang'] ?? null) === 'ar'
            && (($body['customer_details']['name'] ?? null) === 'Override Buyer');
    });
});

it('advances to Succeeded on a signed sale IPN (single-axis, no re-key)', function (): void {
    $row = initiatePaytabsSale('pt-captured');
    expect($row->gatewayReference())->toBe(PAYTABS_SALE_REF);

    paytabsPostIpn($this, paytabsFeatureIpn())->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->gatewayReference())->toBe(PAYTABS_SALE_REF)   // never re-keyed
        ->and($row->amountCaptured()->minorUnits())->toBe(20000)
        ->and(WebhookEvent::query()->count())->toBe(1);
});

it('400s a bad-Signature IPN and leaves the row untouched', function (): void {
    $row = initiatePaytabsSale('pt-badsig');

    paytabsPostIpn($this, paytabsFeatureIpn(), 'forged-digest')->assertStatus(400);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and(WebhookEvent::query()->count())->toBe(0);
});

it('400s an absent-Signature IPN (missing_signature)', function (): void {
    initiatePaytabsSale('pt-nosig');

    $raw = (string) json_encode(paytabsFeatureIpn());
    $this->call('POST', 'payments/webhook/paytabs', [], [], [], ['CONTENT_TYPE' => 'application/json'], $raw)
        ->assertStatus(400);

    expect(WebhookEvent::query()->count())->toBe(0);
});

it('fails an IPN CLOSED when the configured server key is empty', function (): void {
    // Swap in a driver whose config has NO server key — the parser fail-closes with
    // missing_webhook_secret BEFORE touching the body (a forged callback with any
    // Signature is rejected → ingress 400).
    $emptyConfig = PayTabsConfig::fromArray(['profile_id' => PAYTABS_PROFILE, 'server_key' => '', 'base_url' => PAYTABS_BASE]);
    $status = new PayTabsStatusMapper;
    $emptyDriver = new PayTabsGateway(
        $emptyConfig,
        $status,
        new PayTabsErrorMapper,
        new PayTabsWebhookParser($emptyConfig, $status),
    );
    Payments::extend('paytabs', fn () => $emptyDriver);

    paytabsPostIpn($this, paytabsFeatureIpn())->assertStatus(400);

    expect(WebhookEvent::query()->count())->toBe(0);
});

it('authorizes → RequiresCapture, then captures the full amount to Succeeded (cumulative)', function (): void {
    $row = initiatePaytabsAuth('pt-auth-full');
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and($row->gatewayReference())->toBe(PAYTABS_AUTH_REF);

    // The AUTHORIZED IPN lands RequiresCapture.
    paytabsPostIpn($this, paytabsFeatureIpn(['tran_ref' => PAYTABS_AUTH_REF, 'tran_type' => 'auth']))->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture);

    // capture = POST /payment/request (capture child) THEN the REQUIRED /payment/query.
    Http::fake([
        '*/payment/request' => Http::response(['tran_ref' => 'TSTcapchild', 'payment_result' => ['response_status' => 'A']], 200),
        '*/payment/query' => Http::response(paytabsCaptureQuery('200.00'), 200),
    ]);

    Payments::capture($row->uuid(), Money::of('200.00', 'SAR'));

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->amountCaptured()->minorUnits())->toBe(20000)
        ->and($row->gatewayReference())->toBe(PAYTABS_AUTH_REF);   // still the auth tran_ref — never re-keyed
});

it('keeps a partial capture at RequiresCapture (same-state) with the cumulative captured overlay', function (): void {
    $row = initiatePaytabsAuth('pt-auth-partial');
    paytabsPostIpn($this, paytabsFeatureIpn(['tran_ref' => PAYTABS_AUTH_REF, 'tran_type' => 'auth']))->assertStatus(200);

    Http::fake([
        '*/payment/request' => Http::response(['tran_ref' => 'TSTcapchild', 'payment_result' => ['response_status' => 'A']], 200),
        '*/payment/query' => Http::response(paytabsCaptureQuery('80.00'), 200),
    ]);

    Payments::capture($row->uuid(), Money::of('80.00', 'SAR'));

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture)   // still capturable
        ->and($row->amountCaptured()->minorUnits())->toBe(8000);   // cumulative overlay
});

it('accumulates two sequential partial captures to the cumulative total (the MyFatoorah-analogue)', function (): void {
    // capture() returns the CUMULATIVE Σcaptured from the /payment/query follow-up, and
    // applyLedger OVERLAYS/SETs amountCaptured — so 80+40 must land 120.00, NOT 40.00 (an
    // increment-into-overlay regression) and NOT stay stuck at 80.00. A Http::sequence
    // serves the GROWING captured snapshot to each follow-up query; the /payment/query
    // stub is NON-overlapping with the /payment/request (capture-child) stub.
    $row = initiatePaytabsAuth('pt-auth-accumulate');
    paytabsPostIpn($this, paytabsFeatureIpn(['tran_ref' => PAYTABS_AUTH_REF, 'tran_type' => 'auth']))->assertStatus(200);

    Http::fake([
        '*/payment/request' => Http::sequence()
            ->push(['tran_ref' => 'TSTcap1', 'payment_result' => ['response_status' => 'A']], 200)
            ->push(['tran_ref' => 'TSTcap2', 'payment_result' => ['response_status' => 'A']], 200),
        '*/payment/query' => Http::sequence()
            ->push(paytabsCaptureQuery('80.00'), 200)
            ->push(paytabsCaptureQuery('120.00'), 200),
    ]);

    Payments::capture($row->uuid(), Money::of('80.00', 'SAR'));
    $row->refresh();
    expect($row->amountCaptured()->minorUnits())->toBe(8000)
        ->and($row->status())->toBe(PaymentStatus::RequiresCapture);

    Payments::capture($row->uuid(), Money::of('40.00', 'SAR'));
    $row->refresh();
    expect($row->amountCaptured()->minorUnits())->toBe(12000)          // CUMULATIVE, not 4000, not stuck at 8000
        ->and($row->status())->toBe(PaymentStatus::RequiresCapture);   // 120 of 200 → still capturable
});

it('voids a fresh authorization to Canceled', function (): void {
    $row = initiatePaytabsAuth('pt-void');
    paytabsPostIpn($this, paytabsFeatureIpn(['tran_ref' => PAYTABS_AUTH_REF, 'tran_type' => 'auth']))->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture);

    // POST /payment/request (tran_type void) → A → Canceled (no follow-up query).
    Http::fake(['*/payment/request' => Http::response(['tran_ref' => 'TSTvoidchild', 'payment_result' => ['response_status' => 'A']], 200)]);

    Payments::void($row->uuid());

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Canceled);
});

it('refunds a Succeeded sale — partial → PartiallyRefunded, then remainder → Refunded (increment accumulation)', function (): void {
    $row = initiatePaytabsSale('pt-refund');
    paytabsPostIpn($this, paytabsFeatureIpn())->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded);

    // Two sequential partial refunds (each a single POST /payment/request). The driver
    // returns the INCREMENT; PaymentManager accumulates. A Http::sequence serves the
    // per-call response to each POST.
    Http::fake(['*/payment/request' => Http::sequence()
        ->push(['tran_ref' => 'TSTref1', 'payment_result' => ['response_status' => 'A']], 200)
        ->push(['tran_ref' => 'TSTref2', 'payment_result' => ['response_status' => 'A']], 200)]);

    Payments::refund($row->uuid(), Money::of('80.00', 'SAR'), 'requested_by_customer');
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::PartiallyRefunded)
        ->and($row->amountRefunded()->minorUnits())->toBe(8000);

    Payments::refund($row->uuid(), Money::of('120.00', 'SAR'));
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Refunded)
        ->and($row->amountRefunded()->minorUnits())->toBe(20000);
});

it('collapses the signed return + /payment/query retrieve-confirm onto the webhook dedupe slot', function (): void {
    $row = initiatePaytabsSale('pt-collapse');

    // Webhook first: claims the slot, advances to Succeeded.
    paytabsPostIpn($this, paytabsFeatureIpn())->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and(WebhookEvent::query()->count())->toBe(1);

    // The signed browser return: parseReturn() verifies the sorted-query signature THEN
    // retrieve-confirms via POST /payment/query (which returns the SAME sale transaction),
    // synthesizing the IDENTICAL eventId → a clean duplicate no-op (200), NOT a second
    // application. The /payment/query stub returns the sale object (same tran_ref/amount).
    Http::fake(['*/payment/query' => Http::response(paytabsFeatureIpn(), 200)]);

    $this->get('payments/webhook/paytabs/return?'.http_build_query(paytabsReturnQuery(PAYTABS_SALE_REF)))
        ->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and(WebhookEvent::query()->count())->toBe(1);   // still ONE slot — collapsed
});

it('400s a return with a tampered signature and leaves state untouched', function (): void {
    initiatePaytabsSale('pt-return-forged');

    $fields = paytabsReturnQuery(PAYTABS_SALE_REF);
    $fields['tranRef'] = 'TST_ATTACKER';   // break the signature

    $this->get('payments/webhook/paytabs/return?'.http_build_query($fields))->assertStatus(400);

    expect(WebhookEvent::query()->count())->toBe(0);
});

it('200-ignores a browser return that is not a PayTabs return (webhook stays authoritative)', function (): void {
    initiatePaytabsSale('pt-return-miss');

    // No tranRef + no signature → unconfirmable → the ingress 200-ignores; no retrieve.
    $this->get('payments/webhook/paytabs/return?foo=bar')->assertStatus(200);

    expect(WebhookEvent::query()->count())->toBe(0);
});

it('boots BOTH the hosted_checkout AND authorize_capture flows on paytabs (Authorize/Capture/Void supported)', function (): void {
    // Both flows' required capabilities (HostedCheckout; Authorize/Capture/Void) are all
    // honestly supported, so ConfigValidator passes them at boot.
    $this->app->make(ConfigValidator::class)->validate();

    expect(true)->toBeTrue();
});

it('fails a disclaimed-capability flow on paytabs LOUDLY at ConfigValidator boot', function (string $strategy): void {
    // payment_intent requires Capability::CreateIntent and save_card requires
    // Capability::SetupIntent/OffSession — all honestly disclaimed by PayTabs
    // (authorize_capture would PASS since PayTabs supports Authorize, so it is NOT used here).
    config()->set('payments.flows.pay_disclaimed', [
        'gateway' => 'paytabs',
        'strategy' => $strategy,
        'params' => [],
    ]);

    $validator = $this->app->make(ConfigValidator::class);

    expect(fn () => $validator->validate())->toThrow(UnsupportedCapability::class);
})->with(['payment_intent', 'save_card']);

// ── v2.8.0 §1/§6 pre-HTTP config fail-fasts (F2 regression) ───────────────────

it('fail-fasts (pre-HTTP) when the region base_url is not configured', function (): void {
    // §1: base_url has NO default — a missing host would silently pair the profile_id +
    // server_key with the WRONG region. It must throw BEFORE any HTTP is attempted.
    Http::fake();
    $config = PayTabsConfig::fromArray([
        'profile_id' => PAYTABS_PROFILE,
        'server_key' => PAYTABS_FEATURE_KEY,
        'base_url' => '',
        'currencies' => ['SAR'],
    ]);
    $gateway = new PayTabsGateway(
        $config,
        new PayTabsStatusMapper,
        new PayTabsErrorMapper,
        new PayTabsWebhookParser($config, new PayTabsStatusMapper),
    );

    expect(fn () => $gateway->createCheckoutSession(new FlowContext(
        amount: Money::of('10.00', 'SAR'),
        idempotencyKey: 'pt-no-host',
    )))->toThrow(GatewayConfigurationException::class, 'base_url is REQUIRED');

    Http::assertNothingSent();
});

it('fail-fasts (pre-HTTP) on a currency outside the configured allow-list', function (): void {
    // §6: a non-enabled currency is a MISCONFIGURATION, not a decline — KWD is absent from
    // the beforeEach allow-list [SAR,AED,EGP,USD], so it throws before any HTTP.
    Http::fake();

    expect(fn () => $this->driver->createCheckoutSession(new FlowContext(
        amount: Money::of('10.000', 'KWD'),
        idempotencyKey: 'pt-bad-ccy',
    )))->toThrow(GatewayConfigurationException::class, 'not enabled for currency');

    Http::assertNothingSent();
});
