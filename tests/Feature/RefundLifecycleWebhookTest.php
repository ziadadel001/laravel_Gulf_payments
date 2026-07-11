<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\PaymentFailed;
use Gulf\Payments\Events\PaymentPartiallyRefunded;
use Gulf\Payments\Events\PaymentProcessing;
use Gulf\Payments\Events\PaymentRefunded;
use Gulf\Payments\Events\PaymentSucceeded;
use Gulf\Payments\Events\RefundCanceled;
use Gulf\Payments\Events\RefundCreated;
use Gulf\Payments\Events\RefundFailed;
use Gulf\Payments\Events\RefundSucceeded;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentRefund;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Gulf\Payments\Tests\Support\WebhookDriver;
use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * MAJOR-2 / MINOR-1 (v2.0.0 Wave 1): the refund-LIFECYCLE webhook side branch
 * (Services\RefundSync::syncLifecycle) driven END TO END through the real
 * §5.4 controller pipeline — mirrors Wave2WebhookModulesTest's harness (a fully
 * controllable WebhookDriver posted through the route, real DB transaction +
 * dedupe + ACK codes).
 *
 * Covers: refund.created upsert, refund.failed failure_reason + RefundFailed,
 * refund.updated(succeeded) → RefundSucceeded via the webhook side branch
 * (GAP-1/2), charge.refund.updated(canceled) canceled_at + terminal fire, the
 * double-gated reversal firing EXACTLY ONCE across the failed +
 * charge.refund.updated(failed) pair, an amount-null failed event SKIPPING the
 * reversal gate (GAP-4), the module-OFF no-op, that the inert Processing/Refunded
 * placeholder is PROVABLY inert with respect to the parent payment (GAP-6), and
 * the MINOR-1 out-of-order regression guard.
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

    Route::post('payments/webhook/{gateway}', WebhookController::class)
        ->middleware('api')
        ->name('payments.webhook');
});

/** Initiate a payment and drive it to Succeeded; returns the pi_ reference. */
function rlwSucceeded(string $idem): string
{
    $pending = Payments::flow('pay_now')
        ->charge(Money::of('40.00', 'USD'))
        ->idempotencyKey($idem)
        ->execute();

    $reference = (string) $pending->gatewayReference();

    test()->driver->next(new NormalizedEvent(
        eventId: 'evt_'.$idem.'_ok',
        type: 'payment_intent.succeeded',
        gatewayReference: $reference,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        amountCaptured: Money::of('40.00', 'USD'),
    ));

    test()->postJson('payments/webhook/webhookery', ['id' => 'evt_'.$idem.'_ok'])
        ->assertStatus(200);

    return $reference;
}

/** A bare Refund-object lifecycle event (refund.created/failed) posted through the route. */
function rlwRefundEvent(string $reference, string $eventId, string $type, string $refundId, string $status, ?string $failureReason = null, int $amount = 4000): NormalizedEvent
{
    $object = [
        'object' => 'refund',
        'id' => $refundId,
        'payment_intent' => $reference,
        'charge' => 'ch_'.$refundId,
        'amount' => $amount,
        'currency' => 'usd',
        'status' => $status,
    ];

    if ($failureReason !== null) {
        $object['failure_reason'] = $failureReason;
    }

    // refund.created/updated/failed map to the inert Processing placeholder;
    // charge.refund.updated to the inert Refunded — both routed to the side
    // branch, never the transitioner.
    $placeholder = str_starts_with($type, 'charge.') ? PaymentStatus::Refunded : PaymentStatus::Processing;

    return new NormalizedEvent(
        eventId: $eventId,
        type: $type,
        gatewayReference: $reference,
        status: $placeholder,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => $object]],
    );
}

// --- (a) refund.created upserts a pending row -------------------------------

