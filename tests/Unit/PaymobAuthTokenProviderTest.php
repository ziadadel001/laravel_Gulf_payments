<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Gateways\Paymob\PaymobAuthTokenProvider;
use Gulf\Payments\Gateways\Paymob\PaymobConfig;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Http;

function makeTokenProvider(?string $apiKey = 'legacy_api_key'): PaymobAuthTokenProvider
{
    $config = PaymobConfig::fromArray([
        'secret_key' => 'sk_test_abc',
        'api_key' => $apiKey,
        'base_url' => 'https://accept.paymob.com',
    ]);

    return new PaymobAuthTokenProvider($config, app(CacheRepository::class));
}

it('mints the auth token from the legacy endpoint and caches it', function () {
    Http::fake([
        '*/api/auth/tokens' => Http::response(['token' => 'tok_minted'], 200),
    ]);

    $provider = makeTokenProvider();

    expect($provider->token())->toBe('tok_minted')
        // A second call is served from cache — no new mint request.
        ->and($provider->token())->toBe('tok_minted');

    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->url() === 'https://accept.paymob.com/api/auth/tokens'
        && $request['api_key'] === 'legacy_api_key');
});

it('re-mints on forceRefresh (the 401-recovery path)', function () {
    Http::fakeSequence()
        ->push(['token' => 'tok_first'], 200)
        ->push(['token' => 'tok_second'], 200);

    $provider = makeTokenProvider();

    expect($provider->token())->toBe('tok_first')
        // Simulates retrieve() hitting a 401 with the stale token and asking for a fresh one.
        ->and($provider->token(forceRefresh: true))->toBe('tok_second');

    Http::assertSentCount(2);
});

it('surfaces a mint 401 (bad api_key) as a configuration error', function () {
    Http::fake([
        '*/api/auth/tokens' => Http::response(['message' => 'unauthorized'], 401),
    ]);

    makeTokenProvider()->token();
})->throws(GatewayConfigurationException::class);

it('throws a clear config error when the legacy api_key is unconfigured', function () {
    Http::fake();

    makeTokenProvider(apiKey: null)->token();
})->throws(GatewayConfigurationException::class);

it('never mints when the api_key is missing', function () {
    Http::fake();

    try {
        makeTokenProvider(apiKey: null)->token();
    } catch (GatewayConfigurationException) {
        // expected
    }

    Http::assertNothingSent();
});
