<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\AuthorizeCaptureFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Jobs\ExpireHeldPayments;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Tests\Support\ProgrammableDriver;
use Illuminate\Support\Carbon;

/*
 * v2.1 FIX-A — the `hold_for` flow param is LIVE. A book_pay_later hold created
 * WITHOUT ->expiresIn() derives expires_at from the flow's hold_for interval, so
 * the documented auto-void works CONFIG-ONLY. An explicit ->expiresIn() still
 * wins (builder precedence). Non-hold flows carry no hold_for → unaffected.
 */
beforeEach(function (): void {
    $this->driver = new ProgrammableDriver;

    config()->set('payments.gateways.prog', ['driver' => ProgrammableDriver::class]);
    config()->set('payments.flows.book_pay_later.gateway', 'prog');
    config()->set('payments.flows.book_pay_later.strategy', 'authorize_capture');
    config()->set('payments.flows.book_pay_later.params', [
        'capture' => 'manual',
        'hold_for' => '48h',
        'on_expiry' => 'void',
    ]);

    $driver = $this->driver;
    Payments::extend('prog', fn () => $driver);

    $this->app->make(GatewayManager::class)
        ->registerFlow(AuthorizeCaptureFlow::name(), AuthorizeCaptureFlow::class);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('derives expires_at from the flow hold_for when ->expiresIn() is not called', function (): void {
    Carbon::setTestNow('2026-07-11 12:00:00');

    Payments::flow('book_pay_later')
        ->hold(Money::of('100.00', 'USD'))
        ->idempotencyKey('hold-derived')
        ->execute();

    $row = Payment::query()->where('idempotency_key', 'hold-derived')->first();

    expect($row->status())->toBe(PaymentStatus::RequiresCapture)
        ->and($row->expiresAt())->not->toBeNull()
        // 48h out from the frozen now.
        ->and($row->expiresAt()->getTimestamp())
        ->toBe(Carbon::parse('2026-07-13 12:00:00')->getTimestamp());
});

it('is swept by ExpireHeldPayments once the hold_for window passes (config-only auto-void)', function (): void {
    Carbon::setTestNow('2026-07-11 12:00:00');

    $pending = Payments::flow('book_pay_later')
        ->hold(Money::of('100.00', 'USD'))
        ->idempotencyKey('hold-sweep')
        ->execute();

    $uuid = $pending->payment()->uuid();

    // Still inside the 48h window: the sweep leaves it held.
    Carbon::setTestNow('2026-07-13 11:00:00');
    $this->app->call([new ExpireHeldPayments, 'handle']);
    expect(Payment::query()->where('uuid', $uuid)->first()->status())
        ->toBe(PaymentStatus::RequiresCapture);

    // Past the 48h window: the sweep voids it.
    Carbon::setTestNow('2026-07-13 13:00:00');
    $this->app->call([new ExpireHeldPayments, 'handle']);
    expect(Payment::query()->where('uuid', $uuid)->first()->status())
        ->toBe(PaymentStatus::Canceled);
});

it('lets an explicit ->expiresIn() override the flow hold_for (builder wins)', function (): void {
    Carbon::setTestNow('2026-07-11 12:00:00');

    Payments::flow('book_pay_later')
        ->hold(Money::of('100.00', 'USD'))
        ->expiresIn(hours: 1)
        ->idempotencyKey('hold-override')
        ->execute();

    $row = Payment::query()->where('idempotency_key', 'hold-override')->first();

    // 1h (builder) wins over the 48h config hold_for.
    expect($row->expiresAt()->getTimestamp())
        ->toBe(Carbon::parse('2026-07-11 13:00:00')->getTimestamp());
});

it('does not stamp expires_at on a flow that declares no hold_for (pay_now)', function (): void {
    Carbon::setTestNow('2026-07-11 12:00:00');

    config()->set('payments.flows.pay_now.gateway', 'prog');

    Payments::flow('pay_now')
        ->charge(Money::of('20.00', 'USD'))
        ->idempotencyKey('paynow-no-hold')
        ->execute();

    $row = Payment::query()->where('idempotency_key', 'paynow-no-hold')->first();

    expect($row->expiresAt())->toBeNull();
});
