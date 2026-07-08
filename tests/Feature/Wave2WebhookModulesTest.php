<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\DisputeClosed;
use Gulf\Payments\Events\DisputeOpened;
use Gulf\Payments\Events\PayoutReceived;
use Gulf\Payments\Events\RefundCreated;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentDispute;
use Gulf\Payments\Models\PaymentFee;
use Gulf\Payments\Models\PaymentPayout;
use Gulf\Payments\Models\PaymentRefund;
use Gulf\Payments\Support\SchemaFeatures;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Gulf\Payments\Tests\Support\WebhookDriver;
use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * WAVE 2 item D: webhook recognition write sites — charge.refunded /
 * charge.refund.updated (refunds), charge.dispute.created/updated/closed
 * (disputes — dispute.created STILL flips the payment to Disputed exactly as
 * before this wave; updated/closed are DISPUTE-ONLY and must NEVER touch
 * payment status), and payout.paid/failed/updated (payouts — never touch any
 * payment row at all).
 *
 * Mirrors WebhookIngressTest's harness: a fully controllable WebhookDriver
 * posted through the real controller pipeline (DB transaction, dedupe, ACK
 * codes) so the whole ingress is exercised end to end, not just the service
 * classes in isolation.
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

/**
 * Initiate a payment (via the fully-controllable WebhookDriver, which always
 * returns Processing from createIntent) and immediately drive it to Succeeded
 * via a real payment_intent.succeeded webhook — refund/dispute events are
 * only legal transitions FROM Succeeded (the state machine's ALLOWED table),
 * so every test below needs a genuinely-succeeded row to react against.
 *
 * Uses Pest's test() accessor (not $this) since this is a plain top-level
 * function, mirroring WebhookIngressTest's initiatePending() but going one
 * step further to reach Succeeded.
 */
function wave2InitiatePending(string $idem): string
{
    $pending = Payments::flow('pay_now')
        ->charge(Money::of('40.00', 'USD'))
        ->idempotencyKey($idem)
        ->execute();

    $reference = (string) $pending->gatewayReference();

    test()->driver->next(new NormalizedEvent(
        eventId: 'evt_'.$idem.'_succeeded',
        type: 'payment_intent.succeeded',
        gatewayReference: $reference,
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now(),
        amountCaptured: Money::of('40.00', 'USD'),
    ));

    test()->postJson('payments/webhook/webhookery', ['id' => 'evt_'.$idem.'_succeeded'])
        ->assertStatus(200);

    return $reference;
}

// --- charge.refunded / charge.refund.updated --------------------------------

it('item D: upserts PaymentRefund rows from a charge.refunded Charge object when refunds is enabled', function (): void {
    loadPaymentModule('refunds');

    $reference = wave2InitiatePending('wh-ref-1');

    $fired = null;
    $this->app->make('events')->listen(RefundCreated::class, function ($e) use (&$fired): void {
        $fired = $e->refund;
    });

    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_wh_ref_1',
        type: 'charge.refunded',
        gatewayReference: $reference,
        status: PaymentStatus::Refunded,
        occurredAt: Carbon::now(),
        amountRefunded: Money::of('40.00', 'USD'),
        raw: ['data' => ['object' => [
            'object' => 'charge',
            'payment_intent' => $reference,
            'amount_refunded' => 4000,
            'currency' => 'usd',
            'refunds' => ['data' => [[
                'object' => 'refund',
                'id' => 're_wh_1',
                'amount' => 4000,
                'currency' => 'usd',
                'status' => 'succeeded',
                'reason' => 'requested_by_customer',
            ]]],
        ]]],
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_wh_ref_1'])->assertStatus(200);

    $row = PaymentRefund::query()->where('gateway_reference', 're_wh_1')->first();

    expect($row)->not->toBeNull()
        ->and($row->amount)->toBe(4000)
        ->and($row->reason)->toBe('requested_by_customer')
        ->and($row->event_id)->toBe('evt_wh_ref_1')
        ->and($fired)->not->toBeNull()
        ->and($fired->is($row))->toBeTrue();

    $payment = Payment::query()->where('gateway_reference', $reference)->first();
    expect($payment->status())->toBe(PaymentStatus::Refunded);
});

