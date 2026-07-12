<?php

declare(strict_types=1);

use Gulf\Payments\Contracts\PaymentRepository;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\AuthorizeCaptureFlow;
use Gulf\Payments\Flows\HostedCheckoutFlow;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Gateways\Tabby\TabbyConfig;
use Gulf\Payments\Gateways\Tabby\TabbyErrorMapper;
use Gulf\Payments\Gateways\Tabby\TabbyGateway;
use Gulf\Payments\Gateways\Tabby\TabbyStatusMapper;
use Gulf\Payments\Gateways\Tabby\TabbyWebhookParser;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Support\ConfigValidator;
use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/**
 * v2.4.0 (Tabby) — the END-TO-END driver proof through the REAL package plumbing
 * (facade → HostedCheckoutFlow → TabbyGateway → WebhookController), entirely
 * network-free via Http::fake() and genuinely-verified STATIC shared-secret header
 * callbacks (NOT HMAC).
 *
 * It exercises the SINGLE-AXIS reference model (DESIGN §4): the row is keyed on
 * payment.id at initiation and NEVER re-keyed. The manual-capture BNPL lifecycle
 * (authorized webhook → RequiresCapture → Payments::capture on fulfillment → Succeeded;
 * close-as-void → Canceled; refund-post-close → Refunded), the 200+rejected CLEAN
 * decline (no exception), and the retrieve-based browser return collapsing onto the
 * webhook dedupe slot are all proven.
 */
const TB_WEBHOOK_SECRET = 'tabby_feature_secret_value_000001';
const TB_SECRET_KEY = 'sk_test_feature';
const TB_MERCHANT_CODE = 'ae_store_feature';
const TB_PAYMENT_ID = 'pay-a1b2c3d4-0000-4000-8000-000000000009';
const TB_CREATED_AT = '2026-01-01T00:00:00Z';

beforeEach(function (): void {
    $config = TabbyConfig::fromArray([
        'secret_key' => TB_SECRET_KEY,
        'merchant_code' => TB_MERCHANT_CODE,
        'webhook_secret' => TB_WEBHOOK_SECRET,
        'base_url' => 'https://api.tabby.ai',
    ]);
    $status = new TabbyStatusMapper;

    $this->driver = new TabbyGateway(
        $config,
        $status,
        new TabbyErrorMapper,
        new TabbyWebhookParser($config, $status),
        $this->app->make(PaymentRepository::class),
    );

    config()->set('payments.gateways.tabby', ['driver' => TabbyGateway::class]);
    config()->set('payments.flows.pay_link_tabby', [
        'gateway' => 'tabby',
        'strategy' => 'hosted_checkout',
        'params' => ['mode' => 'payment'],
    ]);

    $driver = $this->driver;
    Payments::extend('tabby', fn () => $driver);

    $manager = $this->app->make(GatewayManager::class);
    $manager->registerFlow(HostedCheckoutFlow::name(), HostedCheckoutFlow::class);
    $manager->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class);

    Route::post('payments/webhook/{gateway}', WebhookController::class)
        ->middleware('api')->name('payments.webhook');
    Route::get('payments/webhook/{gateway}/return', [WebhookController::class, 'return'])
        ->middleware('api')->name('payments.webhook.return');
});

/** The faked /checkout 200 body for an ELIGIBLE session (created + web_url + is_available). */
function tbCheckoutEligible(): array
{
    return [
        'id' => 'session-feature',
        'status' => 'created',
        'payment' => [
            'id' => TB_PAYMENT_ID,
            'status' => 'CREATED',
            'amount' => '12.500',
            'currency' => 'KWD',
        ],
        'configuration' => [
            'available_products' => [
                'installments' => [['web_url' => 'https://checkout.tabby.ai/'.TB_PAYMENT_ID]],
            ],
            'products' => ['installments' => ['is_available' => true, 'rejection_reason' => null]],
        ],
    ];
}

