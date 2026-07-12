<?php

declare(strict_types=1);

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\PaymentProcessing;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Gateways\Tamara\TamaraConfig;
use Gulf\Payments\Gateways\Tamara\TamaraErrorMapper;
use Gulf\Payments\Gateways\Tamara\TamaraGateway;
use Gulf\Payments\Gateways\Tamara\TamaraStatusMapper;
use Gulf\Payments\Gateways\Tamara\TamaraWebhookParser;
use Gulf\Payments\Listeners\AuthorizeApprovedOrder;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Testing\FakeGatewayDriver;
use Illuminate\Support\Facades\Http;

/**
 * THE SEAM REACTOR (design §3.2) — the generic, config-gated, post-commit QUEUED
 * listener that fires the merchant-authorise command in reaction to the order_approved
 * webhook. It is a PURE outbound reactor: it writes NOTHING to the ledger (the sole-
 * writer webhook owns Processing → RequiresCapture), it re-checks the FRESH row status
 * + an instanceof gate, and it treats a decline as benign-final but re-throws a
 * transport failure for the queue to retry.
 */
const TM_SEAM_REF = 'ord_seam-0000-4000-8000-000000000001';

/** A real, network-free TamaraGateway (a GatewayDriver AND SupportsOrderAuthorization). */
function tamaraSeamDriver(): TamaraGateway
{
    $config = TamaraConfig::fromArray([
        'api_token' => 'tamara_api_seam',
        'notification_token' => 'notif_seam',
        'base_url' => 'https://api-sandbox.tamara.co',
    ]);
    $status = new TamaraStatusMapper;

    return new TamaraGateway($config, $status, new TamaraErrorMapper, new TamaraWebhookParser($config, $status));
}

/** A persisted tamara ledger row the reactor re-reads via findByReference(). */
function tamaraSeamRow(PaymentStatus $status, string $ref = TM_SEAM_REF): Payment
{
    return Payment::factory()->create([
        'flow' => 'hosted_checkout',
        'gateway' => 'tamara',
        'strategy' => 'hosted_checkout',
        'gateway_reference' => $ref,
        'status' => $status,
        'currency' => 'SAR',
        'amount_authorized' => 30000,
        'amount_captured' => 0,
        'amount_refunded' => 0,
    ]);
}

function tamaraReactor(): AuthorizeApprovedOrder
{
    return app(AuthorizeApprovedOrder::class);
}

// --- shouldQueue: the dispatch-time per-gateway auto_authorise gate -----------------

it('does NOT enqueue for a gateway without the auto_authorise flag', function (string $gateway): void {
    $event = new PaymentProcessing(Payment::factory()->make(['gateway' => $gateway]));

    expect(tamaraReactor()->shouldQueue($event))->toBeFalse();
})->with(['stripe', 'paymob', 'myfatoorah', 'tabby']);

it('enqueues for a tamara gateway with auto_authorise = true', function (): void {
    config()->set('payments.gateways.tamara', ['auto_authorise' => true]);

    $event = new PaymentProcessing(Payment::factory()->make(['gateway' => 'tamara']));

    expect(tamaraReactor()->shouldQueue($event))->toBeTrue();
});

it('does NOT enqueue for a tamara gateway with auto_authorise = false', function (): void {
    config()->set('payments.gateways.tamara', ['auto_authorise' => false]);

    $event = new PaymentProcessing(Payment::factory()->make(['gateway' => 'tamara']));

    expect(tamaraReactor()->shouldQueue($event))->toBeFalse();
});

it('resolves auto_authorise via the shipped resolver → shouldQueue, honoring env() bool coercion', function (mixed $envReturns, bool $expected): void {
    // THE MAKE-OR-BREAK REGRESSION (judge T1 / v2.5.0) + its near-miss. This threads the
    // ACTUAL env() RETURN VALUE through the SHIPPED config resolver (TamaraConfig::
    // resolveAutoAuthorise — the exact call config/payments.php makes, so no drift) into
    // the reactor gate. Laravel env() coerces the .env literals "true"/"false" to a PHP
    // bool; a blank key → ''; absent → null. BOTH silent-inversion classes must be caught:
    // a blank/absent env MUST fire (the original blocker), and an explicit env-false MUST
    // NOT (the config-template fix's own near-miss — (string) false === '').
    config()->set('payments.gateways.tamara', [
        'auto_authorise' => TamaraConfig::resolveAutoAuthorise($envReturns),
    ]);

    $event = new PaymentProcessing(Payment::factory()->make(['gateway' => 'tamara']));

    expect(tamaraReactor()->shouldQueue($event))->toBe($expected);
})->with([
    'env "true" → bool true' => [true, true],
    'env "false" → bool false' => [false, false],
    'installer/blank → ""' => ['', true],
    'absent → null' => [null, true],
    'env "0"' => ['0', false],
    'env "no"' => ['no', false],
    'env "off"' => ['off', false],
    'env "1"' => ['1', true],
]);