it('MAJOR-2 (a): refund.created upserts a pending row with null failure_reason/canceled_at and fires RefundCreated', function (): void {
    loadPaymentModule('refunds');

    $reference = rlwSucceeded('rlw-a');

    $created = null;
    $this->app->make('events')->listen(RefundCreated::class, function ($e) use (&$created): void {
        $created = $e->refund;
    });

    $this->driver->next(rlwRefundEvent($reference, 'evt_rlw_a', 'refund.created', 're_a1', 'pending'));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_a'])->assertStatus(200);

    $row = PaymentRefund::query()->where('gateway_reference', 're_a1')->first();

    expect($row)->not->toBeNull()
        ->and($row->status)->toBe('pending')
        ->and($row->failure_reason)->toBeNull()
        ->and($row->canceled_at)->toBeNull()
        ->and($created)->not->toBeNull()
        ->and($created->is($row))->toBeTrue();
});

// --- (b) refund.failed sets failure_reason and fires RefundFailed once -------

it('MAJOR-2 (b): refund.failed sets failure_reason and fires RefundFailed exactly once', function (): void {
    loadPaymentModule('refunds');

    $reference = rlwSucceeded('rlw-b');

    $failedCount = 0;
    $this->app->make('events')->listen(RefundFailed::class, function () use (&$failedCount): void {
        $failedCount++;
    });

    // Created (pending) first, then failed — the terminal fires on the change.
    $this->driver->next(rlwRefundEvent($reference, 'evt_rlw_b1', 'refund.created', 're_b1', 'pending'));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_b1'])->assertStatus(200);

    $this->driver->next(rlwRefundEvent($reference, 'evt_rlw_b2', 'refund.failed', 're_b1', 'failed', 'expired_or_canceled_card'));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_b2'])->assertStatus(200);

    $row = PaymentRefund::query()->where('gateway_reference', 're_b1')->first();

    expect($row->status)->toBe('failed')
        ->and($row->failure_reason)->toBe('expired_or_canceled_card')
        ->and($failedCount)->toBe(1);

    // A redelivery of the SAME failed event is deduped at the webhook layer —
    // syncLifecycle is not called again, so RefundFailed does not re-fire.
    $this->driver->next(rlwRefundEvent($reference, 'evt_rlw_b2', 'refund.failed', 're_b1', 'failed', 'expired_or_canceled_card'));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_b2'])->assertStatus(200);

    expect($failedCount)->toBe(1);
});

// --- (c) charge.refund.updated(canceled) sets canceled_at, fires once --------

it('MAJOR-2 (c) / GAP-6: charge.refund.updated(canceled) sets canceled_at, fires RefundCanceled once, and leaves the parent payment inert', function (): void {
    loadPaymentModule('refunds');

    $reference = rlwSucceeded('rlw-c');

    $canceledCount = 0;
    $this->app->make('events')->listen(RefundCanceled::class, function () use (&$canceledCount): void {
        $canceledCount++;
    });

    // GAP-6: the refund-lifecycle placeholder (Refunded, on the NormalizedEvent)
    // must NEVER drive the parent ledger. Spy on the money-MOVING payment events —
    // a genuine MAIN-path apply of the placeholder (or a real ledger reversal)
    // would fire one of these. PaymentSucceeded is intentionally NOT spied here:
    // the pending->canceled reversal recomputes the parent to Succeeded on its
    // zero ledger and, per the ratified applyRefundReversal contract, re-fires the
    // resolved-status event — that is a reversal re-emit, not a main-path apply of
    // the placeholder (see last_event_at below, which the main path always
    // advances and the side branch never does).
    $movementFired = false;
    foreach ([PaymentProcessing::class, PaymentRefunded::class, PaymentPartiallyRefunded::class, PaymentFailed::class] as $paymentEvent) {
        $this->app->make('events')->listen($paymentEvent, function () use (&$movementFired): void {
            $movementFired = true;
        });
    }

    $payment = Payment::query()->where('gateway_reference', $reference)->first();
    $capturedBefore = $payment->amountCaptured()->minorUnits();
    $lastEventBefore = $payment->lastEventAt()?->getTimestamp();

    $this->driver->next(rlwRefundEvent($reference, 'evt_rlw_c1', 'refund.created', 're_c1', 'pending'));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_c1'])->assertStatus(200);

    $this->driver->next(rlwRefundEvent($reference, 'evt_rlw_c2', 'charge.refund.updated', 're_c1', 'canceled'));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_c2'])->assertStatus(200);

    $row = PaymentRefund::query()->where('gateway_reference', 're_c1')->first();
    $payment->refresh();

    expect($row->status)->toBe('canceled')
        ->and($row->canceled_at)->not->toBeNull()
        ->and($canceledCount)->toBe(1)
        // GAP-6 inertness: the placeholder never reached the transitioner's MAIN
        // apply path — proven by last_event_at NOT advancing (applyEventResult
        // always stamps it; the side branch never does). Parent status, captured,
        // and refunded are all unchanged, and no money-moving payment event fired.
        ->and($payment->status())->toBe(PaymentStatus::Succeeded)
        ->and($payment->amountCaptured()->minorUnits())->toBe($capturedBefore)
        ->and($payment->amountRefunded()->minorUnits())->toBe(0)
        ->and($payment->lastEventAt()?->getTimestamp())->toBe($lastEventBefore)
        ->and($movementFired)->toBeFalse();
});

