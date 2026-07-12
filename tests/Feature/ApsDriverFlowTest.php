<?php

declare(strict_types=1);

use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\ActionType;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\AuthorizeCaptureFlow;
use Gulf\Payments\Flows\HostedCheckoutFlow;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\Flows\SaveCardFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Gateways\Aps\ApsConfig;
use Gulf\Payments\Gateways\Aps\ApsErrorMapper;
use Gulf\Payments\Gateways\Aps\ApsGateway;
use Gulf\Payments\Gateways\Aps\ApsSignature;
use Gulf\Payments\Gateways\Aps\ApsStatusMapper;
use Gulf\Payments\Gateways\Aps\ApsWebhookParser;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Support\ConfigValidator;
use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/**
 * v2.9.0 (APS) — the END-TO-END driver proof through the REAL package plumbing (facade →
 * HostedCheckoutFlow / AuthorizeCaptureFlow → ApsGateway → WebhookController), network-free.
 *
 * Its make-or-break axes (vs the seven prior drivers): (1) initiation makes NO HTTP — it
 * returns a genuinely-signed RedirectPost action (ActionType::RedirectPost, method POST) the
 * browser must form-POST to …/FortAPI/paymentPage; (2) the row is keyed on our own
 * merchant_reference and RE-KEYED to fort_id on the first confirmation (the Paymob
 * alternate-reference mechanism); (3) CAPTURE and the REQUIRED CHECK_STATUS follow-up hit the
 * SAME maintenance endpoint (faked by inspecting the request body); (4) MINOR-unit amounts;
 * (5) the capture-cumulative / refund-increment asymmetry and the 04-ignored / 06-null-amount
 * postures; and (6) NO Authorization header on any maintenance call.
 */
const APS_FLOW_ACCESS_CODE = 'SILgpo7pWbmzuURp2qri';
const APS_FLOW_MERCHANT_ID = 'MxvOupuG';
const APS_FLOW_REQUEST_PHRASE = 'FLOW_REQUEST_PHRASE';
const APS_FLOW_RESPONSE_PHRASE = 'FLOW_RESPONSE_PHRASE';
const APS_FLOW_FORT_ID = '149295435400084008';

