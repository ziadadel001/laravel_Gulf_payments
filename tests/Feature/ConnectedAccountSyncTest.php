<?php

declare(strict_types=1);

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\ConnectedAccountCreated;
use Gulf\Payments\Events\ConnectedAccountDeauthorized;
use Gulf\Payments\Events\ConnectedAccountReady;
use Gulf\Payments\Events\ConnectedAccountRestricted;
use Gulf\Payments\Events\ConnectedAccountUpdated;
use Gulf\Payments\Models\PaymentConnectedAccount;
use Gulf\Payments\Services\ConnectedAccountSync;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Illuminate\Support\Carbon;

/**
 * v2.0.0 Wave 3 — Services\ConnectedAccountSync, the SOLE writer of
 * payment_connected_accounts. Fire-once Ready is PINNED; upserts are idempotent on
 * (gateway, gateway_reference).
 */
function accountUpdatedEvent(string $eventId, string $account, bool $charges, bool $payouts, array $extra = []): NormalizedEvent
{
    return new NormalizedEvent(
        eventId: $eventId,
        type: 'account.updated',
        gatewayReference: $account,
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => array_merge([
            'id' => $account,
            'object' => 'account',
            'type' => 'express',
            'charges_enabled' => $charges,
            'payouts_enabled' => $payouts,
            'details_submitted' => $charges && $payouts,
        ], $extra)]],
        connectedAccountId: $account,
    );
}

it('upserts idempotently on (gateway, gateway_reference) — a redelivery does not duplicate the row', function (): void {
    loadPaymentModule('connected_accounts');
    $sync = app(ConnectedAccountSync::class);

    $sync->syncFromWebhook('stripe', accountUpdatedEvent('evt_a', 'acct_dup', false, false));
    $sync->syncFromWebhook('stripe', accountUpdatedEvent('evt_a', 'acct_dup', false, false));

    expect(PaymentConnectedAccount::query()->where('gateway_reference', 'acct_dup')->count())->toBe(1);
});

it('fires ConnectedAccountReady EXACTLY ONCE on the charges&&payouts false->true flip, and NOT on later updates', function (): void {
    loadPaymentModule('connected_accounts');
    $sync = app(ConnectedAccountSync::class);

    $ready = 0;
    $updated = 0;
    app('events')->listen(ConnectedAccountReady::class, function () use (&$ready): void {
        $ready++;
    });
    app('events')->listen(ConnectedAccountUpdated::class, function () use (&$updated): void {
        $updated++;
    });

    // 1) not yet enabled — no Ready.
    $sync->syncFromWebhook('stripe', accountUpdatedEvent('evt_1', 'acct_ready', false, false));
    expect($ready)->toBe(0);

    // 2) the false->true flip — Ready fires ONCE.
    $sync->syncFromWebhook('stripe', accountUpdatedEvent('evt_2', 'acct_ready', true, true));
    expect($ready)->toBe(1);

    // 3) a later steady-state update (still ready) — Ready must NOT refire.
    $sync->syncFromWebhook('stripe', accountUpdatedEvent('evt_3', 'acct_ready', true, true));
    // The first call was a genuine INSERT (Created, not Updated); the two later
    // converging writes each fire Updated.
    expect($ready)->toBe(1)
        ->and($updated)->toBe(2);
});

it('is redelivery-safe for Ready — replaying the SAME enabling update does not refire', function (): void {
    loadPaymentModule('connected_accounts');
    $sync = app(ConnectedAccountSync::class);

    $ready = 0;
    app('events')->listen(ConnectedAccountReady::class, function () use (&$ready): void {
        $ready++;
    });

    $sync->syncFromWebhook('stripe', accountUpdatedEvent('evt_x', 'acct_redeliver', true, true));
    $sync->syncFromWebhook('stripe', accountUpdatedEvent('evt_x', 'acct_redeliver', true, true));

    expect($ready)->toBe(1);
});

it('fires ConnectedAccountRestricted when requirements move to past_due', function (): void {
    loadPaymentModule('connected_accounts');
    $sync = app(ConnectedAccountSync::class);

    $restricted = 0;
    app('events')->listen(ConnectedAccountRestricted::class, function () use (&$restricted): void {
        $restricted++;
    });

    $sync->syncFromWebhook('stripe', accountUpdatedEvent('evt_r1', 'acct_restr', true, true));
    expect($restricted)->toBe(0);

    $sync->syncFromWebhook('stripe', accountUpdatedEvent('evt_r2', 'acct_restr', true, true, [
        'requirements' => ['past_due' => ['external_account']],
    ]));

    expect($restricted)->toBe(1);
});

it('fires ConnectedAccountRestricted when disabled_reason becomes non-null', function (): void {
    loadPaymentModule('connected_accounts');
    $sync = app(ConnectedAccountSync::class);

    $restricted = 0;
    app('events')->listen(ConnectedAccountRestricted::class, function () use (&$restricted): void {
        $restricted++;
    });

    $sync->syncFromWebhook('stripe', accountUpdatedEvent('evt_d1', 'acct_disabled', true, true, [
        'requirements' => ['disabled_reason' => 'requirements.past_due'],
    ]));

    expect($restricted)->toBe(1);

    $row = PaymentConnectedAccount::query()->where('gateway_reference', 'acct_disabled')->first();
    expect($row->disabled_reason)->toBe('requirements.past_due');
});

