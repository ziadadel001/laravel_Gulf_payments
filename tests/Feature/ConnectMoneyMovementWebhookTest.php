<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\PayoutReceived;
use Gulf\Payments\Events\TransferCreated;
use Gulf\Payments\Events\TransferReversed;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentPayout;
use Gulf\Payments\Models\PaymentTransfer;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Tests\Support\ConnectManagementDriver;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;

/**
 * v2.0.0 Wave 5 — transfer + payout money-movement ingress through the REAL
 * /connect route (SPEC §5.4, ConnectWebhookIngressTest harness). These events are
 * a SIDE BRANCH (payout-class precedent): they claim their OWN acct-prefixed
 * (gateway, event_id) dedupe slot, route to TransferSync / PayoutSync ONLY, and
 * NEVER reach findByReference / the transitioner (no payment row is ever mutated).
 * transfer.updated is a PURE upsert of amount_reversed/status.
 *
 * Also pins R-REVERSE: the monotonic amount_reversed FLOOR — an out-of-order
 * transfer.updated (higher then a stale lower) leaves the row at the high-water
 * mark, keeps status 'reversed', and fires NO spurious TransferReversed.
 */
beforeEach(function (): void {
    $this->driver = new ConnectManagementDriver;

    config()->set('payments.gateways.connectery', ['driver' => ConnectManagementDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'connectery');

    $driver = $this->driver;
    Payments::extend('connectery', fn () => $driver);

    Route::post('payments/webhook/{gateway}/connect', [WebhookController::class, 'connect'])
        ->middleware('api')
        ->name('payments.webhook.connect');
});

/**
 * A transfer.* connect event whose data.object is a Stripe Transfer shape. The
 * connectedAccountId ($account) drives the acct-prefixed dedupe key.
 */
function transferConnectEvent(
    string $eventId,
    string $transferRef,
    int $amount,
    int $amountReversed,
    string $type = 'transfer.updated',
    string $account = 'acct_seller',
): NormalizedEvent {
    return new NormalizedEvent(
        eventId: $eventId,
        type: $type,
        gatewayReference: $transferRef,
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => [
            'id' => $transferRef,
            'object' => 'transfer',
            'amount' => $amount,
            'currency' => 'usd',
            'amount_reversed' => $amountReversed,
            'destination' => $account,
        ]]],
        connectedAccountId: $account,
    );
}

function connectedPayoutEvent(string $eventId, string $payoutRef, string $account): NormalizedEvent
{
    return new NormalizedEvent(
        eventId: $eventId,
        type: 'payout.paid',
        gatewayReference: $payoutRef,
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => [
            'id' => $payoutRef,
            'object' => 'payout',
            'amount' => 5000,
            'currency' => 'usd',
            'status' => 'paid',
        ]]],
        connectedAccountId: $account,
    );
}

// --- transfer.* through /connect ---------------------------------------------

it('ingests transfer.created via /connect — 200, upserts the row, acct-prefixed dedupe, NEVER the transitioner', function (): void {
    loadPaymentModule('transfers');

    $created = 0;
    $this->app->make('events')->listen(TransferCreated::class, function () use (&$created): void {
        $created++;
    });

    $this->driver->nextConnect(transferConnectEvent('evt_tc1', 'tr_ingress', 10000, 0, 'transfer.created'));

    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_tc1'])->assertStatus(200);

    $row = PaymentTransfer::query()->where('gateway_reference', 'tr_ingress')->first();

    expect($row)->not->toBeNull()
        ->and($row->amount)->toBe(10000)
        ->and($row->connected_account_id)->toBe('acct_seller')
        ->and($row->status)->toBe('paid')
        ->and($created)->toBe(1)
        // Stored id is acct-prefixed; the transitioner was never reached (no payment row).
        ->and(WebhookEvent::query()->where('event_id', 'acct_seller:evt_tc1')->exists())->toBeTrue()
        ->and(Payment::query()->count())->toBe(0);
});