it('item D: writes no PaymentRefund row from charge.refunded when refunds is off', function (): void {
    $reference = wave2InitiatePending('wh-ref-2');

    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_wh_ref_2',
        type: 'charge.refunded',
        gatewayReference: $reference,
        status: PaymentStatus::Refunded,
        occurredAt: Carbon::now(),
        amountRefunded: Money::of('40.00', 'USD'),
        raw: ['data' => ['object' => [
            'object' => 'charge',
            'payment_intent' => $reference,
            'refunds' => ['data' => [[
                'object' => 'refund', 'id' => 're_wh_2', 'amount' => 4000, 'currency' => 'usd',
            ]]],
        ]]],
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_wh_ref_2'])->assertStatus(200);

    expect(Schema::hasTable('payment_refunds'))->toBeFalse();

    $payment = Payment::query()->where('gateway_reference', $reference)->first();
    expect($payment->status())->toBe(PaymentStatus::Refunded);
});

it('item D: upserts a PaymentRefund row from a bare Refund object (charge.refund.updated)', function (): void {
    loadPaymentModule('refunds');

    $reference = wave2InitiatePending('wh-ref-3');

    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_wh_ref_3',
        type: 'charge.refund.updated',
        gatewayReference: $reference,
        status: PaymentStatus::Refunded,
        occurredAt: Carbon::now(),
        amountRefunded: Money::of('40.00', 'USD'),
        raw: ['data' => ['object' => [
            'object' => 'refund',
            'id' => 're_wh_3',
            'payment_intent' => $reference,
            'amount' => 4000,
            'currency' => 'usd',
            'status' => 'succeeded',
        ]]],
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_wh_ref_3'])->assertStatus(200);

    expect(PaymentRefund::query()->where('gateway_reference', 're_wh_3')->exists())->toBeTrue();
});

// --- charge.dispute.created / updated / closed ------------------------------

it('item D: dispute.created flips the payment to Disputed AND opens a PaymentDispute row', function (): void {
    loadPaymentModule('disputes');

    $reference = wave2InitiatePending('wh-dp-1');

    $opened = null;
    $this->app->make('events')->listen(DisputeOpened::class, function ($e) use (&$opened): void {
        $opened = $e->dispute;
    });

    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_wh_dp_1',
        type: 'charge.dispute.created',
        gatewayReference: $reference,
        status: PaymentStatus::Disputed,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => [
            'object' => 'dispute',
            'id' => 'dp_wh_1',
            'payment_intent' => $reference,
            'amount' => 4000,
            'currency' => 'usd',
            'status' => 'warning_needs_response',
            'created' => now()->timestamp,
            'evidence_details' => ['due_by' => now()->addDays(7)->timestamp],
        ]]],
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_wh_dp_1'])->assertStatus(200);

    $payment = Payment::query()->where('gateway_reference', $reference)->first();
    expect($payment->status())->toBe(PaymentStatus::Disputed);

    $dispute = PaymentDispute::query()->where('gateway_reference', 'dp_wh_1')->first();
    expect($dispute)->not->toBeNull()
        ->and($dispute->status)->toBe('needs_response')
        ->and($dispute->evidence_due_at)->not->toBeNull()
        ->and($dispute->resolved_at)->toBeNull()
        ->and($opened)->not->toBeNull()
        ->and($opened->is($dispute))->toBeTrue();
});

