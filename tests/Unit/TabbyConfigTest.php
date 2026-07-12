<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\Tabby\TabbyConfig;

it('applies the ratified defaults for an empty config block', function () {
    $config = TabbyConfig::fromArray([]);

    expect($config->secretKey)->toBe('')
        ->and($config->merchantCode)->toBe('')
        ->and($config->webhookSecret)->toBe('')
        // The webhook header TITLE defaults to the shipped X-Tabby-Webhook-Secret.
        ->and($config->webhookSecretHeader)->toBe('X-Tabby-Webhook-Secret')
        // Region default is UAE/Kuwait (api.tabby.ai); KSA sets api.tabby.sa.
        ->and($config->baseUrl)->toBe('https://api.tabby.ai')
        // The documented Tabby currency enum is the shipped allow-list default.
        ->and($config->currencies)->toBe(['AED', 'SAR', 'KWD'])
        ->and($config->timeout)->toBe(30)
        ->and($config->defaults)->toBe([]);
});

it('reads every configured field', function () {
    $defaults = [
        'buyer_email' => 'fallback@example.com',
        'buyer_phone' => '500000001',
        'shipping' => ['city' => 'Dubai', 'address' => 'St 1', 'zip' => '00000'],
        'registered_since' => '2020-01-01T00:00:00Z',
        'loyalty_level' => 3,
        'item_title' => 'Order',
        'item_category' => 'general',
        'lang' => 'ar',
    ];

    $config = TabbyConfig::fromArray([
        'secret_key' => 'sk_test_abc',
        'merchant_code' => 'ae_store_1',
        'webhook_secret' => 'wh_random_value',
        'webhook_secret_header' => 'X-Custom-Tabby-Header',
        'base_url' => 'https://api.tabby.sa',
        'currencies' => ['SAR'],
        'timeout' => 45,
        'defaults' => $defaults,
    ]);

    expect($config->secretKey)->toBe('sk_test_abc')
        ->and($config->merchantCode)->toBe('ae_store_1')
        ->and($config->webhookSecret)->toBe('wh_random_value')
        ->and($config->webhookSecretHeader)->toBe('X-Custom-Tabby-Header')
        ->and($config->baseUrl)->toBe('https://api.tabby.sa')
        ->and($config->currencies)->toBe(['SAR'])
        ->and($config->timeout)->toBe(45)
        ->and($config->defaults)->toBe($defaults);
});

it('normalizes each regional base URL by trimming the trailing slash', function (string $given, string $expected) {
    expect(TabbyConfig::fromArray(['base_url' => $given])->baseUrl)->toBe($expected);
})->with([
    'uae/kwt' => ['https://api.tabby.ai/', 'https://api.tabby.ai'],
    'ksa' => ['https://api.tabby.sa/', 'https://api.tabby.sa'],
    'no trailing slash' => ['https://api.tabby.ai', 'https://api.tabby.ai'],
]);

it('falls back to the UAE/Kuwait base URL when base_url is blank or null', function () {
    expect(TabbyConfig::fromArray(['base_url' => ''])->baseUrl)->toBe('https://api.tabby.ai')
        ->and(TabbyConfig::fromArray(['base_url' => null])->baseUrl)->toBe('https://api.tabby.ai');
});

it('exposes the region host as the DEFAULT_BASE_URL constant', function () {
    expect(TabbyConfig::DEFAULT_BASE_URL)->toBe('https://api.tabby.ai');
});

it('falls back to the default webhook header title when blank or null', function () {
    expect(TabbyConfig::fromArray(['webhook_secret_header' => ''])->webhookSecretHeader)
        ->toBe('X-Tabby-Webhook-Secret')
        ->and(TabbyConfig::fromArray(['webhook_secret_header' => null])->webhookSecretHeader)
        ->toBe('X-Tabby-Webhook-Secret')
        ->and(TabbyConfig::DEFAULT_WEBHOOK_SECRET_HEADER)->toBe('X-Tabby-Webhook-Secret');
});

it('exposes the documented currency enum as the DEFAULT_CURRENCIES constant', function () {
    expect(TabbyConfig::DEFAULT_CURRENCIES)->toBe(['AED', 'SAR', 'KWD']);
});

it('falls back to the default currency allow-list when currencies is absent, non-array, or empty', function (mixed $given) {
    expect(TabbyConfig::fromArray(['currencies' => $given])->currencies)->toBe(['AED', 'SAR', 'KWD']);
})->with([
    'empty list' => [[]],
    'null' => [null],
    'non-array string' => ['SAR'],
    'list of only blanks' => [['', '   ']],
]);

it('normalizes configured currencies to uppercase, drops blanks, and de-dupes', function () {
    $config = TabbyConfig::fromArray([
        'currencies' => ['aed', 'Sar', 'SAR', '', 'kwd'],
    ]);

    expect($config->currencies)->toBe(['AED', 'SAR', 'KWD']);
});

it('answers allowsCurrency case-insensitively against the configured list', function () {
    $config = TabbyConfig::fromArray(['currencies' => ['AED', 'SAR']]);

    expect($config->allowsCurrency('AED'))->toBeTrue()
        ->and($config->allowsCurrency('aed'))->toBeTrue()
        ->and($config->allowsCurrency('sar'))->toBeTrue()
        ->and($config->allowsCurrency('KWD'))->toBeFalse()
        ->and($config->allowsCurrency('USD'))->toBeFalse();
});

it('coerces a string timeout to int', function () {
    expect(TabbyConfig::fromArray(['timeout' => '60'])->timeout)->toBe(60);
});

it('coerces a non-array defaults block to an empty array', function () {
    expect(TabbyConfig::fromArray(['defaults' => 'nope'])->defaults)->toBe([])
        ->and(TabbyConfig::fromArray(['defaults' => null])->defaults)->toBe([]);
});
