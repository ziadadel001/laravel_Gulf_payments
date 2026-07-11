<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\CustomerCreated;
use Gulf\Payments\Events\CustomerDeleted;
use Gulf\Payments\Events\CustomerUpdated;
use Gulf\Payments\Events\PaymentMethodAttached;
use Gulf\Payments\Events\PaymentMethodDetached;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentCustomer;
use Gulf\Payments\Models\PaymentMethod;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Support\SchemaFeatures;
use Gulf\Payments\Tests\Support\CustomerManagementDriver;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * The customer.* / payment_method.* webhook SIDE BRANCH (payout-class precedent):
 * claim (gateway, event_id) FIRST, route to CustomerSync/VaultSync, NEVER
 * findByReference a payments row, NEVER touch the transitioner, ACK 200. A
 * redelivery no-ops on the dedupe slot (no double write).
 */
beforeEach(function (): void {
    $this->driver = new CustomerManagementDriver;

    config()->set('payments.gateways.custmgmt', ['driver' => CustomerManagementDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'custmgmt');

    $driver = $this->driver;
    Payments::extend('custmgmt', fn () => $driver);

    loadPaymentModule('vault'); // pulls the 'customers' dependency too.

    Route::post('payments/webhook/{gateway}', WebhookController::class)
        ->middleware('api')
        ->name('payments.webhook');
});

/**
 * @param  array<string, mixed>  $object
 */
function customerEvent(string $eventId, string $type, string $reference, array $object): NormalizedEvent
{
    return new NormalizedEvent(
        eventId: $eventId,
        type: $type,
        gatewayReference: $reference,
        status: PaymentStatus::Processing,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => $object + ['id' => $reference]]],
    );
}

it('customer.created writes a payment_customers row via CustomerSync + fires CustomerCreated, returns 200', function (): void {
    $fired = null;
    $this->app->make('events')->listen(CustomerCreated::class, function ($e) use (&$fired): void {
        $fired = $e->customer;
    });

    $this->driver->next(customerEvent('evt_c_1', 'customer.created', 'cus_wh_1', [
        'object' => 'customer', 'email' => 'wh@example.test', 'name' => 'Webhook',
        'invoice_settings' => ['default_payment_method' => 'pm_def'],
    ]));

    $this->postJson('payments/webhook/custmgmt', ['id' => 'evt_c_1'])->assertStatus(200);

    $row = PaymentCustomer::query()->where('gateway_reference', 'cus_wh_1')->first();

    expect($row)->not->toBeNull()
        ->and($row->email)->toBe('wh@example.test')
        ->and($row->name)->toBe('Webhook')
        ->and($row->default_payment_method)->toBe('pm_def')
        ->and($fired)->not->toBeNull()
        ->and($fired->is($row))->toBeTrue();
});

it('customer.updated converges onto an existing row (CustomerUpdated), customer.deleted soft-deletes it (CustomerDeleted)', function (): void {
    $this->driver->next(customerEvent('evt_c_2a', 'customer.created', 'cus_wh_2', ['object' => 'customer', 'email' => 'a@example.test']));
    $this->postJson('payments/webhook/custmgmt', ['id' => 'evt_c_2a'])->assertStatus(200);

    $updated = null;
    $this->app->make('events')->listen(CustomerUpdated::class, function ($e) use (&$updated): void {
        $updated = $e->customer;
    });

    $this->driver->next(customerEvent('evt_c_2b', 'customer.updated', 'cus_wh_2', ['object' => 'customer', 'email' => 'b@example.test', 'name' => 'Renamed']));
    $this->postJson('payments/webhook/custmgmt', ['id' => 'evt_c_2b'])->assertStatus(200);

    expect(PaymentCustomer::query()->where('gateway_reference', 'cus_wh_2')->count())->toBe(1);
    $row = PaymentCustomer::query()->where('gateway_reference', 'cus_wh_2')->first();
    expect($row->email)->toBe('b@example.test')->and($row->name)->toBe('Renamed')
        ->and($updated)->not->toBeNull();

    $deleted = null;
    $this->app->make('events')->listen(CustomerDeleted::class, function ($e) use (&$deleted): void {
        $deleted = $e->customer;
    });

    $this->driver->next(customerEvent('evt_c_2c', 'customer.deleted', 'cus_wh_2', ['object' => 'customer']));
    $this->postJson('payments/webhook/custmgmt', ['id' => 'evt_c_2c'])->assertStatus(200);

    expect(PaymentCustomer::query()->where('gateway_reference', 'cus_wh_2')->exists())->toBeFalse()
        ->and(PaymentCustomer::withTrashed()->where('gateway_reference', 'cus_wh_2')->first()->trashed())->toBeTrue()
        ->and($deleted)->not->toBeNull();
});