it('item D: dispute.updated/closed NEVER change payment status, but sync the dispute row and fire DisputeClosed', function (): void {
    loadPaymentModule('disputes');

    $reference = wave2InitiatePending('wh-dp-2');

    // First open the dispute (payment -> Disputed).
    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_wh_dp_2a',
        type: 'charge.dispute.created',
        gatewayReference: $reference,
        status: PaymentStatus::Disputed,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => [
            'object' => 'dispute', 'id' => 'dp_wh_2', 'payment_intent' => $reference,
            'amount' => 4000, 'currency' => 'usd', 'status' => 'needs_response',
            'created' => now()->timestamp,
        ]]],
    ));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_wh_dp_2a'])->assertStatus(200);

    $payment = Payment::query()->where('gateway_reference', $reference)->first();
    expect($payment->status())->toBe(PaymentStatus::Disputed);

    // dispute.updated: status detail changes, payment status must NOT move.
    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_wh_dp_2b',
        type: 'charge.dispute.updated',
        gatewayReference: $reference,
        status: PaymentStatus::Disputed,
        occurredAt: Carbon::now()->addMinute(),
        raw: ['data' => ['object' => [
            'object' => 'dispute', 'id' => 'dp_wh_2', 'payment_intent' => $reference,
            'amount' => 4000, 'currency' => 'usd', 'status' => 'under_review',
        ]]],
    ));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_wh_dp_2b'])->assertStatus(200);

    expect($payment->fresh()->status())->toBe(PaymentStatus::Disputed);

    $dispute = PaymentDispute::query()->where('gateway_reference', 'dp_wh_2')->first();
    expect($dispute->status)->toBe('under_review')
        ->and($dispute->resolved_at)->toBeNull();

    $closed = null;
    $this->app->make('events')->listen(DisputeClosed::class, function ($e) use (&$closed): void {
        $closed = $e->dispute;
    });

    // dispute.closed (won): payment status still must NOT move; dispute resolves.
    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_wh_dp_2c',
        type: 'charge.dispute.closed',
        gatewayReference: $reference,
        status: PaymentStatus::Disputed,
        occurredAt: Carbon::now()->addMinutes(2),
        raw: ['data' => ['object' => [
            'object' => 'dispute', 'id' => 'dp_wh_2', 'payment_intent' => $reference,
            'amount' => 4000, 'currency' => 'usd', 'status' => 'won',
        ]]],
    ));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_wh_dp_2c'])->assertStatus(200);

    expect($payment->fresh()->status())->toBe(PaymentStatus::Disputed);

    $dispute = $dispute->fresh();
    expect($dispute->status)->toBe('won')
        ->and($dispute->resolved_at)->not->toBeNull()
        ->and($closed)->not->toBeNull()
        ->and($closed->is($dispute))->toBeTrue();
});

it('item D: dispute.created still flips status to Disputed when disputes is off, but writes no dispute row', function (): void {
    $reference = wave2InitiatePending('wh-dp-3');

    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_wh_dp_3',
        type: 'charge.dispute.created',
        gatewayReference: $reference,
        status: PaymentStatus::Disputed,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => [
            'object' => 'dispute', 'id' => 'dp_wh_3', 'payment_intent' => $reference,
            'amount' => 4000, 'currency' => 'usd', 'status' => 'needs_response',
        ]]],
    ));
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_wh_dp_3'])->assertStatus(200);

    $payment = Payment::query()->where('gateway_reference', $reference)->first();
    // Unchanged from today: dispute.created still flips the payment.
    expect($payment->status())->toBe(PaymentStatus::Disputed)
        ->and(Schema::hasTable('payment_disputes'))->toBeFalse();
});

// --- payout.paid / failed / updated -----------------------------------------

it('item D: upserts a PaymentPayout row from payout.paid and dispatches PayoutReceived, without touching any payment', function (): void {
    loadPaymentModule('payouts');

    // A pre-existing, unrelated payment row must stay untouched.
    $reference = wave2InitiatePending('wh-po-1');
    $before = Payment::query()->where('gateway_reference', $reference)->first()->status();

    $received = null;
    $this->app->make('events')->listen(PayoutReceived::class, function ($e) use (&$received): void {
        $received = $e->payout;
    });

    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_wh_po_1',
        type: 'payout.paid',
        gatewayReference: 'po_wh_1',
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => [
            'object' => 'payout',
            'id' => 'po_wh_1',
            'amount' => 50000,
            'currency' => 'usd',
            'status' => 'paid',
            'arrival_date' => now()->timestamp,
            'destination' => 'ba_wh_1',
        ]]],
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_wh_po_1'])->assertStatus(200);

    $payout = PaymentPayout::query()->where('gateway_reference', 'po_wh_1')->first();

    expect($payout)->not->toBeNull()
        ->and($payout->amount)->toBe(50000)
        ->and($payout->status)->toBe('paid')
        ->and($payout->destination)->toBe('ba_wh_1')
        ->and($received)->not->toBeNull()
        ->and($received->is($payout))->toBeTrue();

    $payment = Payment::query()->where('gateway_reference', $reference)->first();
    expect($payment->status())->toBe($before);
});