it('stamps deauthorized_at once and fires ConnectedAccountDeauthorized once (redelivery-safe)', function (): void {
    loadPaymentModule('connected_accounts');
    $sync = app(ConnectedAccountSync::class);

    $deauthorized = 0;
    app('events')->listen(ConnectedAccountDeauthorized::class, function () use (&$deauthorized): void {
        $deauthorized++;
    });

    // A live row must exist first.
    $sync->syncFromWebhook('stripe', accountUpdatedEvent('evt_live', 'acct_deauth', true, true));

    $deauthEvent = new NormalizedEvent(
        eventId: 'evt_deauth',
        type: 'account.application.deauthorized',
        gatewayReference: 'acct_deauth',
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now(),
        raw: ['account' => 'acct_deauth', 'data' => ['object' => ['id' => 'ca_app_1', 'object' => 'application']]],
        connectedAccountId: 'acct_deauth',
    );

    $sync->syncFromWebhook('stripe', $deauthEvent);
    $sync->syncFromWebhook('stripe', $deauthEvent);

    expect($deauthorized)->toBe(1);

    $row = PaymentConnectedAccount::query()->where('gateway_reference', 'acct_deauth')->first();
    expect($row->deauthorized_at)->not->toBeNull();
});

it('insert-race adopt path: the adopting loser does NOT refire Ready (recomputes the before-snapshot from the winner)', function (): void {
    loadPaymentModule('connected_accounts');
    $sync = app(ConnectedAccountSync::class);

    $ready = 0;
    $created = 0;
    $updated = 0;
    app('events')->listen(ConnectedAccountReady::class, function () use (&$ready): void {
        $ready++;
    });
    app('events')->listen(ConnectedAccountCreated::class, function () use (&$created): void {
        $created++;
    });
    app('events')->listen(ConnectedAccountUpdated::class, function () use (&$updated): void {
        $updated++;
    });

    // Force the insert race deterministically: right before the LOSER's INSERT for
    // acct_race runs, a concurrent already-ready WINNER lands FIRST through the
    // sole-writer (its genuine INSERT fires Created + Ready ONCE). The loser's
    // save() then collides on unique(gateway, gateway_reference) and takes the
    // UniqueConstraintViolation adopt path — mirroring the Wave-1 MAJOR-1
    // adoption-test technique, but injected via the model's creating event since
    // the connect upsert has no driver seam between its read and its write. A
    // one-shot guard stops the winner's OWN insert from recursing.
    $raced = false;
    PaymentConnectedAccount::creating(function (PaymentConnectedAccount $model) use (&$raced, $sync): void {
        if ($raced || $model->gateway_reference !== 'acct_race') {
            return;
        }

        $raced = true;
        $sync->syncFromWebhook('stripe', accountUpdatedEvent('evt_winner', 'acct_race', true, true));
    });

    try {
        // The loser: SAME already-ready data, DISTINCT event id.
        $sync->syncFromWebhook('stripe', accountUpdatedEvent('evt_loser', 'acct_race', true, true));
    } finally {
        PaymentConnectedAccount::flushEventListeners();
    }

    // Ready fires EXACTLY ONCE overall (the winner's genuine false->true flip);
    // the adopting loser recomputed wasReady=true from the winner row and did NOT
    // refire. Without the recompute, the loser reused its stale wasReady=false and
    // fired Ready a SECOND time.
    expect($ready)->toBe(1)
        ->and($created)->toBe(1)   // one genuine INSERT — the winner
        ->and($updated)->toBe(1)   // the loser adopted -> a converging Updated
        ->and(PaymentConnectedAccount::query()->where('gateway_reference', 'acct_race')->count())->toBe(1);

    $row = PaymentConnectedAccount::query()->where('gateway_reference', 'acct_race')->first();
    expect((bool) $row->charges_enabled)->toBeTrue()
        ->and((bool) $row->payouts_enabled)->toBeTrue();
});

it('regression (post row-lock): a genuine first-sight false->true still fires Ready once and a steady-state update does not refire', function (): void {
    loadPaymentModule('connected_accounts');
    $sync = app(ConnectedAccountSync::class);

    $ready = 0;
    app('events')->listen(ConnectedAccountReady::class, function () use (&$ready): void {
        $ready++;
    });

    $notReady = fn (): GatewayResponse => new GatewayResponse(
        gatewayReference: 'acct_reg',
        raw: ['id' => 'acct_reg', 'object' => 'account', 'type' => 'express', 'charges_enabled' => false, 'payouts_enabled' => false],
    );
    $enabled = fn (): GatewayResponse => new GatewayResponse(
        gatewayReference: 'acct_reg',
        raw: ['id' => 'acct_reg', 'object' => 'account', 'type' => 'express', 'charges_enabled' => true, 'payouts_enabled' => true],
    );

    // API path (syncFromResponse) through the now row-locked single-transaction
    // persist(): not yet enabled -> no Ready.
    $sync->syncFromResponse('stripe', $notReady());
    expect($ready)->toBe(0);

    // The genuine false->true flip fires Ready ONCE.
    $sync->syncFromResponse('stripe', $enabled());
    expect($ready)->toBe(1);

    // A steady-state converging write (still ready) must NOT refire.
    $sync->syncFromResponse('stripe', $enabled());
    expect($ready)->toBe(1);
});

it('hydrates but does NOT persist (and fires no event) when the module is off', function (): void {
    // Module flag off (default) — no table, no write, no event.
    $sync = app(ConnectedAccountSync::class);

    $fired = 0;
    app('events')->listen(ConnectedAccountCreated::class, function () use (&$fired): void {
        $fired++;
    });

    $row = $sync->syncFromResponse('stripe', new GatewayResponse(
        gatewayReference: 'acct_off',
        raw: ['id' => 'acct_off', 'object' => 'account', 'type' => 'express', 'charges_enabled' => true, 'payouts_enabled' => true],
    ));

    expect($row)->toBeInstanceOf(PaymentConnectedAccount::class)
        ->and($row->exists)->toBeFalse()
        ->and($row->gateway_reference)->toBe('acct_off')
        ->and($fired)->toBe(0);
});
