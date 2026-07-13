<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Gateways\PayPal\PayPalConfig;
use Gulf\Payments\Gateways\PayPal\PayPalTokenProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Http;

/**
 * v2.11.0 (PayPal) — the OAuth token provider (design §1.2): the Paymob mirror with a DYNAMIC
 * TTL (expires_in − 300, floor 60) and a form-encoded Basic-auth mint. Distinct const/function
 * names (Pest single-process).
 */
function paypalTokenProvider(string $clientId = 'AY_client', string $clientSecret = 'EL_secret'): PayPalTokenProvider
{
    $config = PayPalConfig::fromArray([
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'base_url' => 'https://api-m.sandbox.paypal.com',
    ]);

    return new PayPalTokenProvider($config, app(CacheRepository::class));
}

it('mints the OAuth token over HTTP Basic + a client_credentials form body, and caches it', function (): void {
    Http::fake(['*/v1/oauth2/token' => Http::response(['access_token' => 'A21AA_tok', 'expires_in' => 3600], 200)]);

    $provider = paypalTokenProvider();

    expect($provider->token())->toBe('A21AA_tok')
        // A second call is served from cache — no new mint.
        ->and($provider->token())->toBe('A21AA_tok');

    Http::assertSentCount(1);
    Http::assertSent(function ($request): bool {
        return $request->url() === 'https://api-m.sandbox.paypal.com/v1/oauth2/token'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('AY_client:EL_secret'))
            && $request['grant_type'] === 'client_credentials';
    });
});

it('re-mints on forceRefresh (the 401-recovery path)', function (): void {
    Http::fakeSequence()
        ->push(['access_token' => 'tok_first', 'expires_in' => 3600], 200)
        ->push(['access_token' => 'tok_second', 'expires_in' => 3600], 200);

    $provider = paypalTokenProvider();

    expect($provider->token())->toBe('tok_first')
        ->and($provider->token(forceRefresh: true))->toBe('tok_second');

    Http::assertSentCount(2);
});

it('caches with a dynamic TTL of expires_in minus the 300s safety margin', function (): void {
    Http::fake(['*/v1/oauth2/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600], 200)]);

    $cache = Mockery::mock(CacheRepository::class);
    $cache->shouldReceive('get')->andReturn(null);
    $cache->shouldReceive('put')->once()->withArgs(function (string $key, string $value, int $ttl): bool {
        return $value === 'tok' && $ttl === 3300;   // 3600 − 300
    })->andReturnTrue();

    $config = PayPalConfig::fromArray(['client_id' => 'id', 'client_secret' => 'sec', 'base_url' => 'https://api-m.sandbox.paypal.com']);
    (new PayPalTokenProvider($config, $cache))->token();
});

it('floors the TTL at 60s for a pathologically small expires_in', function (): void {
    Http::fake(['*/v1/oauth2/token' => Http::response(['access_token' => 'tok', 'expires_in' => 100], 200)]);

    $cache = Mockery::mock(CacheRepository::class);
    $cache->shouldReceive('get')->andReturn(null);
    $cache->shouldReceive('put')->once()->withArgs(fn (string $k, string $v, int $ttl): bool => $ttl === 60)->andReturnTrue();

    $config = PayPalConfig::fromArray(['client_id' => 'id', 'client_secret' => 'sec', 'base_url' => 'https://api-m.sandbox.paypal.com']);
    (new PayPalTokenProvider($config, $cache))->token();
});

it('surfaces a mint 401 (bad credentials) as a configuration error', function (): void {
    Http::fake(['*/v1/oauth2/token' => Http::response(['error' => 'invalid_client'], 401)]);

    paypalTokenProvider()->token();
})->throws(GatewayConfigurationException::class);

it('surfaces a token-less or TTL-less mint body as a configuration error', function (array $body): void {
    Http::fake(['*/v1/oauth2/token' => Http::response($body, 200)]);

    paypalTokenProvider()->token();
})->throws(GatewayConfigurationException::class)->with([
    'no access_token' => [['expires_in' => 3600]],
    'empty access_token' => [['access_token' => '', 'expires_in' => 3600]],
    'non-numeric expires_in' => [['access_token' => 'tok', 'expires_in' => 'soon']],
]);

it('throws a clear config error and NEVER mints when the credentials are unconfigured', function (): void {
    Http::fake();

    try {
        paypalTokenProvider(clientId: '', clientSecret: '')->token();
        expect(false)->toBeTrue();
    } catch (GatewayConfigurationException) {
        // expected
    }

    Http::assertNothingSent();
});