/** The faked /checkout 200 body for a REJECTED (not eligible) session — a clean decline. */
function tbCheckoutRejected(): array
{
    return [
        'id' => 'session-feature',
        'status' => 'rejected',
        'payment' => ['id' => TB_PAYMENT_ID, 'status' => 'REJECTED', 'amount' => '12.500', 'currency' => 'KWD'],
        'configuration' => [
            'available_products' => ['installments' => []],
            'products' => ['installments' => ['is_available' => false, 'rejection_reason' => 'order_amount_too_high']],
        ],
    ];
}

/**
 * An authorized webhook payload (the payload IS the payment object — no event field).
 *
 * @param  array<string, mixed>  $overrides
 */
function tbPayment(array $overrides = []): array
{
    return array_merge([
        'id' => TB_PAYMENT_ID,
        'status' => 'authorized',
        'amount' => '12.500',
        'currency' => 'KWD',
        'created_at' => TB_CREATED_AT,
        'order' => ['reference_id' => 'feature'],
    ], $overrides);
}

/** The genuinely-matching static shared-secret header. */
function tbHeaders(string $value = TB_WEBHOOK_SECRET): array
{
    return ['X-Tabby-Webhook-Secret' => $value];
}

function initiateTabbyCheckout(string $idem): Payment
{
    Http::fake(['*/api/v2/checkout' => Http::response(tbCheckoutEligible(), 200)]);

    Payments::flow('pay_link_tabby')
        ->charge(Money::of('12.500', 'KWD'))
        ->idempotencyKey($idem)
        ->execute();

    return Payment::query()->where('idempotency_key', $idem)->firstOrFail();
}

it('initiates a hosted checkout redirect to the web_url and keys the row on payment.id', function (): void {
    Http::fake(['*/api/v2/checkout' => Http::response(tbCheckoutEligible(), 200)]);

    $pending = Payments::flow('pay_link_tabby')
        ->charge(Money::of('12.500', 'KWD'))
        ->idempotencyKey('tb-init')
        ->execute();

    expect($pending->requiresAction())->toBeTrue()
        ->and($pending->redirectUrl())->toContain('checkout.tabby.ai/'.TB_PAYMENT_ID)
        ->and($pending->status())->toBe(PaymentStatus::Created);

    $row = Payment::query()->where('idempotency_key', 'tb-init')->firstOrFail();
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and($row->gatewayReference())->toBe(TB_PAYMENT_ID);

    // The checkout body carried the MAJOR-unit decimal string, currency, merchant_code,
    // the synthesized order.reference_id (= idempotency key), and the baked tabby_ref.
    Http::assertSent(function ($request): bool {
        $body = $request->data();
        $payment = $body['payment'] ?? [];

        return str_ends_with($request->url(), '/api/v2/checkout')
            && ($payment['amount'] ?? null) === '12.500'
            && ($payment['currency'] ?? null) === 'KWD'
            && ($body['merchant_code'] ?? null) === TB_MERCHANT_CODE
            && (($payment['order']['reference_id'] ?? null) === 'tb-init');
    });
});

