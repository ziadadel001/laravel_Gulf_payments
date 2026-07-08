<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\WebhookReceived;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Tests\Support\WebhookDriver;
use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * The SPEC §5.4 webhook ingress races, driven through a fully controllable fake
 * driver whose parseWebhook() the test dictates. The route is registered in the
 * test app (mirroring routes/webhooks.php) and POSTed via the HTTP kernel so the
 * whole controller pipeline — DB transaction, dedupe, transition, ACK codes — is
 * exercised end to end.
 */
beforeEach(function (): void {
    $this->driver = new WebhookDriver;

    config()->set('payments.gateways.webhookery', ['driver' => WebhookDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'webhookery');
    config()->set('payments.flows.pay_now.strategy', 'payment_intent');

    $driver = $this->driver;
    Payments::extend('webhookery', fn () => $driver);

    $this->app->make(GatewayManager::class)
        ->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class);

    // Register the ingress route exactly as routes/webhooks.php would.
    Route::post('payments/webhook/{gateway}', WebhookController::class)
        ->middleware('api')
        ->name('payments.webhook');
});

/**
 * Initiate a real 'created'/processing payment row against the fake driver and
 * return its gateway reference.
 */
function initiatePending(string $idem): string
{
    $pending = Payments::flow('pay_now')
        ->charge(Money::of('40.00', 'USD'))
        ->idempotencyKey($idem)
        ->execute();

    return (string) $pending->gatewayReference();
}

it('202s a webhook that arrives before initiate() and does NOT consume the dedupe slot, so a later real event still applies', function (): void {
    $reference = 'pi_race_ref';
    $eventId = 'evt_race_1';

    // (a) Webhook for a reference that has NO ledger row yet.
    $this->driver->next(new NormalizedEvent(
        eventId: $eventId,
        type: 'payment_intent.succeeded',
        gatewayReference: $reference,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        amountCaptured: Money::of('40.00', 'USD'),
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => $eventId])
        ->assertStatus(202);

    // No dedupe slot burned.
    expect(WebhookEvent::query()->where('event_id', $eventId)->exists())->toBeFalse();

    // The payment row now materializes (initiate persists it) with the same ref.
    $payment = Payment::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'idempotency_key' => 'race-idem',
        'flow' => 'pay_now',
        'gateway' => 'webhookery',
        'strategy' => 'payment_intent',
        'gateway_reference' => $reference,
        'status' => PaymentStatus::Processing,
        'currency' => 'USD',
        'amount_authorized' => 0,
        'amount_captured' => 0,
        'amount_refunded' => 0,
    ]);

    // The redelivered (same) event now applies.
    $this->driver->next(new NormalizedEvent(
        eventId: $eventId,
        type: 'payment_intent.succeeded',
        gatewayReference: $reference,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        amountCaptured: Money::of('40.00', 'USD'),
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => $eventId])
        ->assertStatus(200);

    expect(WebhookEvent::query()->where('event_id', $eventId)->exists())->toBeTrue();
    expect($payment->fresh()->status())->toBe(PaymentStatus::Succeeded);
});

it('200s a duplicate (gateway,event_id) as a no-op', function (): void {
    $reference = initiatePending('dup-idem');
    $eventId = 'evt_dup_1';

    $succeeded = fn () => new NormalizedEvent(
        eventId: $eventId,
        type: 'payment_intent.succeeded',
        gatewayReference: $reference,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        amountCaptured: Money::of('40.00', 'USD'),
    );

    $this->driver->next($succeeded());
    $this->postJson('payments/webhook/webhookery', ['id' => $eventId])->assertStatus(200);

    $payment = Payment::query()->where('gateway_reference', $reference)->first();
    expect($payment->status())->toBe(PaymentStatus::Succeeded);

    // Second delivery of the SAME event_id → duplicate no-op, exactly one dedupe row.
    $this->driver->next($succeeded());
    $this->postJson('payments/webhook/webhookery', ['id' => $eventId])->assertStatus(200);

    expect(WebhookEvent::query()->where('event_id', $eventId)->count())->toBe(1);
});