beforeEach(function (): void {
    $config = ApsConfig::fromArray([
        'access_code' => APS_FLOW_ACCESS_CODE,
        'merchant_identifier' => APS_FLOW_MERCHANT_ID,
        'sha_request_phrase' => APS_FLOW_REQUEST_PHRASE,
        'sha_response_phrase' => APS_FLOW_RESPONSE_PHRASE,
        'sha_type' => 'sha256',
        'test_mode' => true,
        'currencies' => ['SAR', 'AED', 'EGP', 'USD'],
        'defaults' => ['customer_email' => 'buyer@example.com', 'order_description' => 'Order payment'],
    ]);
    $status = new ApsStatusMapper;

    $this->driver = new ApsGateway(
        $config,
        $status,
        new ApsErrorMapper,
        new ApsWebhookParser($config, $status),
    );

    config()->set('payments.gateways.aps', ['driver' => ApsGateway::class]);
    config()->set('payments.flows.pay_link_aps', [
        'gateway' => 'aps',
        'strategy' => 'hosted_checkout',
        'params' => ['mode' => 'payment'],
    ]);
    config()->set('payments.flows.pay_auth_aps', [
        'gateway' => 'aps',
        'strategy' => 'authorize_capture',
        'params' => ['capture' => 'manual'],
    ]);

    $driver = $this->driver;
    Payments::extend('aps', fn () => $driver);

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

/**
 * A signed APS feedback param family (the return / notification shape). merchant_reference is
 * the row's creation key (= the idempotency key); fort_id is the confirmation-time canonical id.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function apsFeedbackBody(string $merchantRef, array $overrides = []): array
{
    $fields = array_merge([
        'command' => 'PURCHASE',
        'merchant_reference' => $merchantRef,
        'fort_id' => APS_FLOW_FORT_ID,
        'amount' => '20000',
        'currency' => 'SAR',
        'response_code' => '14000',
        'status' => '14',
        'response_message' => 'Success',
    ], $overrides);

    $fields['signature'] = (new ApsSignature(APS_FLOW_REQUEST_PHRASE, APS_FLOW_RESPONSE_PHRASE))->signResponse($fields);

    return $fields;
}

/** POST a genuinely-signed APS notification (the signature is a BODY FIELD, not a header). */
function apsPostWebhook(object $test, array $body, ?string $signature = null): TestResponse
{
    if ($signature !== null) {
        $body['signature'] = $signature;
    }
    $raw = (string) json_encode($body);

    return $test->call('POST', 'payments/webhook/aps', [], [], [], ['CONTENT_TYPE' => 'application/json'], $raw);
}

/**
 * Fake the SINGLE APS maintenance endpoint (CAPTURE / VOID_AUTHORIZATION / REFUND and the
 * CHECK_STATUS query all POST the same host, so we branch on the body). STATEFUL and
 * REALISTIC: each CAPTURE/REFUND command accrues its increment, and the CHECK_STATUS
 * follow-up reports the running cumulative — so two sequential partial captures see 80 then
 * 120 from ONE fake (Http::fake accumulates stub callbacks; a second fake would not win).
 */
function apsFakeMaintenance(int $authorized = 20000, int $capturedStart = 0, int $refundedStart = 0): void
{
    $capturedSoFar = $capturedStart;
    $refundedSoFar = $refundedStart;

    Http::fake(['*paymentApi*' => function ($request) use ($authorized, &$capturedSoFar, &$refundedSoFar) {
        $body = $request->data();

        if (($body['query_command'] ?? null) === 'CHECK_STATUS') {
            return Http::response([
                'response_code' => '12000',
                'status' => '12',
                'transaction_status' => '04',
                'fort_id' => APS_FLOW_FORT_ID,
                'currency' => 'SAR',
                'authorized_amount' => (string) $authorized,
                'captured_amount' => (string) $capturedSoFar,
                'refunded_amount' => (string) $refundedSoFar,
            ], 200);
        }

        $command = (string) ($body['command'] ?? '');
        if ($command === 'CAPTURE') {
            $capturedSoFar += (int) ($body['amount'] ?? 0);
        }
        if ($command === 'REFUND') {
            $refundedSoFar += (int) ($body['amount'] ?? 0);
        }

        $status2 = match ($command) {
            'CAPTURE' => '04',
            'VOID_AUTHORIZATION' => '08',
            'REFUND' => '06',
            default => '00',
        };

        return Http::response(['response_code' => $status2.'000', 'status' => $status2, 'fort_id' => APS_FLOW_FORT_ID], 200);
    }]);
}

function initiateApsSale(string $idem): Payment
{
    Payments::flow('pay_link_aps')->charge(Money::of('200.00', 'SAR'))->idempotencyKey($idem)->execute();

    return Payment::query()->where('idempotency_key', $idem)->firstOrFail();
}

function initiateApsAuth(string $idem): Payment
{
    Payments::flow('pay_auth_aps')->charge(Money::of('200.00', 'SAR'))->idempotencyKey($idem)->execute();

    return Payment::query()->where('idempotency_key', $idem)->firstOrFail();
}

// ── THE CRUX: initiation is a NO-HTTP form-POST (RedirectPost) keyed on merchant_reference ──

it('initiates a signed form-POST (RedirectPost) with NO HTTP, keyed on merchant_reference', function (): void {
    Http::fake();

    $pending = Payments::flow('pay_link_aps')
        ->charge(Money::of('200.00', 'SAR'))
        ->idempotencyKey('aps-init-0001')
        ->execute();

    expect($pending->requiresAction())->toBeTrue()
        ->and($pending->status())->toBe(PaymentStatus::Created);

    $action = $pending->action();
    expect($action)->not->toBeNull()
        ->and($action->type)->toBe(ActionType::RedirectPost)
        ->and($action->method)->toBe('POST')
        ->and($action->url)->toContain('sbcheckout.payfort.com/FortAPI/paymentPage');

    // The field set carries a MINOR-unit amount and a signature that self-verifies under the
    // REQUEST phrase (the sign-last invariant).
    $params = $action->parameters;
    expect($params['amount'])->toBe('20000')            // MINOR units, never "200.00"
        ->and($params['command'])->toBe('PURCHASE')
        ->and($params['merchant_reference'])->toBe('aps-init-0001')
        ->and($params['currency'])->toBe('SAR')
        ->and($params['access_code'])->toBe(APS_FLOW_ACCESS_CODE)
        ->and((new ApsSignature(APS_FLOW_REQUEST_PHRASE, APS_FLOW_RESPONSE_PHRASE))->signRequest($params))
        ->toBe($params['signature']);

    $row = Payment::query()->where('idempotency_key', 'aps-init-0001')->firstOrFail();
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and($row->gatewayReference())->toBe('aps-init-0001');   // the merchant_reference — not yet fort_id

    Http::assertNothingSent();   // initiation is a LOCAL build
});

it('protects driver-owned redirect keys from hostile gatewayOptions, passing overridable ones through', function (): void {
    Http::fake();

    $pending = Payments::flow('pay_link_aps')
        ->charge(Money::of('200.00', 'SAR'))
        ->idempotencyKey('aps-hostile-0001')
        ->withGatewayOptions([
            // Hostile attempts at PROTECTED driver-owned keys:
            'amount' => '1',
            'currency' => 'USD',
            'command' => 'AUTHORIZATION',
            'merchant_reference' => 'attacker-ref',
            'access_code' => 'attacker-code',
            'merchant_identifier' => 'attacker-id',
            'signature' => 'attacker-signature',
            // Legitimate Tier-3 overrides:
            'order_description' => 'Legit override',
            'payment_option' => 'MADA',
        ])
        ->execute();

    $params = $pending->action()->parameters;

    expect($params['amount'])->toBe('20000')                 // PROTECTED — driver value wins
        ->and($params['currency'])->toBe('SAR')
        ->and($params['command'])->toBe('PURCHASE')
        ->and($params['merchant_reference'])->toBe('aps-hostile-0001')
        ->and($params['access_code'])->toBe(APS_FLOW_ACCESS_CODE)
        ->and($params['merchant_identifier'])->toBe(APS_FLOW_MERCHANT_ID)
        ->and($params['order_description'])->toBe('Legit override')   // OVERRIDABLE — landed
        ->and($params['payment_option'])->toBe('MADA')
        // The signature still self-verifies (computed LAST over the FINAL field set).
        ->and((new ApsSignature(APS_FLOW_REQUEST_PHRASE, APS_FLOW_RESPONSE_PHRASE))->signRequest($params))
        ->toBe($params['signature']);
});

// ── Confirmation: the 14 webhook re-keys merchant_reference → fort_id (§4.1) ──

it('advances to Succeeded on a signed 14 notification and RE-KEYS merchant_reference → fort_id', function (): void {
    $row = initiateApsSale('aps-sale-0001');
    expect($row->gatewayReference())->toBe('aps-sale-0001');

    apsPostWebhook($this, apsFeedbackBody('aps-sale-0001'))->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->gatewayReference())->toBe(APS_FLOW_FORT_ID)   // RE-KEYED (the Paymob mechanism)
        ->and($row->amountCaptured()->minorUnits())->toBe(20000)
        ->and(WebhookEvent::query()->count())->toBe(1);
});

it('400s a bad-signature notification and leaves the row untouched', function (): void {
    $row = initiateApsSale('aps-badsig-0001');

    apsPostWebhook($this, apsFeedbackBody('aps-badsig-0001'), 'forged-digest')->assertStatus(400);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and(WebhookEvent::query()->count())->toBe(0);
});

it('400s a notification with no signature FIELD (missing_signature)', function (): void {
    initiateApsSale('aps-nosig-0001');

    $body = apsFeedbackBody('aps-nosig-0001');
    unset($body['signature']);
    $raw = (string) json_encode($body);
    $this->call('POST', 'payments/webhook/aps', [], [], [], ['CONTENT_TYPE' => 'application/json'], $raw)
        ->assertStatus(400);

    expect(WebhookEvent::query()->count())->toBe(0);
});

it('fails a notification CLOSED when the configured Response phrase is empty', function (): void {
    $emptyConfig = ApsConfig::fromArray([
        'access_code' => APS_FLOW_ACCESS_CODE,
        'merchant_identifier' => APS_FLOW_MERCHANT_ID,
        'sha_request_phrase' => APS_FLOW_REQUEST_PHRASE,
        'sha_response_phrase' => '',   // empty → fail closed
        'defaults' => ['customer_email' => 'buyer@example.com'],
    ]);
    $status = new ApsStatusMapper;
    $emptyDriver = new ApsGateway($emptyConfig, $status, new ApsErrorMapper, new ApsWebhookParser($emptyConfig, $status));
    Payments::extend('aps', fn () => $emptyDriver);

    apsPostWebhook($this, apsFeedbackBody('aps-empty-0001'))->assertStatus(400);

    expect(WebhookEvent::query()->count())->toBe(0);
});

it('200-no-ops a duplicate notification (the claimed dedupe slot)', function (): void {
    $row = initiateApsSale('aps-dupe-0001');

    apsPostWebhook($this, apsFeedbackBody('aps-dupe-0001'))->assertStatus(200);
    apsPostWebhook($this, apsFeedbackBody('aps-dupe-0001'))->assertStatus(200);   // redelivery

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and(WebhookEvent::query()->count())->toBe(1);   // applied at most once
});

// ── authorize → capture (CAPTURE + REQUIRED CHECK_STATUS, cumulative overlay) ──

it('authorizes → RequiresCapture, then captures the full amount to Succeeded (cumulative)', function (): void {
    $row = initiateApsAuth('aps-auth-full');
    expect($row->status())->toBe(PaymentStatus::Created);

    apsPostWebhook($this, apsFeedbackBody('aps-auth-full', ['command' => 'AUTHORIZATION', 'response_code' => '02000', 'status' => '02']))
        ->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture)
        ->and($row->gatewayReference())->toBe(APS_FLOW_FORT_ID);

    // CAPTURE + the REQUIRED follow-up CHECK_STATUS (cumulative captured == authorized).
    apsFakeMaintenance();

    Payments::capture($row->uuid(), Money::of('200.00', 'SAR'));

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->amountCaptured()->minorUnits())->toBe(20000)
        ->and($row->gatewayReference())->toBe(APS_FLOW_FORT_ID);   // never re-keys again
});