it('protects driver-owned checkout keys from hostile gatewayOptions, passing through lang/token + Tier-3 overrides', function (): void {
    // DESIGN §7a: gatewayOptions is a Tier-3 approval-rate enrichment surface, but the
    // driver-owned keys are re-asserted AFTER the merge so an override can never hijack
    // the amount/currency (money), order.reference_id (the return-recovery key),
    // merchant_code, or merchant_urls (the payment-confirmation redirect). lang/token are
    // reserved top-level passthrough; any other key (e.g. buyer) is a legitimate override.
    Http::fake(['*/api/v2/checkout' => Http::response(tbCheckoutEligible(), 200)]);

    Payments::flow('pay_link_tabby')
        ->charge(Money::of('12.500', 'KWD'))
        ->idempotencyKey('tb-hostile')
        ->returnUrl('https://merchant.example/thanks')
        ->withGatewayOptions([
            // Hostile attempts at the PROTECTED driver-owned keys:
            'amount' => '0.001',
            'currency' => 'USD',
            'order' => ['reference_id' => 'attacker-ref', 'items' => []],
            'merchant_code' => 'evil_code',
            'merchant_urls' => ['success' => 'https://evil.example/steal'],
            // Legitimate reserved passthrough + a Tier-3 sub-object override:
            'lang' => 'ar',
            'token' => 'tok_recheckout',
            'buyer' => ['name' => 'Override Buyer', 'email' => 'o@x.test', 'phone' => '500000001'],
        ])
        ->execute();

    Http::assertSent(function ($request): bool {
        if (! str_ends_with($request->url(), '/api/v2/checkout')) {
            return false;
        }
        $body = $request->data();
        $payment = is_array($body['payment'] ?? null) ? $body['payment'] : [];
        $merchantUrls = (string) json_encode($body['merchant_urls'] ?? []);

        return
            // PROTECTED — the driver-owned values win over every hostile override.
            ($payment['amount'] ?? null) === '12.500'
            && ($payment['currency'] ?? null) === 'KWD'
            && (($payment['order']['reference_id'] ?? null) === 'tb-hostile')
            && ($body['merchant_code'] ?? null) === TB_MERCHANT_CODE
            && str_contains($merchantUrls, 'tabby_ref=tb-hostile')
            && ! str_contains($merchantUrls, 'evil.example')
            // PASSTHROUGH + Tier-3 override landed as intended.
            && ($body['lang'] ?? null) === 'ar'
            && ($body['token'] ?? null) === 'tok_recheckout'
            && (($payment['buyer']['name'] ?? null) === 'Override Buyer');
    });
});

it('returns a CLEAN decline (row Failed, no exception, reason in raw) for a 200 rejected session', function (): void {
    Http::fake(['*/api/v2/checkout' => Http::response(tbCheckoutRejected(), 200)]);

    $pending = Payments::flow('pay_link_tabby')
        ->charge(Money::of('12.500', 'KWD'))
        ->idempotencyKey('tb-decline')
        ->execute();

    // No exception; not actionable; a Failed outcome.
    expect($pending->requiresAction())->toBeFalse()
        ->and($pending->redirectUrl())->toBeNull()
        ->and($pending->status())->toBe(PaymentStatus::Failed);

    $row = Payment::query()->where('idempotency_key', 'tb-decline')->firstOrFail();
    expect($row->status())->toBe(PaymentStatus::Failed)
        ->and($row->gatewayReference())->toBe(TB_PAYMENT_ID)
        ->and(WebhookEvent::query()->count())->toBe(0);

    // The human-readable rejection_reason is readable synchronously off the raw payload.
    $response = $this->driver->createCheckoutSession(new FlowContext(
        amount: Money::of('12.500', 'KWD'),
        idempotencyKey: 'tb-decline-direct',
    ));
    expect($response->status())->toBe(PaymentStatus::Failed)
        ->and($response->action())->toBeNull()
        ->and($response->raw()['configuration']['products']['installments']['rejection_reason'])
        ->toBe('order_amount_too_high');
});

it('advances to RequiresCapture on a valid-static-header authorized webhook (single-axis, no re-key)', function (): void {
    $row = initiateTabbyCheckout('tb-webhook');
    expect($row->gatewayReference())->toBe(TB_PAYMENT_ID);

    $this->postJson('payments/webhook/tabby', tbPayment(), tbHeaders())->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture)
        ->and($row->gatewayReference())->toBe(TB_PAYMENT_ID)   // never re-keyed (single axis)
        ->and(WebhookEvent::query()->count())->toBe(1);
});

