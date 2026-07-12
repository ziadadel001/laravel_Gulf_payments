<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\Paymob\PaymobConfig;

it('applies the ratified defaults for an empty config block', function () {
    $config = PaymobConfig::fromArray([]);

    expect($config->secretKey)->toBe('')
        ->and($config->publicKey)->toBeNull()
        ->and($config->apiKey)->toBeNull()
        ->and($config->hmacSecret)->toBe('')
        ->and($config->baseUrl)->toBe('https://accept.paymob.com')
        ->and($config->timeout)->toBe(30)
        ->and($config->integrationIds)->toBe(['card' => null, 'wallet' => null])
        ->and($config->enabledIntegrationIds())->toBe([]);
});

it('reads every configured field', function () {
    $config = PaymobConfig::fromArray([
        'secret_key' => 'sk_test_abc',
        'public_key' => 'pk_test_xyz',
        'api_key' => 'legacy_api_key',
        'hmac_secret' => 'hmac_shhh',
        'base_url' => 'https://accept.paymob.com',
        'integration_ids' => ['card' => '4345907', 'wallet' => 5100200],
        'timeout' => 45,
    ]);

    expect($config->secretKey)->toBe('sk_test_abc')
        ->and($config->publicKey)->toBe('pk_test_xyz')
        ->and($config->apiKey)->toBe('legacy_api_key')
        ->and($config->hmacSecret)->toBe('hmac_shhh')
        ->and($config->timeout)->toBe(45)
        // Integration IDs are coerced to int, and enabled = card first then wallet.
        ->and($config->integrationIds)->toBe(['card' => 4345907, 'wallet' => 5100200])
        ->and($config->enabledIntegrationIds())->toBe([4345907, 5100200]);
});

it('normalizes each regional base URL by trimming the trailing slash', function (string $given, string $expected) {
    expect(PaymobConfig::fromArray(['base_url' => $given])->baseUrl)->toBe($expected);
})->with([
    'egypt' => ['https://accept.paymob.com/', 'https://accept.paymob.com'],
    'ksa' => ['https://ksa.paymob.com/', 'https://ksa.paymob.com'],
    'uae' => ['https://uae.paymob.com', 'https://uae.paymob.com'],
    'oman' => ['https://oman.paymob.com/', 'https://oman.paymob.com'],
]);

it('falls back to the Egypt base URL when base_url is blank', function () {
    expect(PaymobConfig::fromArray(['base_url' => ''])->baseUrl)->toBe('https://accept.paymob.com')
        ->and(PaymobConfig::fromArray(['base_url' => null])->baseUrl)->toBe('https://accept.paymob.com');
});

it('emits only the card Integration ID when the wallet is unset', function () {
    $config = PaymobConfig::fromArray([
        'integration_ids' => ['card' => 111, 'wallet' => ''],
    ]);

    expect($config->integrationIds)->toBe(['card' => 111, 'wallet' => null])
        ->and($config->enabledIntegrationIds())->toBe([111]);
});
