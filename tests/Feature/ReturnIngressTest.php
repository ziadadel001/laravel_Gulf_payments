<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Tests\Support\ReturnDriver;
use Gulf\Payments\Tests\Support\WebhookDriver;
use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;

/**
 * WAVE 4 return-URL ingress: GET {prefix}/{gateway}/return reuses the VERBATIM
 * §5.4 pipeline via WebhookController::return(). A driver implementing
 * SupportsReturnConfirmation confirms via a browser GET with the same
 * 202-unmatched / duplicate / stale semantics as a webhook; a driver that does
 * NOT implement the interface yields 404.
 */
beforeEach(function (): void {
    $this->driver = new ReturnDriver;

    config()->set('payments.gateways.returnery', ['driver' => ReturnDriver::class]);
    // A webhook-only gateway (no SupportsReturnConfirmation) to prove the 404.
    config()->set('payments.gateways.webhookery', ['driver' => WebhookDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'returnery');
    config()->set('payments.flows.pay_now.strategy', 'payment_intent');

    $driver = $this->driver;
    Payments::extend('returnery', fn () => $driver);
    Payments::extend('webhookery', fn () => new WebhookDriver);

    $this->app->make(GatewayManager::class)
        ->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class);

    // Register the return route exactly as routes/return.php would.
    Route::get('payments/webhook/{gateway}/return', [WebhookController::class, 'return'])
        ->middleware('api')
        ->name('payments.webhook.return');
});

function initiateReturnPending(string $idem): string
{
    $pending = Payments::flow('pay_now')
        ->charge(Money::of('40.00', 'USD'))
        ->idempotencyKey($idem)
        ->execute();

    return (string) $pending->gatewayReference();
}

it('404s a return for a driver that does not implement SupportsReturnConfirmation', function (): void {
    $this->get('payments/webhook/webhookery/return?session=abc')
        ->assertStatus(404);
});

it('confirms a matched return, advancing the row and claiming the dedupe slot', function (): void {
    $reference = initiateReturnPending('ret-ok');

    $this->driver->nextReturn(new NormalizedEvent(
        eventId: 'evt_ret_ok',
        type: 'payment_intent.succeeded',
        gatewayReference: $reference,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        amountCaptured: Money::of('40.00', 'USD'),
    ));

    $this->get('payments/webhook/returnery/return?ref='.$reference)->assertStatus(200);

    $payment = Payment::query()->where('gateway_reference', $reference)->first();
    expect($payment->status())->toBe(PaymentStatus::Succeeded)
        ->and(WebhookEvent::query()->where('event_id', 'evt_ret_ok')->exists())->toBeTrue();
});

it('202s a return that arrives before initiate() and does NOT consume the dedupe slot', function (): void {
    $reference = 'pi_ret_unmatched';

    $this->driver->nextReturn(new NormalizedEvent(
        eventId: 'evt_ret_unmatched',
        type: 'payment_intent.succeeded',
        gatewayReference: $reference,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        amountCaptured: Money::of('40.00', 'USD'),
    ));

    $this->get('payments/webhook/returnery/return?ref='.$reference)->assertStatus(202);

    expect(WebhookEvent::query()->where('event_id', 'evt_ret_unmatched')->exists())->toBeFalse();
});

it('200s a duplicate return (same event_id) as a no-op', function (): void {
    $reference = initiateReturnPending('ret-dup');

    $event = fn () => new NormalizedEvent(
        eventId: 'evt_ret_dup',
        type: 'payment_intent.succeeded',
        gatewayReference: $reference,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        amountCaptured: Money::of('40.00', 'USD'),
    );

    $this->driver->nextReturn($event());
    $this->get('payments/webhook/returnery/return')->assertStatus(200);

    $this->driver->nextReturn($event());
    $this->get('payments/webhook/returnery/return')->assertStatus(200);

    expect(WebhookEvent::query()->where('event_id', 'evt_ret_dup')->count())->toBe(1);
});

it('200-drops a stale/out-of-order return without changing status', function (): void {
    $reference = initiateReturnPending('ret-stale');
    $payment = Payment::query()->where('gateway_reference', $reference)->first();

    // A recent event first so last_event_at is "now".
    $this->driver->nextReturn(new NormalizedEvent(
        eventId: 'evt_ret_recent',
        type: 'payment_intent.succeeded',
        gatewayReference: $reference,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        amountCaptured: Money::of('40.00', 'USD'),
    ));
    $this->get('payments/webhook/returnery/return')->assertStatus(200);

    // Now an OLDER event → stale, dropped.
    $this->driver->nextReturn(new NormalizedEvent(
        eventId: 'evt_ret_stale',
        type: 'payment_intent.processing',
        gatewayReference: $reference,
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now()->subHour(),
    ));
    $this->get('payments/webhook/returnery/return')->assertStatus(200);

    expect($payment->fresh()->status())->toBe(PaymentStatus::Succeeded);
});

it('400s a return whose signature fails and leaves state untouched', function (): void {
    $reference = initiateReturnPending('ret-sig');
    $payment = Payment::query()->where('gateway_reference', $reference)->first();
    $before = $payment->status();

    $this->driver->failSignature();

    $this->get('payments/webhook/returnery/return')->assertStatus(400);

    expect($payment->fresh()->status())->toBe($before)
        ->and(WebhookEvent::query()->count())->toBe(0);
});

it('200-ignores a return the driver cannot confirm (parseReturn null)', function (): void {
    // Nothing queued → parseReturn returns null → ignore.
    $this->get('payments/webhook/returnery/return')->assertStatus(200);

    expect(WebhookEvent::query()->count())->toBe(0);
});
