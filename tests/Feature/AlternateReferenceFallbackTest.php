<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\HostedCheckoutFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Tests\Support\WebhookDriver;
use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * v2.2.0 (Paymob) — the §5.4 CORE SEAM: the GENERALIZED alternate-reference
 * fallback in WebhookController::ingest(). It is the same re-key-on-first-
 * confirmation mechanism that upgrades a Stripe cs_ row to its pi_, driver-
 * agnostic: a row keyed on the CREATION-time correlation key (Paymob: the order
 * id) is located via NormalizedEvent::$alternateReferences when the event's
 * canonical reference (Paymob: the transaction id) misses, then upgraded to the
 * canonical one so later callbacks resolve directly.
 *
 * The regression half proves a []-alternates event (every EXISTING driver) takes
 * the BYTE-IDENTICAL existing path — the fallback loop is skipped entirely and the
 * 202-no-consume / claim-first ordering is unperturbed.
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

/** A hosted-checkout row keyed on its CREATION-time reference (Paymob: the order id). */
function altKeyedRow(string $reference): Payment
{
    return Payment::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'idempotency_key' => 'alt-'.$reference,
        'flow' => 'pay_link',
        'gateway' => 'webhookery',
        'strategy' => 'hosted_checkout',
        'gateway_reference' => $reference,
        'status' => PaymentStatus::Created,
        'currency' => 'USD',
        'amount_authorized' => 0,
        'amount_captured' => 0,
        'amount_refunded' => 0,
    ]);
}

it('re-keys an order-id row to the txn-id via the alternate-reference fallback, then matches the txn-id directly', function (): void {
    $orderId = '265715202';   // Paymob intention_order_id — the row's creation-time key
    $txnId = '192036465';     // Paymob obj.id — the callback's canonical reference

    $row = altKeyedRow($orderId);

    // 1) First confirmation: canonical reference is the txn id (MISSED by the
    // primary findByReference), but the event carries the order id as an alternate.
    // The ingress falls back, matches the order-id row, and UPGRADES it to the txn id.
    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_paymob_processed_1',
        type: 'transaction.processed',
        gatewayReference: $txnId,
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now(),
        alternateReferences: [$orderId],
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_paymob_processed_1'])
        ->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Processing)
        ->and($row->gatewayReference())->toBe($txnId); // upgraded order-id -> txn-id
    expect(WebhookEvent::query()->where('event_id', 'evt_paymob_processed_1')->exists())->toBeTrue();

    // 2) A later callback keyed directly on the txn id now matches via the PRIMARY
    // lookup (no fallback needed) — money-moving ops resolve off the ledger row.
    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_paymob_processed_2',
        type: 'transaction.processed',
        gatewayReference: $txnId,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now()->addMinute(),
        amountCaptured: Money::of('40.00', 'USD'),
        alternateReferences: [$orderId],
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_paymob_processed_2'])
        ->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->amountCaptured()->minorUnits())->toBe(4000)
        ->and($row->gatewayReference())->toBe($txnId);
});

it('takes the byte-identical existing path for a []-alternates event: a canonical miss 202s WITHOUT consuming a dedupe slot', function (): void {
    // No row exists for this reference. A []-alternates event (every existing
    // driver) skips the fallback loop entirely and hits the unchanged
    // 202-no-consume race branch.
    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_no_alt_miss',
        type: 'payment_intent.succeeded',
        gatewayReference: 'pi_no_row_yet',
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        amountCaptured: Money::of('40.00', 'USD'),
        // alternateReferences omitted -> default [] -> fallback never runs.
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_no_alt_miss'])
        ->assertStatus(202);

    // The §5.4 no-consume guarantee is preserved: no dedupe slot was burned.
    expect(WebhookEvent::query()->where('event_id', 'evt_no_alt_miss')->exists())->toBeFalse();
});

it('takes the byte-identical existing path for a []-alternates event: a canonical hit 200-applies via the primary lookup', function (): void {
    $reference = 'pi_direct_hit';
    $row = altKeyedRow($reference);

    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_no_alt_hit',
        type: 'payment_intent.succeeded',
        gatewayReference: $reference,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        amountCaptured: Money::of('40.00', 'USD'),
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_no_alt_hit'])
        ->assertStatus(200);

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->gatewayReference())->toBe($reference); // unchanged (no re-key)
});

it('still 202-no-consumes when alternates are present but every one misses (the fallback perturbs nothing)', function (): void {
    // No row matches the canonical reference OR any alternate. The fallback loop
    // runs, finds nothing, and falls through to the SAME 202-no-consume branch —
    // proving the loop never perturbs the race guarantee.
    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_alt_all_miss',
        type: 'transaction.processed',
        gatewayReference: '999999999',
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        amountCaptured: Money::of('40.00', 'USD'),
        alternateReferences: ['888888888', '777777777'],
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_alt_all_miss'])
        ->assertStatus(202);

    expect(WebhookEvent::query()->where('event_id', 'evt_alt_all_miss')->exists())->toBeFalse();
});
