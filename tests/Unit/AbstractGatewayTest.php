<?php

declare(strict_types=1);

use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Gateways\AbstractGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * A tiny concrete driver over AbstractGateway (network-free), used to exercise
 * the capability gate + the three Concerns traits without a real gateway.
 *
 *  - createIntent is LEFT as the default (to prove the disclaim/claim-unimplemented
 *    branches);
 *  - capture is OVERRIDDEN (to prove a claimed + implemented primitive works);
 *  - the pub* passthroughs expose the protected trait helpers to the test.
 */
final class TinyGateway extends AbstractGateway
{
    /** @var list<Capability> */
    public array $supported = [];

    public function name(): string
    {
        return 'tiny';
    }

    public function supports(Capability $capability): bool
    {
        return in_array($capability, $this->supported, true);
    }

    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        $this->requireCapability(Capability::Capture);

        return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Succeeded);
    }

    public function pubMinor(Money $m): int
    {
        return $this->toMinorUnits($m);
    }

    public function pubCurrency(Money $m, bool $lower = false): string
    {
        return $this->currencyCode($m, $lower);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function pubIdem(array $options, string $key): array
    {
        return $this->withIdempotencyKey($options, $key);
    }

    public function pubPost(string $url): Response
    {
        return $this->postJson($url, ['ping' => true]);
    }

    public function pubGet(string $url): Response
    {
        return $this->get($url);
    }
}

function tinyCtx(): FlowContext
{
    return new FlowContext(amount: Money::of('10.00', 'USD'), idempotencyKey: 'k');
}

it('throws UnsupportedCapability for a DISCLAIMED primitive', function (): void {
    $driver = new TinyGateway; // supports nothing

    $driver->createIntent(tinyCtx());
})->throws(UnsupportedCapability::class);

it('throws UnsupportedCapability for a disclaimed OVERRIDDEN primitive too', function (): void {
    $driver = new TinyGateway; // Capture not supported

    $driver->capture('ref');
})->throws(UnsupportedCapability::class);

it('throws a LogicException when a CLAIMED primitive is not implemented', function (): void {
    $driver = new TinyGateway;
    $driver->supported = [Capability::CreateIntent];

    $driver->createIntent(tinyCtx());
})->throws(LogicException::class);

it('runs a claimed + implemented primitive', function (): void {
    $driver = new TinyGateway;
    $driver->supported = [Capability::Capture];

    $response = $driver->capture('pi_ref');

    expect($response->gatewayReference())->toBe('pi_ref')
        ->and($response->status())->toBe(PaymentStatus::Succeeded);
});

it('converts money to minor units honoring 3-decimal and zero-decimal currencies', function (): void {
    $driver = new TinyGateway;

    expect($driver->pubMinor(Money::of('12.500', 'KWD')))->toBe(12500) // 3-decimal
        ->and($driver->pubMinor(Money::of('500', 'JPY')))->toBe(500)   // zero-decimal
        ->and($driver->pubMinor(Money::of('10.00', 'USD')))->toBe(1000)
        ->and($driver->pubCurrency(Money::of('12.500', 'KWD')))->toBe('KWD')
        ->and($driver->pubCurrency(Money::of('12.500', 'KWD'), true))->toBe('kwd');
});

it('forwards an idempotency key only when non-empty', function (): void {
    $driver = new TinyGateway;

    expect($driver->pubIdem([], 'idem-1'))->toBe(['Idempotency-Key' => 'idem-1'])
        ->and($driver->pubIdem(['x' => 1], ''))->toBe(['x' => 1]);
});

it('maps a 5xx response to GatewayUnavailableException (retryable)', function (): void {
    Http::fake(['*' => Http::response('boom', 503)]);

    (new TinyGateway)->pubPost('https://psp.test/charge');
})->throws(GatewayUnavailableException::class);

it('maps a 429 response to GatewayUnavailableException (retryable)', function (): void {
    Http::fake(['*' => Http::response('slow down', 429)]);

    (new TinyGateway)->pubPost('https://psp.test/charge');
})->throws(GatewayUnavailableException::class);

it('maps a transport/connection failure to GatewayUnavailableException', function (): void {
    Http::fake(function (): void {
        throw new ConnectionException('timed out');
    });

    (new TinyGateway)->pubGet('https://psp.test/status');
})->throws(GatewayUnavailableException::class);

it('returns a 2xx response for the driver to read', function (): void {
    Http::fake(['*' => Http::response(['ok' => true], 200)]);

    $response = (new TinyGateway)->pubPost('https://psp.test/charge');

    expect($response->status())->toBe(200)
        ->and($response->json('ok'))->toBeTrue();
});

it('returns a non-429 4xx response untouched (a decline/usage error is the driver to map)', function (): void {
    Http::fake(['*' => Http::response(['error' => 'card_declined'], 402)]);

    $response = (new TinyGateway)->pubPost('https://psp.test/charge');

    expect($response->status())->toBe(402);
});
