<?php

declare(strict_types=1);

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewaySdkMissing;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Tests\Support\EchoFlow;
use Gulf\Payments\Tests\Support\EchoGatewayDriver;

beforeEach(function (): void {
    $this->manager = $this->app->make(GatewayManager::class);
});

it('resolves a driver by config-named gateway class', function (): void {
    config()->set('payments.gateways.echo', ['driver' => EchoGatewayDriver::class]);

    $driver = $this->manager->gateway('echo');

    expect($driver)->toBeInstanceOf(EchoGatewayDriver::class)
        ->and($driver->name())->toBe('echo');
});

it('resolves the default flow gateway when no name is given', function (): void {
    config()->set('payments.gateways.echo', ['driver' => EchoGatewayDriver::class]);
    config()->set('payments.default', 'pay_now');
    config()->set('payments.flows.pay_now.gateway', 'echo');

    expect($this->manager->gateway())->toBeInstanceOf(EchoGatewayDriver::class);
});

it('lets extend() register a custom driver factory (last-wins)', function (): void {
    $custom = new EchoGatewayDriver;

    $this->manager->extend('echo', fn (): GatewayDriver => $custom);

    // Even with no 'echo' block the factory wins; add a stub block for resolve().
    config()->set('payments.gateways.echo', ['driver' => EchoGatewayDriver::class]);

    expect($this->manager->gateway('echo'))->toBe($custom);
});

it('caches resolved drivers per name', function (): void {
    config()->set('payments.gateways.echo', ['driver' => EchoGatewayDriver::class]);

    expect($this->manager->gateway('echo'))->toBe($this->manager->gateway('echo'));
});

it('throws GatewayConfigurationException for an undefined gateway', function (): void {
    $this->manager->gateway('nope');
})->throws(GatewayConfigurationException::class);

it('throws GatewayConfigurationException when the driver key is missing', function (): void {
    config()->set('payments.gateways.broken', ['secret' => 'x']);

    $this->manager->gateway('broken');
})->throws(GatewayConfigurationException::class);

it('throws GatewaySdkMissing when the configured driver class is absent', function (): void {
    config()->set('payments.gateways.ghost', ['driver' => 'Gulf\\Payments\\Gateways\\Ghost\\GhostGateway']);

    $this->manager->gateway('ghost');
})->throws(GatewaySdkMissing::class);

it('mints a UUIDv7 idempotency key when none is supplied', function (): void {
    config()->set('payments.idempotency.enabled', true);

    $key = $this->manager->effectiveIdempotencyKey(null, null);

    expect($key)->toBeString()->not->toBeEmpty();
});

it('prefers an app-supplied idempotency key', function (): void {
    expect($this->manager->effectiveIdempotencyKey('order-42', null))->toBe('order-42');
});

it('tenant-namespaces the idempotency key with a length-prefixed tenant segment', function (): void {
    // F9: "<len>:<tenant>:<key>" — "tenant-7" is 8 chars.
    expect($this->manager->effectiveIdempotencyKey('order-42', 'tenant-7'))->toBe('8:tenant-7:order-42');
});

it('length-prefixes so tenant/key containing ":" are unambiguous', function (): void {
    // Without the length prefix, tenant "a:b"+key "c" and tenant "a"+key "b:c"
    // would both collapse to "a:b:c". The length prefix disambiguates them.
    $a = $this->manager->effectiveIdempotencyKey('c', 'a:b');
    $b = $this->manager->effectiveIdempotencyKey('b:c', 'a');

    expect($a)->toBe('3:a:b:c')
        ->and($b)->toBe('1:a:b:c')
        ->and($a)->not->toBe($b);
});

it('returns null when idempotency is disabled and no app key is given', function (): void {
    config()->set('payments.idempotency.enabled', false);

    expect($this->manager->effectiveIdempotencyKey(null, null))->toBeNull();
});

it('still forwards an app key when idempotency is disabled', function (): void {
    config()->set('payments.idempotency.enabled', false);

    expect($this->manager->effectiveIdempotencyKey('order-42', 'tenant-7'))->toBe('8:tenant-7:order-42');
});

it('is byte-identical to the pre-Wave-4 key when no connected account is given', function (): void {
    // The trailing $connectedAccountId defaults null; the no-connect call must
    // reproduce the exact tenant-namespaced key from before Wave 4.
    expect($this->manager->effectiveIdempotencyKey('order-42', 'tenant-7'))
        ->toBe('8:tenant-7:order-42')
        ->and($this->manager->effectiveIdempotencyKey('order-42', 'tenant-7', null))
        ->toBe('8:tenant-7:order-42')
        ->and($this->manager->effectiveIdempotencyKey('order-42', 'tenant-7', null))
        ->toBe($this->manager->effectiveIdempotencyKey('order-42', 'tenant-7'));
});

it('appends a length-prefixed acct segment after the tenant segment for a connected account', function (): void {
    // "acct_123" is 8 chars -> "|a8:acct_123" appended after "8:tenant-7:order-42".
    expect($this->manager->effectiveIdempotencyKey('order-42', 'tenant-7', 'acct_123'))
        ->toBe('8:tenant-7:order-42|a8:acct_123');
});

it('appends the acct segment even without a tenant in scope', function (): void {
    expect($this->manager->effectiveIdempotencyKey('order-42', null, 'acct_123'))
        ->toBe('order-42|a8:acct_123');
});

it('produces a deterministic, per-account-distinct key for connected charges', function (): void {
    $a = $this->manager->effectiveIdempotencyKey('order-42', 'tenant-7', 'acct_123');
    $again = $this->manager->effectiveIdempotencyKey('order-42', 'tenant-7', 'acct_123');
    $other = $this->manager->effectiveIdempotencyKey('order-42', 'tenant-7', 'acct_999');
    $none = $this->manager->effectiveIdempotencyKey('order-42', 'tenant-7');

    expect($a)->toBe($again)          // deterministic
        ->and($a)->not->toBe($other)  // distinct per account
        ->and($a)->not->toBe($none);  // distinct from the no-connect key
});

it('registers and resolves flow strategy classes via the seam', function (): void {
    $this->manager->registerFlow('echo_flow', EchoFlow::class);

    expect($this->manager->flowClassFor('echo_flow'))->toBe(EchoFlow::class)
        ->and($this->manager->flowClassFor('unknown'))->toBeNull();
});