it('coerces a raw auto_authorise value with filter_var, never a (bool) cast', function (mixed $value, bool $expected): void {
    // The gate must read the STRING "false"/"0" as FALSE (a naive (bool) cast reads any
    // non-empty string as true) and a truthy string/int as TRUE.
    config()->set('payments.gateways.tamara', ['auto_authorise' => $value]);

    $event = new PaymentProcessing(Payment::factory()->make(['gateway' => 'tamara']));

    expect(tamaraReactor()->shouldQueue($event))->toBe($expected);
})->with([
    'string true' => ['true', true],
    'string 1' => ['1', true],
    'int 1' => [1, true],
    'string false' => ['false', false],
    'string 0' => ['0', false],
    'int 0' => [0, false],
]);

// --- handle: the fresh-status + instanceof gates, and the no-write property ---------

it('fires authorizeOrder() and writes NOTHING to the ledger when every gate passes', function (): void {
    config()->set('payments.gateways.tamara', ['driver' => TamaraGateway::class, 'auto_authorise' => true]);
    $this->app->make(GatewayManager::class)->extend('tamara', fn () => tamaraSeamDriver());

    Http::fake(['*/orders/*/authorise' => Http::response(['order_id' => TM_SEAM_REF, 'status' => 'authorised'], 200)]);

    $row = tamaraSeamRow(PaymentStatus::Processing);

    tamaraReactor()->handle(new PaymentProcessing($row));

    // The reactor issued the pure outbound authorise command...
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/orders/'.TM_SEAM_REF.'/authorise')
        && $request->method() === 'POST');

    // ...and wrote NOTHING: the row is UNCHANGED (the webhook is the sole applier).
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Processing)
        ->and($row->amountCaptured()->minorUnits())->toBe(0);
});

it('no-ops when the FRESH row is no longer Processing (order_authorised already landed)', function (): void {
    config()->set('payments.gateways.tamara', ['driver' => TamaraGateway::class, 'auto_authorise' => true]);
    $this->app->make(GatewayManager::class)->extend('tamara', fn () => tamaraSeamDriver());

    Http::fake(['*/orders/*/authorise' => Http::response([], 200)]);

    // The committed row already advanced to RequiresCapture; a stale Processing snapshot
    // must NOT re-authorise.
    $row = tamaraSeamRow(PaymentStatus::RequiresCapture);

    tamaraReactor()->handle(new PaymentProcessing($row));

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/authorise'));
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture);
});

it('no-ops when the resolved driver is NOT a SupportsOrderAuthorization', function (): void {
    // A gateway carrying the flag but whose driver does not implement the side-interface
    // (misconfiguration) simply no-ops — the instanceof is the real gate.
    config()->set('payments.gateways.tamara', ['driver' => TamaraGateway::class, 'auto_authorise' => true]);
    $this->app->make(GatewayManager::class)->extend('tamara', fn () => new FakeGatewayDriver);

    Http::fake();

    $row = tamaraSeamRow(PaymentStatus::Processing);

    tamaraReactor()->handle(new PaymentProcessing($row));

    Http::assertNothingSent();
    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Processing);
});

it('CATCHES a PaymentDeclinedException (already-authorised) benignly — no rethrow, no write', function (): void {
    config()->set('payments.gateways.tamara', ['driver' => TamaraGateway::class, 'auto_authorise' => true]);
    $this->app->make(GatewayManager::class)->extend('tamara', fn () => tamaraSeamDriver());

    // A 409 on authorise → the ErrorMapper's non-retryable order_not_authorisable decline.
    Http::fake(['*/orders/*/authorise' => Http::response(['message' => 'order already authorised'], 409)]);

    $row = tamaraSeamRow(PaymentStatus::Processing);

    // Must NOT throw — the reactor reports the decline and moves on.
    tamaraReactor()->handle(new PaymentProcessing($row));

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Processing);
});

it('RE-THROWS a GatewayUnavailableException (transport / 5xx) for the queue to retry', function (): void {
    config()->set('payments.gateways.tamara', ['driver' => TamaraGateway::class, 'auto_authorise' => true]);
    $this->app->make(GatewayManager::class)->extend('tamara', fn () => tamaraSeamDriver());

    // A 500 on authorise → SendsHttpRequests maps it to a retryable GatewayUnavailableException.
    Http::fake(['*/orders/*/authorise' => Http::response(['message' => 'boom'], 500)]);

    $row = tamaraSeamRow(PaymentStatus::Processing);

    expect(fn () => tamaraReactor()->handle(new PaymentProcessing($row)))
        ->toThrow(GatewayUnavailableException::class);
});
