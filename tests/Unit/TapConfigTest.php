<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\Tap\TapConfig;

it('applies the ratified defaults for an empty config block', function () {
    $config = TapConfig::fromArray([]);

    expect($config->secretKey)->toBe('')
        // Single host for BOTH environments — test vs live is the key prefix.
        ->and($config->baseUrl)->toBe('https://api.tap.company')
        ->and($config->merchantId)->toBe('')
        // Hosted-page language defaults to en.
        ->and($config->langCode)->toBe('en')
        // Tap's GCC + majors set is the shipped allow-list default.
        ->and($config->currencies)->toBe(['KWD', 'SAR', 'AED', 'BHD', 'OMR', 'QAR', 'EGP', 'USD'])
        ->and($config->timeout)->toBe(30)
        ->and($config->defaults)->toBe([]);
});

it('reads every configured field', function () {
    $defaults = [
        'customer_email' => 'fallback@example.com',
        'customer_phone' => ['country_code' => 965, 'number' => 50000000],
        'source_id' => 'src_all',
        'three_d_secure' => true,
        'description' => 'Order payment',
        'lang' => 'ar',
        'post_url' => null,
        'auto' => ['type' => 'VOID', 'time' => 168],
    ];

    $config = TapConfig::fromArray([
        'secret_key' => 'sk_test_abc',
        'base_url' => 'https://proxy.example.test',
        'merchant_id' => 'merchant_123',
        'lang_code' => 'ar',
        'currencies' => ['KWD', 'SAR'],
        'timeout' => 45,
        'defaults' => $defaults,
    ]);

    expect($config->secretKey)->toBe('sk_test_abc')
        ->and($config->baseUrl)->toBe('https://proxy.example.test')
        ->and($config->merchantId)->toBe('merchant_123')
        ->and($config->langCode)->toBe('ar')
        ->and($config->currencies)->toBe(['KWD', 'SAR'])
        ->and($config->timeout)->toBe(45)
        ->and($config->defaults)->toBe($defaults);
});

it('normalizes the base URL by trimming the trailing slash', function (string $given, string $expected) {
    expect(TapConfig::fromArray(['base_url' => $given])->baseUrl)->toBe($expected);
})->with([
    'trailing slash' => ['https://api.tap.company/', 'https://api.tap.company'],
    'proxy trailing slash' => ['https://proxy.example.test/', 'https://proxy.example.test'],
    'no trailing slash' => ['https://api.tap.company', 'https://api.tap.company'],
]);

it('falls back to the single Tap host when base_url is blank or null', function () {
    expect(TapConfig::fromArray(['base_url' => ''])->baseUrl)->toBe('https://api.tap.company')
        ->and(TapConfig::fromArray(['base_url' => null])->baseUrl)->toBe('https://api.tap.company');
});

it('exposes the single Tap host as the DEFAULT_BASE_URL constant', function () {
    expect(TapConfig::DEFAULT_BASE_URL)->toBe('https://api.tap.company');
});

it('falls back to en for the hosted-page language when lang_code is blank or null', function () {
    expect(TapConfig::fromArray(['lang_code' => ''])->langCode)->toBe('en')
        ->and(TapConfig::fromArray(['lang_code' => null])->langCode)->toBe('en')
        ->and(TapConfig::DEFAULT_LANG_CODE)->toBe('en');
});

it('lower-cases and trims the configured lang_code', function () {
    expect(TapConfig::fromArray(['lang_code' => ' AR '])->langCode)->toBe('ar');
});

it('exposes the GCC + majors set as the DEFAULT_CURRENCIES constant', function () {
    expect(TapConfig::DEFAULT_CURRENCIES)->toBe(['KWD', 'SAR', 'AED', 'BHD', 'OMR', 'QAR', 'EGP', 'USD']);
});

it('falls back to the default currency allow-list when currencies is absent, non-array, or empty', function (mixed $given) {
    expect(TapConfig::fromArray(['currencies' => $given])->currencies)
        ->toBe(['KWD', 'SAR', 'AED', 'BHD', 'OMR', 'QAR', 'EGP', 'USD']);
})->with([
    'empty list' => [[]],
    'null' => [null],
    'non-array string' => ['SAR'],
    'list of only blanks' => [['', '   ']],
]);

it('normalizes configured currencies to uppercase, drops blanks, and de-dupes', function () {
    $config = TapConfig::fromArray([
        'currencies' => ['kwd', 'Sar', 'SAR', '', 'aed'],
    ]);

    expect($config->currencies)->toBe(['KWD', 'SAR', 'AED']);
});

it('answers allowsCurrency case-insensitively against the configured list', function () {
    $config = TapConfig::fromArray(['currencies' => ['KWD', 'SAR']]);

    expect($config->allowsCurrency('KWD'))->toBeTrue()
        ->and($config->allowsCurrency('kwd'))->toBeTrue()
        ->and($config->allowsCurrency('sar'))->toBeTrue()
        ->and($config->allowsCurrency('AED'))->toBeFalse()
        ->and($config->allowsCurrency('USD'))->toBeFalse();
});

it('coerces a string timeout to int', function () {
    expect(TapConfig::fromArray(['timeout' => '60'])->timeout)->toBe(60);
});

it('coerces a non-array defaults block to an empty array', function () {
    expect(TapConfig::fromArray(['defaults' => 'nope'])->defaults)->toBe([])
        ->and(TapConfig::fromArray(['defaults' => null])->defaults)->toBe([]);
});

it('does not expose a webhook secret field — the hashstring is signed with the secret key', function () {
    // The hashstring uses secretKey (design §1, §5); there is deliberately no
    // separate webhookSecret axis, unlike Tabby.
    expect(property_exists(TapConfig::class, 'webhookSecret'))->toBeFalse();
});