// --- (d) double-gated reversal fires EXACTLY ONCE across failed + updated ------

it('MAJOR-2 (d): the reversal decrement applies exactly once across refund.failed + charge.refund.updated(failed)', function (): void {
    loadPaymentModule('refunds');

    $reference = rlwSucceeded('rlw-d');

    $failedCount = 0;
    $this->app->make('events')->listen(RefundFailed::class, function () use (&$failedCount): void {
        $failedCount++;
    });

    // charge.refunded moves amount_refunded UP to 4000 (two succeeded refunds)
    // via the MAIN transitioner path — the sole ledger-up authority.
    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_rlw_d0',
        type: 'charge.refunded',
        gatewayReference: $reference,
        status: PaymentStatus::Refunded,
        occurredAt: Carbon::now()->addSecond(),
        amountRefunded: Money::of('40.00', 'USD'),
        raw: ['data' => ['object' => [
            'object' => 'charge',
            'payment_intent' => $reference,
            'amount_refunded' => 4000,
            'currency' => 'usd',
            'refunds' => ['data' => [
                ['object' => 'refund', 'id' => 're_dA', 'amount' => 2000, 'currency' => 'usd', 'status' => 'succeeded'],
                ['object' => 'refund', 'id' => 're_dB', 'amount' => 2000, 'currency' => 'usd', 'status' => 'succeeded'],
            ]],
        ]]],
    ));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_d0'])->assertStatus(200);

    $payment = Payment::query()->where('gateway_reference', $reference)->first();
    expect($payment->amountRefunded()->minorUnits())->toBe(4000)
        ->and($payment->status())->toBe(PaymentStatus::Refunded);

    // refund.failed(re_dB): FROM succeeded (counts) TO failed → reverse 2000 ONCE.
    $this->driver->next(rlwRefundEvent($reference, 'evt_rlw_d1', 'refund.failed', 're_dB', 'failed', 'expired_or_canceled_card', 2000));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_d1'])->assertStatus(200);

    $payment->refresh();
    expect($payment->amountRefunded()->minorUnits())->toBe(2000)
        ->and($payment->status())->toBe(PaymentStatus::PartiallyRefunded);

    // charge.refund.updated(failed) for the SAME re_dB: oldStatus already failed
    // (non-counting) → the double gate does NOT fire a second decrement.
    $this->driver->next(rlwRefundEvent($reference, 'evt_rlw_d2', 'charge.refund.updated', 're_dB', 'failed', 'expired_or_canceled_card', 2000));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_d2'])->assertStatus(200);

    $payment->refresh();
    // Still 2000 — a double decrement would have driven it to 0.
    expect($payment->amountRefunded()->minorUnits())->toBe(2000)
        ->and($payment->status())->toBe(PaymentStatus::PartiallyRefunded)
        ->and($failedCount)->toBe(1);
});