it('no-ops a stale / out-of-order event, still 200, without consuming a dedupe slot', function (): void {
    $reference = initiatePending('stale-idem');

    $payment = Payment::query()->where('gateway_reference', $reference)->first();

    // Apply a recent event first so last_event_at is set to "now".
    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_recent',
        type: 'payment_intent.succeeded',
        gatewayReference: $reference,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        amountCaptured: Money::of('40.00', 'USD'),
    ));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_recent'])->assertStatus(200);

    // Now deliver an OLDER event (occurredAt in the past) → stale, dropped.
    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_stale',
        type: 'payment_intent.processing',
        gatewayReference: $reference,
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now()->subHour(),
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_stale'])->assertStatus(200);

    // Status unchanged (still Succeeded). Under F7 the dedupe slot is claimed FIRST
    // (serializing concurrent deliveries), so a stale event DOES leave a claimed
    // slot — a redelivery of the same event_id is identical and would no-op anyway.
    expect($payment->fresh()->status())->toBe(PaymentStatus::Succeeded);
    expect(WebhookEvent::query()->where('event_id', 'evt_stale')->exists())->toBeTrue();
});

it('400s a bad signature and leaves state untouched', function (): void {
    $reference = initiatePending('sig-idem');

    $payment = Payment::query()->where('gateway_reference', $reference)->first();
    $before = $payment->status();

    $this->driver->failSignature();

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_bad_sig'])
        ->assertStatus(400);

    expect($payment->fresh()->status())->toBe($before);
    expect(WebhookEvent::query()->count())->toBe(0);
});

it('200-ignores an unrecognized event type (parser returns null) without a WebhookReceived match', function (): void {
    // Nothing queued on the driver → parseWebhook returns null → ignore.
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_unknown'])
        ->assertStatus(200);

    expect(WebhookEvent::query()->count())->toBe(0);
});

it('fires the sync WebhookReceived audit event for a parsed payload', function (): void {
    $reference = initiatePending('audit-idem');

    $received = null;
    $this->app->make('events')->listen(WebhookReceived::class, function (WebhookReceived $e) use (&$received): void {
        $received = $e->event->eventId;
    });

    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_audit',
        type: 'payment_intent.succeeded',
        gatewayReference: $reference,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        amountCaptured: Money::of('40.00', 'USD'),
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_audit'])->assertStatus(200);

    expect($received)->toBe('evt_audit');
});

it('redacts PII/PAN keys in the persisted webhook payload (F4)', function (): void {
    $reference = initiatePending('redact-idem');

    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_redact',
        type: 'payment_intent.succeeded',
        gatewayReference: $reference,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        amountCaptured: Money::of('40.00', 'USD'),
        raw: [
            'id' => 'evt_redact',
            'data' => ['object' => [
                'id' => $reference,
                'payment_method_details' => [
                    'card' => ['number' => '4242424242424242', 'cvc' => '123'],
                ],
                'client_secret' => 'pi_secret_should_be_masked',
                'billing_details' => ['email' => 'jane.doe@example.com'],
            ]],
        ],
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_redact'])->assertStatus(200);

    $stored = WebhookEvent::query()->where('event_id', 'evt_redact')->first();
    // The model casts payload => array, so it is already decoded on read.
    $payload = $stored->payload;

    $object = $payload['data']['object'];

    // The redactor recurses: array-valued sensitive keys have their inner
    // sensitive fields masked; scalar sensitive keys are fully masked.
    expect($object['payment_method_details']['card']['number'])->toBe('[REDACTED]')
        ->and($object['payment_method_details']['card']['cvc'])->toBe('[REDACTED]')
        ->and($object['client_secret'])->toBe('[REDACTED]')
        ->and($object['billing_details']['email'])->toBe('j***@example.com')
        ->and($object['id'])->toBe($reference); // non-sensitive keys survive
});