it('400s a bad-static-header webhook and leaves the row untouched', function (): void {
    $row = initiateTabbyCheckout('tb-badsig');

    $this->postJson('payments/webhook/tabby', tbPayment(), tbHeaders('forged-value'))->assertStatus(400);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and(WebhookEvent::query()->count())->toBe(0);
});

it('captures the full amount to Succeeded with the cumulative captured total', function (): void {
    $row = initiateTabbyCheckout('tb-capture-full');
    $this->postJson('payments/webhook/tabby', tbPayment(), tbHeaders())->assertStatus(200);

    // POST /captures then the REQUIRED follow-up retrieve → CLOSED with the full capture.
    Http::fake([
        '*/api/v2/payments/*/captures' => Http::response(['id' => 'cap_1', 'amount' => '12.500'], 200),
        '*/api/v2/payments/'.TB_PAYMENT_ID => Http::response(tbPayment([
            'status' => 'closed',
            'closed_at' => '2026-01-01T01:00:00Z',
            'captures' => [['id' => 'cap_1', 'amount' => '12.500']],
        ]), 200),
    ]);

    Payments::capture($row->uuid(), Money::of('12.500', 'KWD'));

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->amountCaptured()->minorUnits())->toBe(12500);
});

it('keeps a partial capture at RequiresCapture (same-state) with the cumulative captured overlay', function (): void {
    $row = initiateTabbyCheckout('tb-capture-partial');
    $this->postJson('payments/webhook/tabby', tbPayment(), tbHeaders())->assertStatus(200);

    // Partial capture → the payment stays AUTHORIZED; the follow-up retrieve shows it.
    Http::fake([
        '*/api/v2/payments/*/captures' => Http::response(['id' => 'cap_1', 'amount' => '5.000'], 200),
        '*/api/v2/payments/'.TB_PAYMENT_ID => Http::response(tbPayment([
            'captures' => [['id' => 'cap_1', 'amount' => '5.000']],
        ]), 200),
    ]);

    Payments::capture($row->uuid(), Money::of('5.000', 'KWD'));

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture)   // same-state, still capturable
        ->and($row->amountCaptured()->minorUnits())->toBe(5000);   // cumulative overlay
});

it('accumulates two sequential partial captures to the cumulative total (the capture-direction MyFatoorah-analogue)', function (): void {
    // The exact corruption class that blocked MyFatoorah v2.3.0, in the CAPTURE direction:
    // capture() returns the CUMULATIVE Σcaptures from the follow-up retrieve and
    // applyLedger OVERLAYS/SETs amountCaptured — so 5+4 must land 9.000, NOT 4.000 (an
    // increment-into-an-overlay-slot regression) and NOT stay stuck at 5.000. A
    // Http::sequence serves the growing retrieve snapshot to each capture's follow-up GET
    // (a single flat retrieve stub would serve the stale first snapshot to both).
    $row = initiateTabbyCheckout('tb-capture-accumulate');
    $this->postJson('payments/webhook/tabby', tbPayment(), tbHeaders())->assertStatus(200);

    Http::fake([
        '*/api/v2/payments/*/captures' => Http::sequence()
            ->push(['id' => 'cap_1', 'amount' => '5.000'], 200)
            ->push(['id' => 'cap_2', 'amount' => '4.000'], 200),
        '*/api/v2/payments/'.TB_PAYMENT_ID => Http::sequence()
            ->push(tbPayment(['captures' => [['id' => 'cap_1', 'amount' => '5.000']]]), 200)
            ->push(tbPayment(['captures' => [
                ['id' => 'cap_1', 'amount' => '5.000'],
                ['id' => 'cap_2', 'amount' => '4.000'],
            ]]), 200),
    ]);

    Payments::capture($row->uuid(), Money::of('5.000', 'KWD'));
    $row->refresh();
    expect($row->amountCaptured()->minorUnits())->toBe(5000)
        ->and($row->status())->toBe(PaymentStatus::RequiresCapture);

    Payments::capture($row->uuid(), Money::of('4.000', 'KWD'));
    $row->refresh();
    expect($row->amountCaptured()->minorUnits())->toBe(9000)          // CUMULATIVE, not 4000, not stuck at 5000
        ->and($row->status())->toBe(PaymentStatus::RequiresCapture);  // 9 of 12.5 → still capturable
});

