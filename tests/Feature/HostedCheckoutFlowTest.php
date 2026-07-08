<?php

declare(strict_types=1);

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Enums\ActionType;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\FlowResultType;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\HostedCheckoutFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\State\PaymentTransitioner;
use Gulf\Payments\Tests\Support\ProgrammableDriver;
use Illuminate\Support\Carbon;

/**
 * hosted_checkout → HostedCheckoutFlow (strategy 'hosted_checkout'). initiate()
 * wires createCheckoutSession → a browser Redirect (row stays Created); advance()
 * maps checkout.session.completed → Processing, payment_intent.succeeded →
 * Succeeded, and checkout.session.expired → Expired. Zero new PaymentStatus cases.
 */
beforeEach(function (): void {
    $this->driver = new ProgrammableDriver;

    config()->set('payments.gateways.prog', ['driver' => ProgrammableDriver::class]);
    config()->set('payments.flows.pay_link', [
        'gateway' => 'prog',
        'strategy' => 'hosted_checkout',
        'params' => ['mode' => 'payment'],
    ]);

    $driver = $this->driver;
    Payments::extend('prog', fn () => $driver);

    $this->app->make(GatewayManager::class)
        ->registerFlow(HostedCheckoutFlow::name(), HostedCheckoutFlow::class);
});

it('initiates a hosted checkout as a browser Redirect and stays Created', function (): void {
    $this->driver->program('createCheckoutSession', new GatewayResponse(
        gatewayReference: 'cs_1',
        status: PaymentStatus::Processing,
        action: new RedirectAction(url: 'https://gateway.test/checkout/cs_1'),
        raw: ['prog' => true],
    ));

    $pending = Payments::flow('pay_link')
        ->charge(Money::of('40.00', 'USD'))
        ->idempotencyKey('hc-1')
        ->execute();

    expect($pending->requiresAction())->toBeTrue()
        ->and($pending->redirectUrl())->toBe('https://gateway.test/checkout/cs_1')
        ->and($pending->action()?->type)->toBe(ActionType::Redirect)
        ->and($pending->result()->type)->toBe(FlowResultType::Redirect)
        // The row stays Created while the redirect is pending — the only state from
        // which Processing / Succeeded / Expired are all legal transitions.
        ->and($pending->status())->toBe(PaymentStatus::Created);

    $row = Payment::query()->where('idempotency_key', 'hc-1')->first();
    expect($row->status())->toBe(PaymentStatus::Created)
        ->and($row->gatewayReference())->toBe('cs_1');
});

it('advances checkout.session.completed → Processing then payment_intent.succeeded → Succeeded', function (): void {
    $pending = Payments::flow('pay_link')
        ->charge(Money::of('40.00', 'USD'))
        ->idempotencyKey('hc-2')
        ->execute();

    $row = Payment::query()->where('idempotency_key', 'hc-2')->first();
    $flow = new HostedCheckoutFlow;
    $transitioner = $this->app->make(PaymentTransitioner::class);

    // checkout.session.completed → Processing (money not yet moved).
    $completed = new NormalizedEvent(
        eventId: 'evt_completed',
        type: 'checkout.session.completed',
        gatewayReference: $row->gatewayReference() ?? 'cs_prog',
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now(),
    );
    $transitioner->applyEventResult($row, $flow->advance($row, $completed, $this->driver), $completed);

    expect($row->fresh()->status())->toBe(PaymentStatus::Processing);

    // payment_intent.succeeded → Succeeded (the money-moved truth).
    $succeeded = new NormalizedEvent(
        eventId: 'evt_succeeded',
        type: 'payment_intent.succeeded',
        gatewayReference: $row->gatewayReference() ?? 'cs_prog',
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now()->addMinute(),
        amountCaptured: Money::of('40.00', 'USD'),
    );
    $transitioner->applyEventResult($row, $flow->advance($row, $succeeded, $this->driver), $succeeded);

    expect($row->fresh()->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->fresh()->amountCaptured()->minorUnits())->toBe(4000);
});

it('advances checkout.session.expired → Expired', function (): void {
    $pending = Payments::flow('pay_link')
        ->charge(Money::of('40.00', 'USD'))
        ->idempotencyKey('hc-3')
        ->execute();

    $row = Payment::query()->where('idempotency_key', 'hc-3')->first();
    $flow = new HostedCheckoutFlow;

    $expired = new NormalizedEvent(
        eventId: 'evt_expired',
        type: 'checkout.session.expired',
        gatewayReference: $row->gatewayReference() ?? 'cs_prog',
        status: PaymentStatus::Expired,
        occurredAt: Carbon::now(),
    );

    $applied = $this->app->make(PaymentTransitioner::class)
        ->applyEventResult($row, $flow->advance($row, $expired, $this->driver), $expired);

    expect($applied)->toBeTrue()
        ->and($row->fresh()->status())->toBe(PaymentStatus::Expired);
});

it('declares its required capability and param schema', function (): void {
    $flow = new HostedCheckoutFlow;

    expect($flow->requiredCapabilities())->toContain(Capability::HostedCheckout)
        ->and($flow->describeParams()->keys())->toContain('mode', 'success_url', 'cancel_url');
});