// --- (e) module OFF → syncLifecycle is a no-op -------------------------------

it('MAJOR-2 (e): module OFF makes syncLifecycle a no-op (no row, no reversal, still 200)', function (): void {
    // Module intentionally NOT loaded.
    $reference = rlwSucceeded('rlw-e');

    $this->driver->next(rlwRefundEvent($reference, 'evt_rlw_e', 'refund.failed', 're_e1', 'failed', 'expired_or_canceled_card'));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_e'])->assertStatus(200);

    expect(Schema::hasTable('payment_refunds'))->toBeFalse();

    $payment = Payment::query()->where('gateway_reference', $reference)->first();
    expect($payment->status())->toBe(PaymentStatus::Succeeded)
        ->and($payment->amountRefunded()->minorUnits())->toBe(0);
});

// --- (f) the inert placeholder never drives the transitioner -----------------

it('MAJOR-2 (f) / GAP-6: the inert Processing placeholder never drives the transitioner and leaves the parent payment fully inert', function (): void {
    loadPaymentModule('refunds');

    $reference = rlwSucceeded('rlw-f');

    // GAP-6: refund.created carries the inert Processing placeholder. Because the
    // row is a fresh PENDING refund there is no reversal either, so NO payment-
    // level lifecycle event of ANY kind may fire — the parent must be entirely
    // untouched. Spy on the full set (including PaymentSucceeded, which — unlike
    // the (c) reversal case — genuinely must not fire here).
    $paymentTouched = false;
    foreach ([PaymentProcessing::class, PaymentRefunded::class, PaymentPartiallyRefunded::class, PaymentSucceeded::class, PaymentFailed::class] as $paymentEvent) {
        $this->app->make('events')->listen($paymentEvent, function () use (&$paymentTouched): void {
            $paymentTouched = true;
        });
    }

    $payment = Payment::query()->where('gateway_reference', $reference)->first();
    $capturedBefore = $payment->amountCaptured()->minorUnits();
    $lastEventBefore = $payment->lastEventAt()?->getTimestamp();

    // The claimed-slot side branch returns 200 and the transitioner's status apply
    // is never reached.
    $this->driver->next(rlwRefundEvent($reference, 'evt_rlw_f', 'refund.created', 're_f1', 'pending'));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_f'])->assertStatus(200);

    $payment->refresh();

    expect($payment->status())->toBe(PaymentStatus::Succeeded)
        // GAP-6 inertness: captured/refunded unchanged, last_event_at NOT advanced
        // (proving the main applyEventResult path was never entered), and no
        // payment-level lifecycle event fired at all.
        ->and($payment->amountCaptured()->minorUnits())->toBe($capturedBefore)
        ->and($payment->amountRefunded()->minorUnits())->toBe(0)
        ->and($payment->lastEventAt()?->getTimestamp())->toBe($lastEventBefore)
        ->and($paymentTouched)->toBeFalse();
});

// --- MINOR-1 out-of-order guard ----------------------------------------------