it('voids a fresh authorization to Canceled via close', function (): void {
    $row = initiateTabbyCheckout('tb-void');
    $this->postJson('payments/webhook/tabby', tbPayment(), tbHeaders())->assertStatus(200);

    // POST /close then the follow-up retrieve → still AUTHORIZED with ZERO captures = void.
    Http::fake([
        '*/api/v2/payments/*/close' => Http::response([], 200),
        '*/api/v2/payments/'.TB_PAYMENT_ID => Http::response(tbPayment(), 200),
    ]);

    Payments::void($row->uuid());

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Canceled);
});

it('voids AFTER a partial capture to Succeeded, preserving the captured ledger (partial-then-close)', function (): void {
    // close() with prior captures = "the rest will never ship": money DID move, so the
    // row is Succeeded and the previously-captured 5.000 ledger is PRESERVED (void carries
    // no amountCaptured → the overlay leaves it untouched). Never corrupted down or up.
    $row = initiateTabbyCheckout('tb-void-partial');
    $this->postJson('payments/webhook/tabby', tbPayment(), tbHeaders())->assertStatus(200);

    // Partial capture 5.000 → RequiresCapture, amount_captured 5.000.
    Http::fake([
        '*/api/v2/payments/*/captures' => Http::response(['id' => 'cap_1', 'amount' => '5.000'], 200),
        '*/api/v2/payments/'.TB_PAYMENT_ID => Http::response(tbPayment([
            'captures' => [['id' => 'cap_1', 'amount' => '5.000']],
        ]), 200),
    ]);
    Payments::capture($row->uuid(), Money::of('5.000', 'KWD'));
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture)
        ->and($row->amountCaptured()->minorUnits())->toBe(5000);

    // Close with the 5.000 capture standing → Succeeded, ledger preserved.
    Http::fake([
        '*/api/v2/payments/*/close' => Http::response([], 200),
        '*/api/v2/payments/'.TB_PAYMENT_ID => Http::response(tbPayment([
            'status' => 'closed',
            'closed_at' => '2026-01-01T02:00:00Z',
            'captures' => [['id' => 'cap_1', 'amount' => '5.000']],
        ]), 200),
    ]);
    Payments::void($row->uuid());
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)          // partial-then-close = money moved
        ->and($row->amountCaptured()->minorUnits())->toBe(5000);   // ledger PRESERVED, not corrupted
});

it('refunds a Succeeded (closed) row — partial → PartiallyRefunded, then remainder → Refunded', function (): void {
    $row = initiateTabbyCheckout('tb-refund');
    $this->postJson('payments/webhook/tabby', tbPayment(), tbHeaders())->assertStatus(200);

    // Capture the full amount → Succeeded (== CLOSED), so the refund precondition holds.
    Http::fake([
        '*/api/v2/payments/*/captures' => Http::response(['id' => 'cap_1', 'amount' => '12.500'], 200),
        '*/api/v2/payments/'.TB_PAYMENT_ID => Http::response(tbPayment([
            'status' => 'closed',
            'closed_at' => '2026-01-01T01:00:00Z',
            'captures' => [['id' => 'cap_1', 'amount' => '12.500']],
        ]), 200),
    ]);
    Payments::capture($row->uuid(), Money::of('12.500', 'KWD'));
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded);

    // Two sequential partial refunds. A Http::sequence() serves the GENUINE per-call
    // refund response to each POST /refunds — a single flat wildcard would be
    // first-match-wins for BOTH calls (and, pre-fix, was even shadowed by the earlier
    // retrieve stub), silently masking any regression that reads the refund response.
    Http::fake(['*/api/v2/payments/*/refunds' => Http::sequence()
        ->push(['id' => 're_1', 'amount' => '5.000'], 200)
        ->push(['id' => 're_2', 'amount' => '7.500'], 200)]);

    // A 5.000 partial refund → the driver returns the INCREMENT; the manager accumulates.
    Payments::refund($row->uuid(), Money::of('5.000', 'KWD'), 'customer_request');
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::PartiallyRefunded)
        ->and($row->amountRefunded()->minorUnits())->toBe(5000);

    // The remaining 7.500 → cumulative 12.500 → Refunded.
    Payments::refund($row->uuid(), Money::of('7.500', 'KWD'));
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Refunded)
        ->and($row->amountRefunded()->minorUnits())->toBe(12500);
});

