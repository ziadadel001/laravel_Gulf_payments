<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\PayPal\PayPalConfig;

it('applies the ratified defaults for an empty config block (sandbox host, TRUE auto-authorise, modest currencies)', function (): void {
    $config = PayPalConfig::fromArray([]);

    expect($config->clientId)->toBe('')
        ->and($config->clientSecret)->toBe('')
        ->and($config->webhookId)->toBe('')
        // base_url defaults to the SANDBOX host — the money-safe default.
        ->and($config->baseUrl)->toBe('https://api-m.sandbox.paypal.com')
        ->and($config->currencies)->toBe(['USD', 'EUR', 'GBP', 'CAD', 'AUD', 'JPY'])
        // auto_authorise defaults TRUE (the approve→capture seam is on by default).
        ->and($config->autoAuthorise)->toBeTrue()
        ->and($config->timeout)->toBe(30)
        ->and($config->defaults)->toBe([]);
});

it('reads every configured field', function (): void {
    $defaults = [
        'brand_name' => 'Acme Store',
        'locale' => 'en-GB',
        'user_action' => 'PAY_NOW',
        'shipping_preference' => 'NO_SHIPPING',
        'description' => 'Order payment',
        'note_to_payer' => 'Thanks!',
    ];

    $config = PayPalConfig::fromArray([
        'client_id' => 'AY_client_id',
        'client_secret' => 'EL_client_secret',
        'webhook_id' => 'WH-12345',
        'base_url' => 'https://api-m.paypal.com',
        'currencies' => ['USD', 'eur'],
        'auto_authorise' => false,
        'timeout' => 45,
        'defaults' => $defaults,
    ]);

    expect($config->clientId)->toBe('AY_client_id')
        ->and($config->clientSecret)->toBe('EL_client_secret')
        ->and($config->webhookId)->toBe('WH-12345')
        ->and($config->baseUrl)->toBe('https://api-m.paypal.com')
        ->and($config->currencies)->toBe(['USD', 'EUR'])
        ->and($config->autoAuthorise)->toBeFalse()
        ->and($config->timeout)->toBe(45)
        ->and($config->defaults)->toBe($defaults);
});

it('exposes the base-url and default-currency constants', function (): void {
    expect(PayPalConfig::SANDBOX_BASE_URL)->toBe('https://api-m.sandbox.paypal.com')
        ->and(PayPalConfig::PRODUCTION_BASE_URL)->toBe('https://api-m.paypal.com')
        ->and(PayPalConfig::DEFAULT_BASE_URL)->toBe('https://api-m.sandbox.paypal.com')
        ->and(PayPalConfig::DEFAULT_CURRENCIES)->toBe(['USD', 'EUR', 'GBP', 'CAD', 'AUD', 'JPY']);
});

// ── Base URL normalization ──────────────────────────────────────────────────────

it('uses an explicit base URL verbatim, rtrimming a trailing slash', function (): void {
    $config = PayPalConfig::fromArray(['base_url' => '  https://api-m.paypal.com/  ']);

    expect($config->baseUrl)->toBe('https://api-m.paypal.com');
});

it('falls back to the SANDBOX host when base_url is blank or null', function (mixed $override): void {
    expect(PayPalConfig::fromArray(['base_url' => $override])->baseUrl)
        ->toBe('https://api-m.sandbox.paypal.com');
})->with([
    'null' => [null],
    'empty' => [''],
    'whitespace' => ['   '],
]);

// ── auto_authorise (defaults TRUE) ───────────────────────────────────────────────

it('defaults auto_authorise TRUE and honours an explicit false', function (): void {
    expect(PayPalConfig::fromArray([])->autoAuthorise)->toBeTrue()
        ->and(PayPalConfig::fromArray(['auto_authorise' => true])->autoAuthorise)->toBeTrue()
        ->and(PayPalConfig::fromArray(['auto_authorise' => false])->autoAuthorise)->toBeFalse();
});

// ── Currency allow-list (design §6.5) ────────────────────────────────────────────

it('falls back to the default currency allow-list when currencies is absent, non-array, or empty', function (mixed $given): void {
    expect(PayPalConfig::fromArray(['currencies' => $given])->currencies)
        ->toBe(['USD', 'EUR', 'GBP', 'CAD', 'AUD', 'JPY']);
})->with([
    'empty list' => [[]],
    'null' => [null],
    'non-array string' => ['USD'],
    'list of only blanks' => [['', '   ']],
]);

it('normalizes configured currencies to uppercase, drops blanks, and de-dupes', function (): void {
    $config = PayPalConfig::fromArray(['currencies' => ['usd', 'Eur', 'EUR', '', 'gbp']]);

    expect($config->currencies)->toBe(['USD', 'EUR', 'GBP']);
});

it('excludes HUF and TWD from the default set (the zero-decimal trap, §0.10)', function (): void {
    $config = PayPalConfig::fromArray([]);

    expect($config->allowsCurrency('HUF'))->toBeFalse()
        ->and($config->allowsCurrency('TWD'))->toBeFalse();
});

it('answers allowsCurrency case-insensitively against the configured list', function (): void {
    $config = PayPalConfig::fromArray(['currencies' => ['USD', 'EUR']]);

    expect($config->allowsCurrency('USD'))->toBeTrue()
        ->and($config->allowsCurrency('usd'))->toBeTrue()
        ->and($config->allowsCurrency('eur'))->toBeTrue()
        ->and($config->allowsCurrency('GBP'))->toBeFalse()
        ->and($config->allowsCurrency('JPY'))->toBeFalse();
});

// ── Coercions ─────────────────────────────────────────────────────────────────

it('coerces string credentials, a string timeout, and a non-array defaults block', function (): void {
    expect(PayPalConfig::fromArray(['client_id' => 12345])->clientId)->toBe('12345')
        ->and(PayPalConfig::fromArray(['timeout' => '60'])->timeout)->toBe(60)
        ->and(PayPalConfig::fromArray(['defaults' => 'nope'])->defaults)->toBe([])
        ->and(PayPalConfig::fromArray(['defaults' => null])->defaults)->toBe([]);
});