it('transfer.updated is a PURE upsert (accumulates amount_reversed + fires the reversal DELTA), never a payment mutation', function (): void {
    loadPaymentModule('transfers');

    $deltas = [];
    $this->app->make('events')->listen(TransferReversed::class, function ($e) use (&$deltas): void {
        $deltas[] = $e->reversedAmount->minorUnits();
    });

    // created (0 reversed) then updated (3000) then updated (10000 = full).
    $this->driver->nextConnect(transferConnectEvent('evt_u0', 'tr_upd', 10000, 0, 'transfer.created'));
    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_u0'])->assertStatus(200);

    $this->driver->nextConnect(transferConnectEvent('evt_u1', 'tr_upd', 10000, 3000));
    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_u1'])->assertStatus(200);

    $this->driver->nextConnect(transferConnectEvent('evt_u2', 'tr_upd', 10000, 10000));
    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_u2'])->assertStatus(200);

    $row = PaymentTransfer::query()->where('gateway_reference', 'tr_upd')->first();

    expect($row->amount_reversed)->toBe(10000)
        ->and($row->status)->toBe('reversed')
        ->and($deltas)->toBe([3000, 7000])
        ->and(Payment::query()->count())->toBe(0);
});

it('R-REVERSE: an OUT-OF-ORDER transfer.updated (higher then stale-lower) holds the high-water mark, keeps reversed, fires no spurious event', function (): void {
    loadPaymentModule('transfers');

    $deltas = [];
    $this->app->make('events')->listen(TransferReversed::class, function ($e) use (&$deltas): void {
        $deltas[] = $e->reversedAmount->minorUnits();
    });

    // Establish the transfer, then a full reversal.
    $this->driver->nextConnect(transferConnectEvent('evt_o0', 'tr_ooo', 10000, 0, 'transfer.created'));
    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_o0'])->assertStatus(200);

    $this->driver->nextConnect(transferConnectEvent('evt_o1', 'tr_ooo', 10000, 10000));
    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_o1'])->assertStatus(200);

    // A STALE, out-of-order transfer.updated redelivered AFTER the full reversal —
    // carries a LOWER amount_reversed (3000). It must NOT regress the stored total,
    // NOT flip status back to partially_reversed, and NOT fire a reversal event.
    $this->driver->nextConnect(transferConnectEvent('evt_o2_stale', 'tr_ooo', 10000, 3000));
    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_o2_stale'])->assertStatus(200);

    $row = PaymentTransfer::query()->where('gateway_reference', 'tr_ooo')->first();

    expect($row->amount_reversed)->toBe(10000)      // high-water mark held
        ->and($row->status)->toBe('reversed')       // 'reversed' is sticky
        ->and($deltas)->toBe([10000]);              // only the genuine reversal fired
});

it('a same-account redelivery of a transfer event dedupes (claim-first) and does not double-write', function (): void {
    loadPaymentModule('transfers');

    $created = 0;
    $this->app->make('events')->listen(TransferCreated::class, function () use (&$created): void {
        $created++;
    });

    $this->driver->nextConnect(transferConnectEvent('evt_dup', 'tr_dup', 5000, 0, 'transfer.created'));
    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_dup'])->assertStatus(200);

    // Same event_id under the same account → deduped on the (gateway, acct:evt) unique.
    $this->driver->nextConnect(transferConnectEvent('evt_dup', 'tr_dup', 5000, 0, 'transfer.created'));
    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_dup'])->assertStatus(200);

    expect(PaymentTransfer::query()->where('gateway_reference', 'tr_dup')->count())->toBe(1)
        ->and($created)->toBe(1)
        ->and(WebhookEvent::query()->where('event_id', 'acct_seller:evt_dup')->count())->toBe(1);
});

// --- connected payout.* through /connect --------------------------------------

it('ingests a CONNECTED payout.paid via /connect — 200, records connected_account_id, fires PayoutReceived, never the transitioner', function (): void {
    loadPaymentModule('payouts');

    $received = 0;
    $this->app->make('events')->listen(PayoutReceived::class, function () use (&$received): void {
        $received++;
    });

    $this->driver->nextConnect(connectedPayoutEvent('evt_po1', 'po_ingress', 'acct_seller'));

    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_po1'])->assertStatus(200);

    $row = PaymentPayout::query()->where('gateway_reference', 'po_ingress')->first();

    expect($row)->not->toBeNull()
        ->and($row->amount)->toBe(5000)
        ->and($row->status)->toBe('paid')
        ->and($row->connected_account_id)->toBe('acct_seller')
        ->and($received)->toBe(1)
        ->and(WebhookEvent::query()->where('event_id', 'acct_seller:evt_po1')->exists())->toBeTrue()
        ->and(Payment::query()->count())->toBe(0);
});