it('item D: writes no PaymentPayout row from payout.paid when payouts is off', function (): void {
    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_wh_po_2',
        type: 'payout.paid',
        gatewayReference: 'po_wh_2',
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => [
            'object' => 'payout', 'id' => 'po_wh_2', 'amount' => 50000, 'currency' => 'usd', 'status' => 'paid',
        ]]],
    ));

    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_wh_po_2'])->assertStatus(200);

    expect(Schema::hasTable('payment_payouts'))->toBeFalse();
});

it('item D: a redelivered payout.paid event does not double-write (dedupe slot honored)', function (): void {
    loadPaymentModule('payouts');

    $event = fn () => new NormalizedEvent(
        eventId: 'evt_wh_po_3',
        type: 'payout.paid',
        gatewayReference: 'po_wh_3',
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => [
            'object' => 'payout', 'id' => 'po_wh_3', 'amount' => 1000, 'currency' => 'usd', 'status' => 'paid',
        ]]],
    );

    $this->driver->next($event());
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_wh_po_3'])->assertStatus(200);

    $this->driver->next($event());
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_wh_po_3'])->assertStatus(200);

    expect(PaymentPayout::query()->where('gateway_reference', 'po_wh_3')->count())->toBe(1);
});

/**
 * Enable ONLY the fees flag + table — bypassing loadPaymentModule('fees'), which
 * auto-loads the 'payouts' dependency and thus masks the standalone-fees config
 * the installer/migration explicitly support. Runs the fees migration directly so
 * payment_fees exists WITHOUT payment_payouts.
 */
function wave2LoadFeesStandalone(): void
{
    config()->set('payments.schema.fees', true);

    $dir = dirname(__DIR__, 2).'/database/migrations/optional/fees';

    foreach (glob($dir.'/*.php') ?: [] as $file) {
        $migration = require $file;

        if (is_object($migration) && method_exists($migration, 'up')) {
            $migration->up();
        }
    }

    app(SchemaFeatures::class)->flush();
}

it('MAJOR: harvests a PaymentFee with null payout_id from an embedded balance_transactions payload when fees is enabled but payouts is OFF', function (): void {
    wave2LoadFeesStandalone();

    // The whole point: fees standalone, payouts absent. Querying payment_payouts
    // from upsertFee would throw ('no such table') → 500 → redelivery loop.
    expect(Schema::hasTable('payment_fees'))->toBeTrue()
        ->and(Schema::hasTable('payment_payouts'))->toBeFalse();

    $this->driver->next(new NormalizedEvent(
        eventId: 'evt_wh_fee_1',
        type: 'payout.paid',
        gatewayReference: 'po_fee_1',
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => [
            'object' => 'payout',
            'id' => 'po_fee_1',
            'amount' => 50000,
            'currency' => 'usd',
            'status' => 'paid',
            // An app-side expand embeds the balance-transaction fee breakdown.
            'balance_transactions' => ['data' => [[
                'id' => 'txn_fee_1',
                'type' => 'payout',
                'fee' => 250,
                'currency' => 'usd',
            ]]],
        ]]],
    ));

    // No 500: the webhook ACKs 2xx and never queries payment_payouts.
    $this->postJson('payments/webhook/webhookery', ['id' => 'evt_wh_fee_1'])->assertStatus(200);

    $fee = PaymentFee::query()->where('gateway_reference', 'txn_fee_1')->first();

    expect($fee)->not->toBeNull()
        ->and($fee->amount)->toBe(250)
        ->and($fee->currency)->toBe('USD')
        ->and($fee->payout_id)->toBeNull()
        ->and($fee->feeable_type)->toBeNull()
        ->and($fee->feeable_id)->toBeNull();
});
