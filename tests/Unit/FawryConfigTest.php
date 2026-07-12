<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\Fawry\FawryConfig;

it('applies the ratified defaults for an empty config block (staging host, EGP-only, timeout 30)', function (): void {
    $config = FawryConfig::fromArray([]);

    expect($config->merchantCode)->toBe('')
        ->and($config->secureKey)->toBe('')
        // STAGING by default (money-safe): going live requires an explicit FAWRY_BASE_URL.
        ->and($config->baseUrl)->toBe('https://atfawry.fawrystaging.com')
        ->and($config->currencies)->toBe(['EGP'])
        ->and($config->timeout)->toBe(30)
        ->and($config->defaults)->toBe([]);
});

it('reads every configured field', function (): void {
    $defaults = [
        'payment_method' => 'PayAtFawry',
        'customer_mobile' => '01000000000',
        'customer_email' => 'fallback@example.com',
        'customer_name' => 'Customer',
        'language' => 'en-gb',
        'description' => 'Order payment',
        'payment_expiry_hours' => 48,
        'checkout_init_path' => '/fawrypay-api/api/payments/init',
        'order_webhook_url' => 'https://shop.test/payments/webhooks/fawry',
    ];

    $config = FawryConfig::fromArray([
        'merchant_code' => '770000017462',
        'secure_key' => 'sk_live_secret',
        'base_url' => 'https://www.atfawry.com',
        'currencies' => ['EGP'],
        'timeout' => 45,
        'defaults' => $defaults,
    ]);

    expect($config->merchantCode)->toBe('770000017462')
        ->and($config->secureKey)->toBe('sk_live_secret')
        ->and($config->baseUrl)->toBe('https://www.atfawry.com')
        ->and($config->currencies)->toBe(['EGP'])
        ->and($config->timeout)->toBe(45)
        ->and($config->defaults)->toBe($defaults);
});

it('exposes the staging + production host constants and the EGP-only default currencies', function (): void {
    expect(FawryConfig::STAGING_BASE_URL)->toBe('https://atfawry.fawrystaging.com')
        ->and(FawryConfig::PRODUCTION_BASE_URL)->toBe('https://www.atfawry.com')
        ->and(FawryConfig::DEFAULT_CURRENCIES)->toBe(['EGP']);
});

// ── Base URL — config-driven host, STAGING default, rtrim('/') (design §1) ──────

it('uses an explicit base_url verbatim, trimming a trailing slash', function (): void {
    $config = FawryConfig::fromArray(['base_url' => 'https://www.atfawry.com/']);

    expect($config->baseUrl)->toBe('https://www.atfawry.com');
});

it('trims surrounding whitespace from an explicit base_url', function (): void {
    $config = FawryConfig::fromArray(['base_url' => '  https://custom.fawry.test/  ']);

    expect($config->baseUrl)->toBe('https://custom.fawry.test');
});

it('falls back to the STAGING host when base_url is blank or null (money-safe default)', function (mixed $given): void {
    expect(FawryConfig::fromArray(['base_url' => $given])->baseUrl)->toBe(FawryConfig::STAGING_BASE_URL);
})->with([
    'null' => [null],
    'empty' => [''],
    'whitespace' => ['   '],
    'non-string' => [123],
]);

// ── Currency allow-list (design §1) ─────────────────────────────────────────────

it('falls back to the EGP-only default when currencies is absent, non-array, or empty', function (mixed $given): void {
    expect(FawryConfig::fromArray(['currencies' => $given])->currencies)->toBe(['EGP']);
})->with([
    'empty list' => [[]],
    'null' => [null],
    'non-array string' => ['EGP'],
    'list of only blanks' => [['', '   ']],
]);

it('normalizes configured currencies to uppercase, drops blanks, and de-dupes', function (): void {
    $config = FawryConfig::fromArray(['currencies' => ['egp', 'EGP', '', 'usd']]);

    expect($config->currencies)->toBe(['EGP', 'USD']);
});

it('answers allowsCurrency case-insensitively against the configured list', function (): void {
    $config = FawryConfig::fromArray([]); // EGP-only default

    expect($config->allowsCurrency('EGP'))->toBeTrue()
        ->and($config->allowsCurrency('egp'))->toBeTrue()
        ->and($config->allowsCurrency('  '))->toBeFalse()
        ->and($config->allowsCurrency('USD'))->toBeFalse()
        ->and($config->allowsCurrency('SAR'))->toBeFalse();
});

// ── Coercions ─────────────────────────────────────────────────────────────────

it('coerces string credentials, a string timeout, and a non-array defaults block', function (): void {
    expect(FawryConfig::fromArray(['merchant_code' => 770000017462])->merchantCode)->toBe('770000017462')
        ->and(FawryConfig::fromArray(['timeout' => '60'])->timeout)->toBe(60)
        ->and(FawryConfig::fromArray(['defaults' => 'nope'])->defaults)->toBe([])
        ->and(FawryConfig::fromArray(['defaults' => null])->defaults)->toBe([]);
});
