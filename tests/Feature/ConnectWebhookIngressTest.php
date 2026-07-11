<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\ConnectedAccountReady;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentConnectedAccount;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Tests\Support\ConnectManagementDriver;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Gulf\Payments\Tests\Support\WebhookDriver;
use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;

/**
 * v2.0.0 Wave 3 — the /connect ingress through the REAL WebhookController
 * pipeline (SPEC §5.4). account.* routes payout-class-style to
 * ConnectedAccountSync (claim-first, never the transitioner), the stored event_id
 * is acct-prefixed (zero core migration), and the connect route registers only
 * when the SEPARATE connect secret is non-empty.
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

function connectAccountEvent(string $eventId, string $account, bool $charges = true, bool $payouts = true): NormalizedEvent
{
    return new NormalizedEvent(
        eventId: $eventId,
        type: 'account.updated',
        gatewayReference: $account,
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => [
            'id' => $account,
            'object' => 'account',
            'type' => 'express',
            'charges_enabled' => $charges,
            'payouts_enabled' => $payouts,
            'details_submitted' => true,
        ]]],
        connectedAccountId: $account,
    );
}

it('ingests account.updated via /connect — 200, upserts the mirror, NEVER touches the transitioner', function (): void {
    loadPaymentModule('connected_accounts');

    $ready = 0;
    $this->app->make('events')->listen(ConnectedAccountReady::class, function () use (&$ready): void {
        $ready++;
    });

    $this->driver->nextConnect(connectAccountEvent('evt_c1', 'acct_ingress', true, true));

    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_c1'])->assertStatus(200);

    $row = PaymentConnectedAccount::query()->where('gateway_reference', 'acct_ingress')->first();

    expect($row)->not->toBeNull()
        ->and((bool) $row->charges_enabled)->toBeTrue()
        ->and($ready)->toBe(1)
        // No payments row was ever matched/advanced — this event never reaches the
        // transitioner (it 200s, not 202-unmatched, because it took the connect side branch).
        ->and(Payment::query()->count())->toBe(0);
});

it('stores the acct-prefixed event_id (zero core migration; the (gateway,event_id) unique still holds)', function (): void {
    loadPaymentModule('connected_accounts');

    $this->driver->nextConnect(connectAccountEvent('evt_prefixed', 'acct_pref'));
    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_prefixed'])->assertStatus(200);

    expect(WebhookEvent::query()->where('event_id', 'acct_pref:evt_prefixed')->exists())->toBeTrue()
        ->and(WebhookEvent::query()->where('event_id', 'evt_prefixed')->exists())->toBeFalse();
});

it('the SAME evt_ id under two different accounts does NOT collide — both stored + processed; a same-account redelivery dedupes', function (): void {
    loadPaymentModule('connected_accounts');

    // acct A, evt_shared
    $this->driver->nextConnect(connectAccountEvent('evt_shared', 'acct_A'));
    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_shared'])->assertStatus(200);

    // acct B, SAME evt_shared — must NOT be treated as a duplicate.
    $this->driver->nextConnect(connectAccountEvent('evt_shared', 'acct_B'));
    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_shared'])->assertStatus(200);

    // Both accounts persisted; both distinct acct-prefixed dedupe rows exist; the
    // bare id is NEVER stored (so a platform 'evt_shared' would not collide either).
    expect(PaymentConnectedAccount::query()->whereIn('gateway_reference', ['acct_A', 'acct_B'])->count())->toBe(2)
        ->and(WebhookEvent::query()->where('event_id', 'acct_A:evt_shared')->exists())->toBeTrue()
        ->and(WebhookEvent::query()->where('event_id', 'acct_B:evt_shared')->exists())->toBeTrue()
        ->and(WebhookEvent::query()->where('event_id', 'evt_shared')->exists())->toBeFalse();

    // A same-account redelivery of evt_shared under acct_A dedupes on the unique.
    $this->driver->nextConnect(connectAccountEvent('evt_shared', 'acct_A'));
    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_shared'])->assertStatus(200);

    expect(WebhookEvent::query()->where('event_id', 'acct_A:evt_shared')->count())->toBe(1);
});

it('routes account.application.deauthorized via /connect to the deauthorize path (stamps deauthorized_at)', function (): void {
    loadPaymentModule('connected_accounts');

    // Seed a live row.
    $this->driver->nextConnect(connectAccountEvent('evt_seed', 'acct_deauth_wh'));
    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_seed'])->assertStatus(200);

    $deauth = new NormalizedEvent(
        eventId: 'evt_deauth_wh',
        type: 'account.application.deauthorized',
        gatewayReference: 'acct_deauth_wh',
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now(),
        raw: ['account' => 'acct_deauth_wh', 'data' => ['object' => ['id' => 'ca_1', 'object' => 'application']]],
        connectedAccountId: 'acct_deauth_wh',
    );

    $this->driver->nextConnect($deauth);
    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_deauth_wh'])->assertStatus(200);

    $row = PaymentConnectedAccount::query()->where('gateway_reference', 'acct_deauth_wh')->first();
    expect($row->deauthorized_at)->not->toBeNull();
});

it('400s a bad connect signature and leaves state untouched', function (): void {
    loadPaymentModule('connected_accounts');

    $this->driver->failConnectSignature();

    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_bad'])->assertStatus(400);

    expect(PaymentConnectedAccount::query()->count())->toBe(0)
        ->and(WebhookEvent::query()->count())->toBe(0);
});

it('200-ignores a connect payload the driver does not recognize (parseConnectWebhook null)', function (): void {
    loadPaymentModule('connected_accounts');

    // No nextConnect queued → the driver returns null.
    $this->postJson('payments/webhook/connectery/connect', ['id' => 'evt_none'])->assertStatus(200);

    expect(PaymentConnectedAccount::query()->count())->toBe(0);
});

it('404s the connect route for a gateway whose driver does not implement SupportsConnectedAccounts', function (): void {
    // The default flow gateway is still stripe here; register a plain driver.
    config()->set('payments.gateways.plainery', ['driver' => WebhookDriver::class]);
    $plain = new WebhookDriver;
    Payments::extend('plainery', fn () => $plain);

    $this->postJson('payments/webhook/plainery/connect', ['id' => 'evt_x'])->assertStatus(404);
});
