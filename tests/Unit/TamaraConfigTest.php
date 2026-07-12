<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\Tamara\TamaraConfig;

it('applies the ratified defaults for an empty config block', function () {
    $config = TamaraConfig::fromArray([]);

    expect($config->apiToken)->toBe('')
        ->and($config->notificationToken)->toBe('')
        // Environment IS the host: the SHIPPED default is SANDBOX; prod is conscious.
        ->and($config->baseUrl)->toBe('https://api-sandbox.tamara.co')
        // The 5 GCC markets are the shipped allow-list default.
        ->and($config->currencies)->toBe(['SAR', 'AED', 'BHD', 'KWD', 'OMR'])
        // THE AUTHORISE SEAM flag defaults TRUE (design §8.1 adjudication).
        ->and($config->autoAuthorise)->toBeTrue()
        ->and($config->timeout)->toBe(30)
        ->and($config->defaults)->toBe([]);
});

it('reads every configured field', function () {
    $defaults = [
        'consumer_email' => 'fallback@example.com',
        'phone_number' => '500000001',
        'country_code' => null,
        'shipping_address' => [
            'first_name' => 'Mona',
            'last_name' => 'Lisa',
            'line1' => '3764 Al Urubah Rd',
            'line2' => '',
            'region' => 'As Sulimaniyah',
            'postal_code' => '',
            'city' => 'Riyadh',
            'country_code' => 'SA',
            'phone_number' => '966532298658',
        ],
        'item_name' => 'Order',
        'item_type' => 'Physical',
        'description' => 'Order payment',
        'locale' => 'ar_SA',
        'shipping_company' => 'Aramex',
        'refund_comment' => 'Refunded to customer',
        'notification_url' => 'https://merchant.example/webhooks/tamara',
    ];

    $config = TamaraConfig::fromArray([
        'api_token' => 'tamara_api_abc',
        'notification_token' => 'notif_secret_xyz',
        'base_url' => 'https://api.tamara.co',
        'currencies' => ['SAR'],
        'auto_authorise' => false,
        'timeout' => 45,
        'defaults' => $defaults,
    ]);

    expect($config->apiToken)->toBe('tamara_api_abc')
        ->and($config->notificationToken)->toBe('notif_secret_xyz')
        ->and($config->baseUrl)->toBe('https://api.tamara.co')
        ->and($config->currencies)->toBe(['SAR'])
        ->and($config->autoAuthorise)->toBeFalse()
        ->and($config->timeout)->toBe(45)
        ->and($config->defaults)->toBe($defaults);
});

it('normalizes each environment base URL by trimming the trailing slash', function (string $given, string $expected) {
    expect(TamaraConfig::fromArray(['base_url' => $given])->baseUrl)->toBe($expected);
})->with([
    'sandbox' => ['https://api-sandbox.tamara.co/', 'https://api-sandbox.tamara.co'],
    'production' => ['https://api.tamara.co/', 'https://api.tamara.co'],
    'no trailing slash' => ['https://api.tamara.co', 'https://api.tamara.co'],
]);

it('falls back to the SANDBOX base URL when base_url is blank or null', function () {
    expect(TamaraConfig::fromArray(['base_url' => ''])->baseUrl)->toBe('https://api-sandbox.tamara.co')
        ->and(TamaraConfig::fromArray(['base_url' => null])->baseUrl)->toBe('https://api-sandbox.tamara.co');
});

it('exposes the sandbox host as DEFAULT_BASE_URL and the prod host as PRODUCTION_BASE_URL', function () {
    expect(TamaraConfig::DEFAULT_BASE_URL)->toBe('https://api-sandbox.tamara.co')
        ->and(TamaraConfig::PRODUCTION_BASE_URL)->toBe('https://api.tamara.co');
});

it('exposes the GCC currency footprint as the DEFAULT_CURRENCIES constant', function () {
    expect(TamaraConfig::DEFAULT_CURRENCIES)->toBe(['SAR', 'AED', 'BHD', 'KWD', 'OMR']);
});

it('falls back to the default currency allow-list when currencies is absent, non-array, or empty', function (mixed $given) {
    expect(TamaraConfig::fromArray(['currencies' => $given])->currencies)
        ->toBe(['SAR', 'AED', 'BHD', 'KWD', 'OMR']);
})->with([
    'empty list' => [[]],
    'null' => [null],
    'non-array string' => ['SAR'],
    'list of only blanks' => [['', '   ']],
]);