it('keeps a partial capture at RequiresCapture with the cumulative captured overlay', function (): void {
    $row = initiateApsAuth('aps-auth-partial');
    apsPostWebhook($this, apsFeedbackBody('aps-auth-partial', ['command' => 'AUTHORIZATION', 'response_code' => '02000', 'status' => '02']))->assertStatus(200);

    apsFakeMaintenance();

    Payments::capture($row->uuid(), Money::of('80.00', 'SAR'));

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture)   // still capturable
        ->and($row->amountCaptured()->minorUnits())->toBe(8000);   // cumulative overlay
});

it('accumulates two sequential partial captures to the cumulative total (the overlay-safe path)', function (): void {
    // capture() returns the CUMULATIVE Σcaptured from the CHECK_STATUS follow-up, and
    // applyLedger OVERLAYS amountCaptured — so 80 then +40 must land 120, NOT 40.
    $row = initiateApsAuth('aps-auth-accumulate');
    apsPostWebhook($this, apsFeedbackBody('aps-auth-accumulate', ['command' => 'AUTHORIZATION', 'response_code' => '02000', 'status' => '02']))->assertStatus(200);

    // ONE stateful fake serves BOTH captures — the running cumulative grows 80 → 120.
    apsFakeMaintenance();
    Payments::capture($row->uuid(), Money::of('80.00', 'SAR'));
    $row->refresh();
    expect($row->amountCaptured()->minorUnits())->toBe(8000)
        ->and($row->status())->toBe(PaymentStatus::RequiresCapture);

    Payments::capture($row->uuid(), Money::of('40.00', 'SAR'));
    $row->refresh();
    expect($row->amountCaptured()->minorUnits())->toBe(12000)          // CUMULATIVE, not 4000
        ->and($row->status())->toBe(PaymentStatus::RequiresCapture);
});

