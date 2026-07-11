<?php

declare(strict_types=1);

use Gulf\Payments\Contracts\PaymentRepository;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\AuthorizeCaptureFlow;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Http\Controllers\PaymentStatusController;
use Gulf\Payments\Jobs\ReconcilePendingPayments;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Support\Redactor;
use Gulf\Payments\Support\SchemaFeatures;
use Gulf\Payments\Testing\FakeGatewayDriver;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * v2.0.0 Wave 4.1 (Fable Ruling A) — a DIRECT-charge FOLLOW-UP op (capture / void /
 * legacy refund / retrieve-via-reconcile / retrieve-via-status-poll) replays the
 * Stripe-Account header from the persisted connected_account_id, via the ONE-SHOT
 * Contracts\SupportsConnectedAccountScoping scope the manager arms before the op.
 * A no-connect op afterwards sends NO header (one-shot clearing), and an exception
 * during a scoped op still clears the scope (finally). Network-free via the Fake,
 * which records the scope each follow-up op consumed (FakeGatewayDriver::$lastScopedAccount).
 */
beforeEach(function (): void {
    $this->fake = new FakeGatewayDriver;

    config()->set('payments.gateways.faker', ['driver' => FakeGatewayDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'faker');
    config()->set('payments.flows.book_pay_later.gateway', 'faker');

    $fake = $this->fake;
    Payments::extend('faker', fn () => $fake);

    app(GatewayManager::class)
        ->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class)
        ->registerFlow(AuthorizeCaptureFlow::name(), AuthorizeCaptureFlow::class);

    loadPaymentModule('connected_accounts');
});

/**
 * A DIRECT-charge HOLD → RequiresCapture row carrying the persisted
 * connected_account_id (the pi_ lives ON the connected account).
 */
function directHold(string $key = 'hold'): Payment
{
    $pending = Payments::flow('book_pay_later')
        ->hold(Money::of('100.00', 'USD'))
        ->directTo('acct_seller', Money::of('10.00', 'USD'))
        ->idempotencyKey($key)
        ->execute();

    return Payment::query()->where('uuid', $pending->payment()->uuid())->firstOrFail();
}

it('capture on a DIRECT hold replays the Stripe-Account header from the persisted column', function (): void {
    $hold = directHold('cap-hold');
    expect($hold->connected_account_id)->toBe('acct_seller');

    Payments::capture($hold->uuid());

    // The driver's one-shot scope was armed from connected_account_id, so the
    // capture replayed the header; the scope is then cleared (one-shot).
    expect($this->fake->lastScopedAccount)->toBe('acct_seller')
        ->and($this->fake->pendingConnectedAccount)->toBeNull();
});

it('void on a DIRECT hold replays the Stripe-Account header from the persisted column', function (): void {
    $hold = directHold('void-hold');

    Payments::void($hold->uuid());

    expect($this->fake->lastScopedAccount)->toBe('acct_seller')
        ->and($this->fake->pendingConnectedAccount)->toBeNull();
});

it('the legacy refund() primitive on a DIRECT charge replays the header', function (): void {
    $pending = Payments::flow('pay_now')
        ->charge(Money::of('100.00', 'USD'))
        ->directTo('acct_seller', Money::of('10.00', 'USD'))
        ->idempotencyKey('refund-direct')
        ->execute();

    Payments::refund($pending->payment()->uuid());

    expect($this->fake->lastScopedAccount)->toBe('acct_seller');
});

it('a NO-CONNECT op immediately AFTER a direct op sends NO header (one-shot clearing)', function (): void {
    $direct = directHold('one-shot-direct');

    // A plain (no-connect) hold on the same singleton driver.
    $plainPending = Payments::flow('book_pay_later')
        ->hold(Money::of('50.00', 'USD'))
        ->idempotencyKey('one-shot-plain')
        ->execute();
    $plain = Payment::query()->where('uuid', $plainPending->payment()->uuid())->firstOrFail();
    expect($plain->connected_account_id)->toBeNull();

    Payments::capture($direct->uuid());
    expect($this->fake->lastScopedAccount)->toBe('acct_seller');

    // The very next op re-arms UNCONDITIONALLY with the plain row's null scope, so
    // the driver observes null — no header leaks from the prior direct op.
    Payments::capture($plain->uuid());
    expect($this->fake->lastScopedAccount)->toBeNull();
});

it('an exception during a scoped op still clears the scope (finally)', function (): void {
    $hold = directHold('exc-hold');

    $this->fake->program('capture', function (): never {
        throw new PaymentDeclinedException('card_declined', declineCode: 'card_declined');
    });

    expect(fn () => Payments::capture($hold->uuid()))->toThrow(PaymentDeclinedException::class);

    // The one-shot scope was consumed (recorded) AND cleared despite the throw.
    expect($this->fake->lastScopedAccount)->toBe('acct_seller')
        ->and($this->fake->pendingConnectedAccount)->toBeNull();
});

it('reconcile (ReconcilePendingPayments) on a DIRECT row is scoped', function (): void {
    config()->set('payments.idempotency.reuse_window', 0);

    // A stuck DIRECT-charge row persisted on the PLATFORM ledger with the acct.
    Payment::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'flow' => 'pay_now',
        'gateway' => 'faker',
        'strategy' => 'payment_intent',
        'status' => PaymentStatus::Processing,
        'currency' => 'USD',
        'amount_authorized' => 0,
        'amount_captured' => 0,
        'amount_refunded' => 0,
        'gateway_reference' => 'pi_direct_reconcile',
        'connected_account_id' => 'acct_seller',
    ]);

    $this->app->call([new ReconcilePendingPayments, 'handle']);

    // The reconcile poll armed the scope from the row's connected_account_id before
    // calling retrieve().
    expect($this->fake->lastScopedAccount)->toBe('acct_seller');
});

it('status-poll (PaymentStatusController) on a DIRECT row is scoped', function (): void {
    $record = Payment::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'flow' => 'pay_now',
        'gateway' => 'faker',
        'strategy' => 'payment_intent',
        'status' => PaymentStatus::RequiresAction,
        'currency' => 'USD',
        'amount_authorized' => 0,
        'amount_captured' => 0,
        'amount_refunded' => 0,
        'gateway_reference' => 'pi_direct_status',
        'connected_account_id' => 'acct_seller',
    ]);

    // Invoke the controller directly (network-free) — it calls retrieve() only when
    // the row is RequiresAction, so the scope must be armed from connected_account_id.
    (new PaymentStatusController)(
        Request::create('/payments/status/'.$record->uuid()),
        $record->uuid(),
        app(PaymentRepository::class),
        app(GatewayManager::class),
        app(Redactor::class),
        app(SchemaFeatures::class),
    );

    expect($this->fake->lastScopedAccount)->toBe('acct_seller');
});