it('normalizes configured currencies to uppercase, drops blanks, and de-dupes', function () {
    $config = TamaraConfig::fromArray([
        'currencies' => ['sar', 'Aed', 'AED', '', 'kwd'],
    ]);

    expect($config->currencies)->toBe(['SAR', 'AED', 'KWD']);
});

it('answers allowsCurrency case-insensitively against the configured list', function () {
    $config = TamaraConfig::fromArray(['currencies' => ['SAR', 'AED']]);

    expect($config->allowsCurrency('SAR'))->toBeTrue()
        ->and($config->allowsCurrency('sar'))->toBeTrue()
        ->and($config->allowsCurrency('aed'))->toBeTrue()
        ->and($config->allowsCurrency('KWD'))->toBeFalse()
        ->and($config->allowsCurrency('USD'))->toBeFalse();
});

it('answers allowsCurrency across the full default GCC footprint', function (string $currency) {
    expect(TamaraConfig::fromArray([])->allowsCurrency($currency))->toBeTrue();
})->with(['SAR', 'AED', 'BHD', 'KWD', 'OMR']);

/**
 * auto_authorise — the seam flag (design §3, §8.1). Absent => TRUE; a real bool
 * passes through; env-style string/int values coerce via FILTER_VALIDATE_BOOLEAN
 * rather than truthy-casting (a naive (bool)"false" would be WRONG).
 */
it('defaults auto_authorise to TRUE when absent, null, or a BLANK string', function () {
    // The blank-string case is the make-or-break regression: env() returns '' (not null)
    // for a present-but-empty key like the installer's `TAMARA_AUTO_AUTHORISE=`, and
    // filter_var('', ...) === false — so a blank MUST resolve to the TRUE default, never
    // false (which silently disabled the whole authorise seam on a zero-code install).
    expect(TamaraConfig::fromArray([])->autoAuthorise)->toBeTrue()
        ->and(TamaraConfig::fromArray(['auto_authorise' => null])->autoAuthorise)->toBeTrue()
        ->and(TamaraConfig::fromArray(['auto_authorise' => ''])->autoAuthorise)->toBeTrue();
});

it('honors an explicit auto_authorise value across bool / string / int forms', function (mixed $given, bool $expected) {
    expect(TamaraConfig::fromArray(['auto_authorise' => $given])->autoAuthorise)->toBe($expected);
})->with([
    'bool true' => [true, true],
    'bool false' => [false, false],
    'string true' => ['true', true],
    'string false' => ['false', false],
    'string 1' => ['1', true],
    'string 0' => ['0', false],
    'int 1' => [1, true],
    'int 0' => [0, false],
]);

it('falls back to the TRUE default for an un-coercible auto_authorise value', function () {
    expect(TamaraConfig::fromArray(['auto_authorise' => 'maybe'])->autoAuthorise)->toBeTrue();
});

it('resolveAutoAuthorise honors env() bool coercion for the explicit opt-out', function (mixed $envReturns, bool $expected) {
    // The shipped config/payments.php calls TamaraConfig::resolveAutoAuthorise(env(...)).
    // Laravel env() returns a PHP bool for the .env literals "true"/"false", '' for a
    // blank key, and null when absent — so an explicit env-false MUST resolve false (NOT
    // truthy: (string) false === '' would otherwise be mistaken for the blank default),
    // while blank/absent resolve to the default-ON true.
    expect(TamaraConfig::resolveAutoAuthorise($envReturns))->toBe($expected);
})->with([
    'bool true (env "true")' => [true, true],
    'bool false (env "false")' => [false, false],
    'blank string' => ['', true],
    'null (absent)' => [null, true],
    'string 0' => ['0', false],
    'string no' => ['no', false],
    'string off' => ['off', false],
    'string 1' => ['1', true],
    'un-coercible' => ['maybe', true],
]);

it('coerces a string timeout to int', function () {
    expect(TamaraConfig::fromArray(['timeout' => '60'])->timeout)->toBe(60);
});

it('coerces a non-array defaults block to an empty array', function () {
    expect(TamaraConfig::fromArray(['defaults' => 'nope'])->defaults)->toBe([])
        ->and(TamaraConfig::fromArray(['defaults' => null])->defaults)->toBe([]);
});