it('captures the FULL remaining (null amount) by resolving it from a pre-CHECK_STATUS', function (): void {
    $row = initiateApsAuth('aps-auth-fullnull');
    apsPostWebhook($this, apsFeedbackBody('aps-auth-fullnull', ['command' => 'AUTHORIZATION', 'response_code' => '02000', 'status' => '02']))->assertStatus(200);

    // Nothing captured yet → the pre-CHECK_STATUS resolves remaining = authorized (20000).
    apsFakeMaintenance();
    Payments::capture($row->uuid());   // no amount → full

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->amountCaptured()->minorUnits())->toBe(20000);
});

it('sends NO Authorization header on a maintenance call (APS authenticates per-message)', function (): void {
    $row = initiateApsAuth('aps-noauth-0001');
    apsPostWebhook($this, apsFeedbackBody('aps-noauth-0001', ['command' => 'AUTHORIZATION', 'response_code' => '02000', 'status' => '02']))->assertStatus(200);

    apsFakeMaintenance();
    Payments::capture($row->uuid(), Money::of('200.00', 'SAR'));

    Http::assertSent(fn ($request): bool => $request->header('authorization') === [] && $request->header('Authorization') === []);
});

// ── void + refund ─────────────────────────────────────────────────────────────

it('voids a fresh authorization to Canceled (full-only VOID_AUTHORIZATION)', function (): void {
    $row = initiateApsAuth('aps-void-0001');
    apsPostWebhook($this, apsFeedbackBody('aps-void-0001', ['command' => 'AUTHORIZATION', 'response_code' => '02000', 'status' => '02']))->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture);

    apsFakeMaintenance();
    Payments::void($row->uuid());

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Canceled);
});

