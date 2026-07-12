<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\PayTabs\PayTabsConfig;

it('applies the ratified defaults for an empty config block', function () {
    $config = PayTabsConfig::fromArray([]);

    expect($config->profileId)->toBe('')
        ->and($config->serverKey)->toBe('')
        ->and($config->clientKey)->toBe('')
        // The region host has NO default — an absent base_url stays '' and the
        // gateway fail-fasts pre-HTTP (design §1).
        ->and($config->baseUrl)->toBe('')
        // The shipped modest allow-list default (design §6).
        ->and($config->currencies)->toBe(['SAR', 'AED', 'EGP', 'USD'])
        ->and($config->timeout)->toBe(30)
        ->and($config->defaults)->toBe([]);
});

it('reads every configured field', function () {
    $defaults = [
        'customer_email' => 'fallback@example.com',
        'cart_description' => 'Order payment',
        'paypage_lang' => 'ar',
        'callback_url' => 'https://shop.test/webhooks/paytabs',
        'hide_shipping' => true,
        'tran_class' => 'ecom',
    ];

    $config = PayTabsConfig::fromArray([
        'profile_id' => '83061',
        'server_key' => 'SBJNTESTKEY000000000000000000DZ',
        'client_key' => 'CJKN000000000000000000000000AB',
        'base_url' => 'https://secure-egypt.paytabs.com',
        'currencies' => ['SAR', 'AED'],
        'timeout' => 45,
        'defaults' => $defaults,
    ]);

    expect($config->profileId)->toBe('83061')
        ->and($config->serverKey)->toBe('SBJNTESTKEY000000000000000000DZ')
        ->and($config->clientKey)->toBe('CJKN000000000000000000000000AB')
        ->and($config->baseUrl)->toBe('https://secure-egypt.paytabs.com')
        ->and($config->currencies)->toBe(['SAR', 'AED'])
        ->and($config->timeout)->toBe(45)
        ->and($config->defaults)->toBe($defaults);
});

it('coerces an integer profile_id to a string (it is a body field, any casing)', function () {
    expect(PayTabsConfig::fromArray(['profile_id' => 83061])->profileId)->toBe('83061');
});

it('normalizes the base URL by trimming a trailing slash and surrounding whitespace', function (string $given, string $expected) {
    expect(PayTabsConfig::fromArray(['base_url' => $given])->baseUrl)->toBe($expected);
})->with([
    'trailing slash' => ['https://secure.paytabs.sa/', 'https://secure.paytabs.sa'],
    'no trailing slash' => ['https://secure.paytabs.com', 'https://secure.paytabs.com'],
    'surrounding whitespace' => ['  https://secure-global.paytabs.com  ', 'https://secure-global.paytabs.com'],
    'egypt host' => ['https://secure-egypt.paytabs.com', 'https://secure-egypt.paytabs.com'],
]);

it('does NOT invent a region host — a blank or null base_url stays empty', function () {
    // Unlike Tap/MyFatoorah, defaulting ANY host silently pairs most merchants' keys
    // with the wrong region — so there is deliberately no fallback here (design §1).
    expect(PayTabsConfig::fromArray(['base_url' => ''])->baseUrl)->toBe('')
        ->and(PayTabsConfig::fromArray(['base_url' => null])->baseUrl)->toBe('')
        ->and(PayTabsConfig::fromArray(['base_url' => '   '])->baseUrl)->toBe('')
        ->and(PayTabsConfig::fromArray([])->baseUrl)->toBe('');
});

it('exposes the four documented region hosts as the REGION_HOSTS constant', function () {
    expect(PayTabsConfig::REGION_HOSTS)->toBe([
        'https://secure.paytabs.sa',
        'https://secure.paytabs.com',
        'https://secure-egypt.paytabs.com',
        'https://secure-global.paytabs.com',
    ]);
});

it('exposes the modest shipped set as the DEFAULT_CURRENCIES constant', function () {
    expect(PayTabsConfig::DEFAULT_CURRENCIES)->toBe(['SAR', 'AED', 'EGP', 'USD']);
});

it('falls back to the default currency allow-list when currencies is absent, non-array, or empty', function (mixed $given) {
    expect(PayTabsConfig::fromArray(['currencies' => $given])->currencies)
        ->toBe(['SAR', 'AED', 'EGP', 'USD']);
})->with([
    'empty list' => [[]],
    'null' => [null],
    'non-array string' => ['SAR'],
    'list of only blanks' => [['', '   ']],
]);

it('normalizes configured currencies to uppercase, drops blanks, and de-dupes', function () {
    $config = PayTabsConfig::fromArray([
        'currencies' => ['sar', 'Aed', 'AED', '', 'egp'],
    ]);

    expect($config->currencies)->toBe(['SAR', 'AED', 'EGP']);
});

it('answers allowsCurrency case-insensitively against the configured list', function () {
    $config = PayTabsConfig::fromArray(['currencies' => ['SAR', 'AED']]);

    expect($config->allowsCurrency('SAR'))->toBeTrue()
        ->and($config->allowsCurrency('sar'))->toBeTrue()
        ->and($config->allowsCurrency('aed'))->toBeTrue()
        ->and($config->allowsCurrency('EGP'))->toBeFalse()
        ->and($config->allowsCurrency('USD'))->toBeFalse();
});

it('coerces a string timeout to int', function () {
    expect(PayTabsConfig::fromArray(['timeout' => '60'])->timeout)->toBe(60);
});

it('coerces a non-array defaults block to an empty array', function () {
    expect(PayTabsConfig::fromArray(['defaults' => 'nope'])->defaults)->toBe([])
        ->and(PayTabsConfig::fromArray(['defaults' => null])->defaults)->toBe([]);
});

it('does not expose a webhook secret field — BOTH schemes sign with the server key', function () {
    // BOTH verification schemes use serverKey (design §1, §5); there is deliberately
    // no separate webhookSecret axis.
    expect(property_exists(PayTabsConfig::class, 'webhookSecret'))->toBeFalse();
});