it('maps a 409 refund to a non-retryable refund_disputed_conflict decline', function (): void {
    Http::fake(['*/api/v2/payments/*/refunds' => Http::response(['error' => 'payment is disputed'], 409)]);

    expect(fn () => $this->driver->refund(TB_PAYMENT_ID, Money::of('5.000', 'KWD')))
        ->toThrow(PaymentDeclinedException::class);

    try {
        $this->driver->refund(TB_PAYMENT_ID, Money::of('5.000', 'KWD'));
    } catch (PaymentDeclinedException $e) {
        expect($e->declineCode())->toBe('refund_disputed_conflict');
    }
});

it('collapses the retrieve-confirmed browser return onto the webhook dedupe slot (no double-apply)', function (): void {
    $row = initiateTabbyCheckout('tb-collapse');

    // Webhook first: claims the slot, advances to RequiresCapture.
    $this->postJson('payments/webhook/tabby', tbPayment(), tbHeaders())->assertStatus(200);
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture)
        ->and(WebhookEvent::query()->count())->toBe(1);

    // The UNSIGNED browser return recovers payment.id from the ledger (baked tabby_ref)
    // and performs a SERVER-SIDE retrieve, synthesizing the IDENTICAL eventId → a clean
    // duplicate no-op (200), NOT a second application.
    Http::fake(['*/api/v2/payments/'.TB_PAYMENT_ID => Http::response(tbPayment(), 200)]);

    $this->get('payments/webhook/tabby/return?tabby_ref=tb-collapse')->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture)
        ->and(WebhookEvent::query()->count())->toBe(1);   // still ONE slot — collapsed
});

it('200-ignores a browser return whose tabby_ref matches no ledger row', function (): void {
    initiateTabbyCheckout('tb-return-miss');

    // A forged/unknown tabby_ref → no row → null → the ingress 200-ignores (webhook stays
    // authoritative). No retrieve is even attempted.
    $this->get('payments/webhook/tabby/return?tabby_ref=totally-unknown')->assertStatus(200);

    expect(WebhookEvent::query()->count())->toBe(0);
});

it('fails a disclaimed-capability flow on tabby LOUDLY at ConfigValidator boot', function (string $strategy): void {
    // payment_intent requires Capability::CreateIntent and authorize_capture requires
    // Capability::Authorize — BOTH honestly disclaimed by Tabby (no server intent/authorize
    // primitive; the AUTHORIZED landing is a transitioner concern, not a capability).
    // Pointing either at tabby must fail the boot-time validation, not a live charge.
    $this->app->make(GatewayManager::class)
        ->registerFlow(AuthorizeCaptureFlow::name(), AuthorizeCaptureFlow::class);

    config()->set('payments.flows.pay_disclaimed', [
        'gateway' => 'tabby',
        'strategy' => $strategy,
        'params' => [],
    ]);

    $validator = $this->app->make(ConfigValidator::class);

    expect(fn () => $validator->validate())->toThrow(UnsupportedCapability::class);
})->with(['payment_intent', 'authorize_capture']);