it('refunds a Succeeded sale — partial → PartiallyRefunded, then remainder → Refunded (increment accumulation)', function (): void {
    $row = initiateApsSale('aps-refund-0001');
    apsPostWebhook($this, apsFeedbackBody('aps-refund-0001'))->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded);

    // Each refund with an explicit amount is a single REFUND call; the driver returns the
    // INCREMENT and PaymentManager accumulates.
    apsFakeMaintenance();

    Payments::refund($row->uuid(), Money::of('80.00', 'SAR'), 'requested_by_customer');
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::PartiallyRefunded)
        ->and($row->amountRefunded()->minorUnits())->toBe(8000);

    Payments::refund($row->uuid(), Money::of('120.00', 'SAR'));
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Refunded)
        ->and($row->amountRefunded()->minorUnits())->toBe(20000);
});

it('refunds the FULL remaining (null amount) by resolving captured − refunded from a pre-CHECK_STATUS', function (): void {
    $row = initiateApsSale('aps-refund-fullnull');
    apsPostWebhook($this, apsFeedbackBody('aps-refund-fullnull'))->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded);

    // The sale captured 200 (via APS, not a CAPTURE call) → seed the fake's captured so the
    // pre-CHECK_STATUS resolves remaining = captured − refunded = 20000.
    apsFakeMaintenance(authorized: 20000, capturedStart: 20000);
    Payments::refund($row->uuid());   // no amount → full remaining

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Refunded)
        ->and($row->amountRefunded()->minorUnits())->toBe(20000);
});