it('MINOR-1: an out-of-order refund.created(pending) after refund.failed does not regress the row or double-decrement', function (): void {
    loadPaymentModule('refunds');

    $reference = rlwSucceeded('rlw-oo');

    // Two succeeded refunds via charge.refunded → amount_refunded 4000, Refunded.
    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_rlw_oo0',
        type: 'charge.refunded',
        gatewayReference: $reference,
        status: PaymentStatus::Refunded,
        occurredAt: Carbon::now()->addSecond(),
        amountRefunded: Money::of('40.00', 'USD'),
        raw: ['data' => ['object' => [
            'object' => 'charge',
            'payment_intent' => $reference,
            'amount_refunded' => 4000,
            'currency' => 'usd',
            'refunds' => ['data' => [
                ['object' => 'refund', 'id' => 're_ooA', 'amount' => 2000, 'currency' => 'usd', 'status' => 'succeeded'],
                ['object' => 'refund', 'id' => 're_ooB', 'amount' => 2000, 'currency' => 'usd', 'status' => 'succeeded'],
            ]],
        ]]],
    ));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_oo0'])->assertStatus(200);

    // re_ooB fails → amount_refunded 2000, row failed, PartiallyRefunded.
    $this->driver->next(rlwRefundEvent($reference, 'evt_rlw_oo1', 'refund.failed', 're_ooB', 'failed', 'expired_or_canceled_card', 2000));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_oo1'])->assertStatus(200);

    $payment = Payment::query()->where('gateway_reference', $reference)->first();
    expect($payment->amountRefunded()->minorUnits())->toBe(2000);

    // OUT OF ORDER: a late refund.created(pending) for re_ooB must NOT regress the
    // terminal row back to pending, and its reversal gate must not re-fire.
    $this->driver->next(rlwRefundEvent($reference, 'evt_rlw_oo2', 'refund.created', 're_ooB', 'pending', null, 2000));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_oo2'])->assertStatus(200);

    $row = PaymentRefund::query()->where('gateway_reference', 're_ooB')->first();
    $payment->refresh();

    expect($row->status)->toBe('failed')
        ->and($payment->amountRefunded()->minorUnits())->toBe(2000)
        ->and($payment->status())->toBe(PaymentStatus::PartiallyRefunded);
});

// --- GAP-1 / GAP-2: webhook-driven RefundSucceeded via refund.updated ---------

it('GAP-1/2: refund.updated(succeeded) drives a pending row to succeeded via the side branch, fires RefundSucceeded once, and dedupes a redelivery', function (): void {
    loadPaymentModule('refunds');

    $reference = rlwSucceeded('rlw-up');

    // Spy on the refund-grained Succeeded terminal AND every payment-level
    // lifecycle event, registered AFTER the setup Succeeded so only fires caused
    // by the refund-lifecycle posts are observed (proving the transitioner's main
    // apply path is never entered — succeeded still counts against the charge, so
    // there is no reversal either).
    $succeededCount = 0;
    $this->app->make('events')->listen(RefundSucceeded::class, function () use (&$succeededCount): void {
        $succeededCount++;
    });

    $paymentTouched = false;
    foreach ([PaymentProcessing::class, PaymentRefunded::class, PaymentPartiallyRefunded::class, PaymentSucceeded::class, PaymentFailed::class] as $paymentEvent) {
        $this->app->make('events')->listen($paymentEvent, function () use (&$paymentTouched): void {
            $paymentTouched = true;
        });
    }

    $payment = Payment::query()->where('gateway_reference', $reference)->first();
    $capturedBefore = $payment->amountCaptured()->minorUnits();
    $lastEventBefore = $payment->lastEventAt()?->getTimestamp();

    // A refund.created lands the row pending (RefundCreated, no terminal yet).
    $this->driver->next(rlwRefundEvent($reference, 'evt_rlw_up1', 'refund.created', 're_up1', 'pending'));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_up1'])->assertStatus(200);

    expect(PaymentRefund::query()->where('gateway_reference', 're_up1')->value('status'))->toBe('pending');

    // GAP-2: the refund.updated event TYPE is routed by isRefundLifecycleEvent to
    // syncLifecycle (this is the ONLY test posting refund.updated through the
    // route). GAP-1: status=succeeded transitions the row pending -> succeeded and
    // fires the webhook-path RefundSucceeded terminal EXACTLY ONCE (the only
    // currently-untested webhook terminal — Failed/Canceled were already covered).
    $this->driver->next(rlwRefundEvent($reference, 'evt_rlw_up2', 'refund.updated', 're_up1', 'succeeded'));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_up2'])->assertStatus(200);

    $row = PaymentRefund::query()->where('gateway_reference', 're_up1')->first();

    expect($row->status)->toBe('succeeded')
        ->and($succeededCount)->toBe(1);

    // A redelivery of the SAME event_id is deduped at the webhook layer (the
    // (gateway,event_id) slot is already claimed), so syncLifecycle is not called
    // again and RefundSucceeded does NOT re-fire.
    $this->driver->next(rlwRefundEvent($reference, 'evt_rlw_up2', 'refund.updated', 're_up1', 'succeeded'));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_up2'])->assertStatus(200);

    $row->refresh();
    $payment->refresh();

    expect($succeededCount)->toBe(1)
        ->and($row->status)->toBe('succeeded')
        // The transitioner's main apply path was never touched for these refund-
        // lifecycle events: the parent payment is untouched (status, captured, and
        // refunded unchanged, last_event_at not advanced, no payment-level event).
        ->and($payment->status())->toBe(PaymentStatus::Succeeded)
        ->and($payment->amountCaptured()->minorUnits())->toBe($capturedBefore)
        ->and($payment->amountRefunded()->minorUnits())->toBe(0)
        ->and($payment->lastEventAt()?->getTimestamp())->toBe($lastEventBefore)
        ->and($paymentTouched)->toBeFalse();
});

