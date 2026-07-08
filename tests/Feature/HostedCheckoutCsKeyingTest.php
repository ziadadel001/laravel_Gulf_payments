<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\HostedCheckoutFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Tests\Support\WebhookDriver;
use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * FOLLOW-UP #1 end-to-end: a payment-mode hosted Checkout Session has no
 * payment_intent at creation, so the ledger row is keyed on the 'cs_...' session
 * id. checkout.session.completed's canonical reference is the 'pi_...', which the
 * primary findByReference() misses — the ingress must fall back to the session id
 * carried on the event, match the cs_ row, and UPGRADE it to the pi_ so the later
 * payment_intent.succeeded matches directly.
 */
beforeEach(function (): void {
    $this->driver = new WebhookDriver;

    config()->set('payments.gateways.webhookery', ['driver' => WebhookDriver::class]);

    $driver = $this->driver;
    Payments::extend('webhookery', fn () => $driver);

    $this->app->make(GatewayManager::class)
        ->registerFlow(HostedCheckoutFlow::name(), HostedCheckoutFlow::class);

    Route::post('payments/webhook/{gateway}', WebhookController::class)
        ->middleware('api')
        ->name('payments.webhook');
});

/** A hosted-checkout row keyed on its cs_ session id (no payment_intent yet). */
function csKeyedRow(string $sessionId): Payment
{
    return Payment::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'idempotency_key' => 'hc-cs-'.$sessionId,
        'flow' => 'pay_link',
        'gateway' => 'webhookery',
        'strategy' => 'hosted_checkout',
        'gateway_reference' => $sessionId,
        'status' => PaymentStatus::Created,
        'currency' => 'USD',
        'amount_authorized' => 0,
        'amount_captured' => 0,
        'amount_refunded' => 0,
    ]);
}

function checkoutEvent(string $eventId, string $type, PaymentStatus $status, string $sessionId, ?string $paymentIntent, DateTimeInterface $at, ?Money $captured = null): NormalizedEvent
{
    return new NormalizedEvent(
        eventId: $eventId,
        type: $type,
        // Parser's canonical reference: pi_ when present, else the cs_ session id.
        gatewayReference: $paymentIntent ?? $sessionId,
        status: $status,
        occurredAt: $at,
        amountCaptured: $captured,
        raw: [
            'id' => $eventId,
            'type' => $type,
            'data' => ['object' => array_filter([
                'id' => $sessionId,
                'object' => 'checkout.session',
                'payment_intent' => $paymentIntent,
            ], static fn ($v): bool => $v !== null)],
        ],
    );
}

it('upgrades a cs_-keyed row to pi_ on checkout.session.completed, then applies payment_intent.succeeded', function (): void {
    $sessionId = 'cs_test_upgrade_1';
    $paymentIntent = 'pi_test_upgrade_1';

    $row = csKeyedRow($sessionId);

    // 1) checkout.session.completed — canonical ref is pi_ (missed by primary
    // lookup); the ingress falls back to the cs_ session id in raw and upgrades.
    $this->driver->next(checkoutEvent(
        'evt_cs_completed',
        'checkout.session.completed',
        PaymentStatus::Processing,
        $sessionId,
        $paymentIntent,
        Carbon::now(),
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_cs_completed'])->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Processing)
        ->and($row->gatewayReference())->toBe($paymentIntent); // upgraded cs_ -> pi_

    // 2) payment_intent.succeeded now matches the upgraded pi_ reference directly.
    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_pi_succeeded',
        type: 'payment_intent.succeeded',
        gatewayReference: $paymentIntent,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now()->addMinute(),
        amountCaptured: Money::of('40.00', 'USD'),
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_pi_succeeded'])->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->amountCaptured()->minorUnits())->toBe(4000);
});

it('matches a cs_-keyed row directly on checkout.session.expired (no payment_intent)', function (): void {
    $sessionId = 'cs_test_expired_1';

    $row = csKeyedRow($sessionId);

    // Expired carries no payment_intent, so the parser keys it on the cs_ id — the
    // primary lookup hits the row directly (no fallback needed) and it expires.
    $this->driver->next(checkoutEvent(
        'evt_cs_expired',
        'checkout.session.expired',
        PaymentStatus::Expired,
        $sessionId,
        null,
        Carbon::now(),
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_cs_expired'])->assertStatus(200);

    expect($row->fresh()->status())->toBe(PaymentStatus::Expired)
        ->and($row->fresh()->gatewayReference())->toBe($sessionId);
});