it('payment_method.attached writes a vault row with card columns; payment_method.detached removes it', function (): void {
    // The owning customer first, so the vault row resolves its payment_customer_id.
    $this->driver->next(customerEvent('evt_pm_0', 'customer.created', 'cus_pm', ['object' => 'customer', 'email' => 'pm@example.test']));
    $this->postJson('payments/webhook/custmgmt', ['id' => 'evt_pm_0'])->assertStatus(200);

    $attached = null;
    $this->app->make('events')->listen(PaymentMethodAttached::class, function ($e) use (&$attached): void {
        $attached = $e->paymentMethod;
    });

    $this->driver->next(customerEvent('evt_pm_1', 'payment_method.attached', 'pm_wh_1', [
        'object' => 'payment_method', 'type' => 'card', 'customer' => 'cus_pm',
        'card' => ['brand' => 'amex', 'last4' => '0005', 'exp_month' => 3, 'exp_year' => 2031, 'fingerprint' => 'fp_wh'],
    ]));
    $this->postJson('payments/webhook/custmgmt', ['id' => 'evt_pm_1'])->assertStatus(200);

    $row = PaymentMethod::query()->where('gateway_reference', 'pm_wh_1')->first();
    $customer = PaymentCustomer::query()->where('gateway_reference', 'cus_pm')->first();

    expect($row)->not->toBeNull()
        ->and($row->brand)->toBe('amex')
        ->and($row->last4)->toBe('0005')
        ->and($row->exp_month)->toBe(3)
        ->and($row->payment_customer_id)->toBe($customer->getKey())
        ->and($attached)->not->toBeNull();

    $detached = null;
    $this->app->make('events')->listen(PaymentMethodDetached::class, function ($e) use (&$detached): void {
        $detached = $e->paymentMethod;
    });

    $this->driver->next(customerEvent('evt_pm_2', 'payment_method.detached', 'pm_wh_1', ['object' => 'payment_method', 'type' => 'card']));
    $this->postJson('payments/webhook/custmgmt', ['id' => 'evt_pm_2'])->assertStatus(200);

    expect(PaymentMethod::query()->where('gateway_reference', 'pm_wh_1')->exists())->toBeFalse()
        ->and($detached)->not->toBeNull();
});

it('claims the dedupe slot first — a redelivered customer.created never double-writes', function (): void {
    $event = fn () => customerEvent('evt_c_dup', 'customer.created', 'cus_dup', ['object' => 'customer', 'email' => 'dup@example.test']);

    $this->driver->next($event());
    $this->postJson('payments/webhook/custmgmt', ['id' => 'evt_c_dup'])->assertStatus(200);

    $this->driver->next($event());
    $this->postJson('payments/webhook/custmgmt', ['id' => 'evt_c_dup'])->assertStatus(200);

    expect(PaymentCustomer::query()->where('gateway_reference', 'cus_dup')->count())->toBe(1)
        ->and(WebhookEvent::query()->where('event_id', 'evt_c_dup')->count())->toBe(1);
});

it('never findByReference / advances a payments row: a customer.* event whose id collides with a payment reference leaves that payment untouched', function (): void {
    // A payments row keyed on a value that also names the customer event's id.
    $payment = Payment::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'flow' => 'pay_now',
        'gateway' => 'custmgmt',
        'strategy' => 'payment_intent',
        'status' => PaymentStatus::Succeeded,
        'currency' => 'USD',
        'gateway_reference' => 'cus_collision',
        'amount_authorized' => 0,
        'amount_captured' => 4000,
        'amount_refunded' => 0,
    ]);

    $this->driver->next(customerEvent('evt_collide', 'customer.updated', 'cus_collision', ['object' => 'customer', 'email' => 'collide@example.test']));
    $this->postJson('payments/webhook/custmgmt', ['id' => 'evt_collide'])->assertStatus(200);

    // The payments row is byte-untouched (the side branch never findByReference'd it).
    $fresh = $payment->fresh();
    expect($fresh->status())->toBe(PaymentStatus::Succeeded)
        ->and($fresh->amountCaptured()->minorUnits())->toBe(4000)
        ->and($fresh->lastEventAt())->toBeNull();

    // The customer row WAS written by the side branch (CustomerSync only).
    expect(PaymentCustomer::query()->where('gateway_reference', 'cus_collision')->exists())->toBeTrue();
});

it('side-branch webhooks no-op (still 200) when the customers module is off', function (): void {
    config()->set('payments.schema.customers', false);
    app(SchemaFeatures::class)->flush();

    $this->driver->next(customerEvent('evt_off', 'customer.created', 'cus_off', ['object' => 'customer', 'email' => 'off@example.test']));

    $this->postJson('payments/webhook/custmgmt', ['id' => 'evt_off'])->assertStatus(200);

    // The table still exists (loadPaymentModule created it) but the module gate is
    // off, so CustomerSync writes nothing.
    expect(PaymentCustomer::query()->where('gateway_reference', 'cus_off')->exists())->toBeFalse();
});