// --- GAP-4: an amount-null failed event skips the reversal gate ---------------

it('GAP-4: a refund.failed carrying NO numeric amount skips the reversal — the aggregate ledger is left unchanged', function (): void {
    loadPaymentModule('refunds');

    $reference = rlwSucceeded('rlw-g');

    $failedCount = 0;
    $this->app->make('events')->listen(RefundFailed::class, function () use (&$failedCount): void {
        $failedCount++;
    });

    // charge.refunded drives amount_refunded UP to 4000 via the MAIN path (two
    // succeeded refunds), so re_gB currently COUNTS against the charge.
    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_rlw_g0',
        type: 'charge.refunded',
        gatewayReference: $reference,
        status: PaymentStatus::Refunded,
        occurredAt: Carbon::now()->addSecond(),
        amountRefunded: Money::of('40.00', 'USD'),
        raw: ['data' => ['object' => [
            'object' => 'charge',
            'payment_intent' => $reference,
            'amount_refunded' => 4000,
            'currency' => 'usd',
            'refunds' => ['data' => [
                ['object' => 'refund', 'id' => 're_gA', 'amount' => 2000, 'currency' => 'usd', 'status' => 'succeeded'],
                ['object' => 'refund', 'id' => 're_gB', 'amount' => 2000, 'currency' => 'usd', 'status' => 'succeeded'],
            ]],
        ]]],
    ));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_g0'])->assertStatus(200);

    $payment = Payment::query()->where('gateway_reference', $reference)->first();
    expect($payment->amountRefunded()->minorUnits())->toBe(4000)
        ->and($payment->status())->toBe(PaymentStatus::Refunded);

    // refund.failed(re_gB) whose data.object carries NO 'amount' key: the row still
    // transitions succeeded -> failed and RefundFailed fires (the event IS
    // processed), but syncLifecycle resolves amountMinor === null and therefore has
    // nothing to reverse — the amountMinor !== null gate on the reversal block
    // leaves the aggregate ledger ALONE (no decrement-by-zero, no fatal). This
    // isolates the null-amount branch: the status change happens, the reversal does
    // not.
    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_rlw_g1',
        type: 'refund.failed',
        gatewayReference: $reference,
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now()->addSeconds(2),
        raw: ['data' => ['object' => [
            'object' => 'refund',
            'id' => 're_gB',
            'payment_intent' => $reference,
            'charge' => 'ch_re_gB',
            'currency' => 'usd',
            'status' => 'failed',
            'failure_reason' => 'expired_or_canceled_card',
            // Deliberately NO 'amount' key — amountMinor resolves to null.
        ]]],
    ));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_rlw_g1'])->assertStatus(200);

    $row = PaymentRefund::query()->where('gateway_reference', 're_gB')->first();
    $payment->refresh();

    expect($row->status)->toBe('failed')
        ->and($failedCount)->toBe(1)
        // Reversal SKIPPED: the aggregate ledger and derived status are untouched.
        ->and($payment->amountRefunded()->minorUnits())->toBe(4000)
        ->and($payment->status())->toBe(PaymentStatus::Refunded);
});
