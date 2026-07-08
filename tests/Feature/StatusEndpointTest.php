<?php

declare(strict_types=1);

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentStatusTransition;
use Gulf\Payments\Testing\FakeGatewayDriver;
use Gulf\Payments\Tests\Support\FakeAuthenticatable;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Illuminate\Support\Facades\Route;

/*
 * WAVE3_BRIEF item C: the AUTH-GATED, default-OFF status endpoint. routes/status.php
 * is never loaded by the shared provider this wave (see integratorNotes) — each
 * test requires it directly, exactly as the real integrator's conditional
 * `loadRoutesFrom()` will, so these tests exercise the real file byte-for-byte.
 */

function requireStatusRoutes(): void
{
    require dirname(__DIR__, 2).'/routes/status.php';
}

beforeEach(function (): void {
    config()->set('payments.http.status_endpoint.enabled', false);

    Route::get('/login', fn () => 'login')->name('login');
});

it('is unreachable when the endpoint is disabled (the default)', function (): void {
    // Never required at all — mirrors the integrator only loading the route
    // file when enabled.
    $this->getJson('/payments/status/00000000-0000-0000-0000-000000000000')->assertNotFound();
});

it('refuses to register the route unless the middleware includes an auth guard', function (): void {
    config()->set('payments.http.status_endpoint', ['enabled' => true, 'middleware' => ['api']]);

    expect(fn () => requireStatusRoutes())->toThrow(GatewayConfigurationException::class);
});

it('registers and requires authentication when enabled with an auth guard configured', function (): void {
    config()->set('payments.http.status_endpoint', ['enabled' => true, 'middleware' => ['auth']]);
    requireStatusRoutes();

    $payment = Payment::factory()->succeeded()->create();

    $this->get('/payments/status/'.$payment->uuid())->assertRedirect('/login');
});

it('returns the status body for an authenticated request', function (): void {
    config()->set('payments.http.status_endpoint', ['enabled' => true, 'middleware' => ['auth']]);
    requireStatusRoutes();

    $payment = Payment::factory()->succeeded()->create();

    $response = $this->actingAs(new FakeAuthenticatable)
        ->getJson('/payments/status/'.$payment->uuid());

    $response->assertOk()->assertJson([
        'uuid' => $payment->uuid(),
        'status' => PaymentStatus::Succeeded->value,
        'requires_action' => false,
        'client_secret' => null,
        'redirect_url' => null,
    ]);
});

it('returns 404 for an unknown uuid even when authenticated', function (): void {
    config()->set('payments.http.status_endpoint', ['enabled' => true, 'middleware' => ['auth']]);
    requireStatusRoutes();

    $this->actingAs(new FakeAuthenticatable)
        ->getJson('/payments/status/00000000-0000-0000-0000-000000000000')
        ->assertNotFound();
});

it('reconstructs a fresh client_secret/redirect_url for a requires_action row without redacting it', function (): void {
    config()->set('payments.http.status_endpoint', ['enabled' => true, 'middleware' => ['auth']]);
    requireStatusRoutes();

    $payment = Payment::factory()->create([
        'status' => PaymentStatus::RequiresAction,
        'gateway' => 'stripe',
        'gateway_reference' => 'pi_test_123',
    ]);

    $driver = new FakeGatewayDriver;
    $driver->program('retrieve', fn (string $ref): GatewayResponse => new GatewayResponse(
        gatewayReference: $ref,
        status: PaymentStatus::RequiresAction,
        action: new RedirectAction(url: 'https://example.test/redirect', clientSecret: 'pi_test_123_secret_abc'),
    ));

    app(GatewayManager::class)->extend('stripe', fn () => $driver);

    $response = $this->actingAs(new FakeAuthenticatable)
        ->getJson('/payments/status/'.$payment->uuid());

    // client_secret is NOT redacted despite Redactor's key-name match on
    // "secret" — this is the endpoint's entire purpose (see the controller's
    // docblock on surgical redaction).
    $response->assertOk()->assertJson([
        'requires_action' => true,
        'client_secret' => 'pi_test_123_secret_abc',
        'redirect_url' => 'https://example.test/redirect',
    ]);
});

it('degrades gracefully to requires_action=true with null action data when the gateway call fails', function (): void {
    config()->set('payments.http.status_endpoint', ['enabled' => true, 'middleware' => ['auth']]);
    requireStatusRoutes();

    $payment = Payment::factory()->create([
        'status' => PaymentStatus::RequiresAction,
        'gateway' => 'stripe',
        'gateway_reference' => 'pi_test_broken',
    ]);

    $driver = new FakeGatewayDriver;
    $driver->program('retrieve', function (): never {
        throw new RuntimeException('upstream unavailable');
    });

    app(GatewayManager::class)->extend('stripe', fn () => $driver);

    $response = $this->actingAs(new FakeAuthenticatable)
        ->getJson('/payments/status/'.$payment->uuid());

    $response->assertOk()->assertJson([
        'requires_action' => true,
        'client_secret' => null,
        'redirect_url' => null,
    ]);
});

it('includes a redacted transition timeline when the audit module is installed', function (): void {
    config()->set('payments.http.status_endpoint', ['enabled' => true, 'middleware' => ['auth']]);
    requireStatusRoutes();

    loadPaymentModule('audit');

    $payment = Payment::factory()->succeeded()->create();

    PaymentStatusTransition::query()->create([
        'payment_id' => $payment->getKey(),
        'from_status' => 'processing',
        'to_status' => 'succeeded',
        'cause' => 'webhook',
        'amount_captured_after' => 10000,
        'amount_refunded_after' => 0,
        'occurred_at' => now(),
    ]);

    $response = $this->actingAs(new FakeAuthenticatable)
        ->getJson('/payments/status/'.$payment->uuid());

    $response->assertOk()
        ->assertJsonCount(1, 'timeline')
        ->assertJsonPath('timeline.0.to_status', 'succeeded')
        ->assertJsonPath('timeline.0.cause', 'webhook');
});

it('omits the timeline entirely when the audit module is not installed', function (): void {
    config()->set('payments.http.status_endpoint', ['enabled' => true, 'middleware' => ['auth']]);
    requireStatusRoutes();

    $payment = Payment::factory()->succeeded()->create();

    $response = $this->actingAs(new FakeAuthenticatable)
        ->getJson('/payments/status/'.$payment->uuid());

    $response->assertOk()->assertJsonMissingPath('timeline');
});