// ── the forwarded browser return collapses onto the webhook slot (§4.5) ───────

it('collapses the signed browser return onto the webhook dedupe slot (no double-apply)', function (): void {
    $row = initiateApsSale('aps-collapse-0001');

    apsPostWebhook($this, apsFeedbackBody('aps-collapse-0001'))->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and(WebhookEvent::query()->count())->toBe(1);

    // The forwarded return GET carries the SAME signed feedback fields → normalizes directly
    // (no retrieve) → the SAME eventId → a clean duplicate no-op (200), NOT a second apply.
    $this->get('payments/webhook/aps/return?'.http_build_query(apsFeedbackBody('aps-collapse-0001')))
        ->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and(WebhookEvent::query()->count())->toBe(1);   // still ONE slot — collapsed
});

// ── pre-build fast-fails (via the driver directly) ────────────────────────────

it('fail-fasts (pre-build) on a currency outside the configured allow-list', function (): void {
    Http::fake();

    expect(fn () => $this->driver->createCheckoutSession(new FlowContext(
        amount: Money::of('10.000', 'KWD'),   // absent from [SAR,AED,EGP,USD]
        idempotencyKey: 'aps-badccy-0001',
    )))->toThrow(GatewayConfigurationException::class, 'not enabled for currency');

    Http::assertNothingSent();
});

it('fail-fasts (pre-build) when no customer_email is resolvable', function (): void {
    Http::fake();
    $config = ApsConfig::fromArray([
        'access_code' => APS_FLOW_ACCESS_CODE,
        'merchant_identifier' => APS_FLOW_MERCHANT_ID,
        'sha_request_phrase' => APS_FLOW_REQUEST_PHRASE,
        'sha_response_phrase' => APS_FLOW_RESPONSE_PHRASE,
        'currencies' => ['SAR'],
        'defaults' => [],   // no fallback email
    ]);
    $status = new ApsStatusMapper;
    $driver = new ApsGateway($config, $status, new ApsErrorMapper, new ApsWebhookParser($config, $status));

    expect(fn () => $driver->createCheckoutSession(new FlowContext(
        amount: Money::of('200.00', 'SAR'),
        idempotencyKey: 'aps-noemail-0001',
    )))->toThrow(GatewayConfigurationException::class, 'customer_email');

    Http::assertNothingSent();
});

it('fail-fasts (pre-build) on a merchant_reference that violates the APS charset/length', function (): void {
    Http::fake();

    expect(fn () => $this->driver->createCheckoutSession(new FlowContext(
        amount: Money::of('200.00', 'SAR'),
        idempotencyKey: 'has spaces and #symbols!',   // invalid — NEVER truncated
    )))->toThrow(GatewayConfigurationException::class, 'merchant_reference');

    Http::assertNothingSent();
});

// ── boot: both flows light; disclaimed capabilities boot-reject ───────────────

it('boots BOTH the hosted_checkout AND authorize_capture flows on aps', function (): void {
    $this->app->make(ConfigValidator::class)->validate();

    expect(true)->toBeTrue();
});

it('fails a disclaimed-capability flow on aps LOUDLY at ConfigValidator boot', function (string $strategy): void {
    config()->set('payments.flows.pay_disclaimed', [
        'gateway' => 'aps',
        'strategy' => $strategy,
        'params' => [],
    ]);

    $validator = $this->app->make(ConfigValidator::class);

    expect(fn () => $validator->validate())->toThrow(UnsupportedCapability::class);
})->with(['payment_intent', 'save_card']);
