<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Gateways\Aps\ApsConfig;

it('applies the ratified defaults for an empty config block (sandbox hosts, en, modest currencies)', function (): void {
    $config = ApsConfig::fromArray([]);

    expect($config->accessCode)->toBe('')
        ->and($config->merchantIdentifier)->toBe('')
        ->and($config->shaRequestPhrase)->toBe('')
        ->and($config->shaResponsePhrase)->toBe('')
        ->and($config->shaType)->toBe('sha256')
        // test_mode defaults TRUE → the sandbox host pair (a SAFE default, unlike PayTabs).
        ->and($config->testMode)->toBeTrue()
        ->and($config->checkoutBaseUrl)->toBe('https://sbcheckout.payfort.com/FortAPI/paymentPage')
        ->and($config->apiBaseUrl)->toBe('https://sbpaymentservices.payfort.com/FortAPI/paymentApi')
        ->and($config->language)->toBe('en')
        ->and($config->currencies)->toBe(['AED', 'SAR', 'EGP', 'USD'])
        ->and($config->timeout)->toBe(30)
        ->and($config->defaults)->toBe([]);
});

it('reads every configured field', function (): void {
    $defaults = [
        'customer_email' => 'fallback@example.com',
        'order_description' => 'Order payment',
        'return_url' => 'https://shop.test/aps/return',
        'payment_option' => 'MADA',
    ];

    $config = ApsConfig::fromArray([
        'access_code' => 'SILgpo7pWbmzuURp2qri',
        'merchant_identifier' => 'MxvOupuG',
        'sha_request_phrase' => 'REQ_PHRASE',
        'sha_response_phrase' => 'RESP_PHRASE',
        'sha_type' => 'sha512',
        'test_mode' => false,
        'language' => 'ar',
        'currencies' => ['AED', 'SAR'],
        'timeout' => 45,
        'defaults' => $defaults,
    ]);

    expect($config->accessCode)->toBe('SILgpo7pWbmzuURp2qri')
        ->and($config->merchantIdentifier)->toBe('MxvOupuG')
        ->and($config->shaRequestPhrase)->toBe('REQ_PHRASE')
        ->and($config->shaResponsePhrase)->toBe('RESP_PHRASE')
        ->and($config->shaType)->toBe('sha512')
        ->and($config->testMode)->toBeFalse()
        // test_mode false → the PRODUCTION host pair.
        ->and($config->checkoutBaseUrl)->toBe('https://checkout.payfort.com/FortAPI/paymentPage')
        ->and($config->apiBaseUrl)->toBe('https://paymentservices.payfort.com/FortAPI/paymentApi')
        ->and($config->language)->toBe('ar')
        ->and($config->currencies)->toBe(['AED', 'SAR'])
        ->and($config->timeout)->toBe(45)
        ->and($config->defaults)->toBe($defaults);
});

it('derives the sandbox host pair from test_mode=true and the production pair from test_mode=false', function (bool $testMode, string $checkout, string $api): void {
    $config = ApsConfig::fromArray(['test_mode' => $testMode]);

    expect($config->checkoutBaseUrl)->toBe($checkout)
        ->and($config->apiBaseUrl)->toBe($api);
})->with([
    'sandbox' => [true, ApsConfig::SANDBOX_CHECKOUT_URL, ApsConfig::SANDBOX_API_URL],
    'production' => [false, ApsConfig::PRODUCTION_CHECKOUT_URL, ApsConfig::PRODUCTION_API_URL],
]);

it('uses explicit host overrides verbatim (rtrim a trailing slash), ignoring test_mode', function (): void {
    $config = ApsConfig::fromArray([
        'test_mode' => true,
        'checkout_base_url' => 'https://custom-checkout.example.com/FortAPI/paymentPage/',
        'api_base_url' => '  https://custom-api.example.com/FortAPI/paymentApi  ',
    ]);

    expect($config->checkoutBaseUrl)->toBe('https://custom-checkout.example.com/FortAPI/paymentPage')
        ->and($config->apiBaseUrl)->toBe('https://custom-api.example.com/FortAPI/paymentApi');
});

it('falls back to the derived host when an override is blank or null', function (mixed $override): void {
    $config = ApsConfig::fromArray([
        'test_mode' => true,
        'checkout_base_url' => $override,
        'api_base_url' => $override,
    ]);

    expect($config->checkoutBaseUrl)->toBe(ApsConfig::SANDBOX_CHECKOUT_URL)
        ->and($config->apiBaseUrl)->toBe(ApsConfig::SANDBOX_API_URL);
})->with([
    'null' => [null],
    'empty' => [''],
    'whitespace' => ['   '],
]);

it('exposes the fixed APS host constants', function (): void {
    expect(ApsConfig::SANDBOX_CHECKOUT_URL)->toBe('https://sbcheckout.payfort.com/FortAPI/paymentPage')
        ->and(ApsConfig::PRODUCTION_CHECKOUT_URL)->toBe('https://checkout.payfort.com/FortAPI/paymentPage')
        ->and(ApsConfig::SANDBOX_API_URL)->toBe('https://sbpaymentservices.payfort.com/FortAPI/paymentApi')
        ->and(ApsConfig::PRODUCTION_API_URL)->toBe('https://paymentservices.payfort.com/FortAPI/paymentApi');
});

// ── sha_type validation — the ONE resolve-time throw (design §0.11) ─────────────

it('defaults sha_type to sha256 when absent or blank', function (mixed $given): void {
    expect(ApsConfig::fromArray(['sha_type' => $given])->shaType)->toBe('sha256');
})->with([
    'absent' => [null],
    'empty' => [''],
    'whitespace' => ['   '],
]);

it('lower-cases and accepts the supported sha types', function (string $given, string $expected): void {
    expect(ApsConfig::fromArray(['sha_type' => $given])->shaType)->toBe($expected);
})->with([
    'sha256' => ['sha256', 'sha256'],
    'SHA256 upper' => ['SHA256', 'sha256'],
    'sha512' => ['sha512', 'sha512'],
    'Sha512 mixed' => ['Sha512', 'sha512'],
]);

it('throws loud (GatewayConfigurationException) on an unsupported sha_type', function (string $given): void {
    ApsConfig::fromArray(['sha_type' => $given]);
})->with(['md5', 'sha1', 'hmac-sha256', 'sha384', 'nonsense'])
    ->throws(GatewayConfigurationException::class);

it('names the offending sha_type and the supported set in the thrown message', function (): void {
    try {
        ApsConfig::fromArray(['sha_type' => 'md5']);
        test()->fail('expected GatewayConfigurationException');
    } catch (GatewayConfigurationException $e) {
        expect($e->getMessage())->toContain('md5')
            ->and($e->getMessage())->toContain('sha256')
            ->and($e->getMessage())->toContain('sha512')
            ->and($e->context())->toMatchArray(['gateway' => 'aps', 'sha_type' => 'md5']);
    }
});

it('exposes the supported sha types and default currencies as constants', function (): void {
    expect(ApsConfig::SUPPORTED_SHA_TYPES)->toBe(['sha256', 'sha512'])
        ->and(ApsConfig::DEFAULT_CURRENCIES)->toBe(['AED', 'SAR', 'EGP', 'USD']);
});

// ── Currency allow-list (design §7) ────────────────────────────────────────────

it('falls back to the default currency allow-list when currencies is absent, non-array, or empty', function (mixed $given): void {
    expect(ApsConfig::fromArray(['currencies' => $given])->currencies)->toBe(['AED', 'SAR', 'EGP', 'USD']);
})->with([
    'empty list' => [[]],
    'null' => [null],
    'non-array string' => ['AED'],
    'list of only blanks' => [['', '   ']],
]);

it('normalizes configured currencies to uppercase, drops blanks, and de-dupes', function (): void {
    $config = ApsConfig::fromArray(['currencies' => ['aed', 'Sar', 'SAR', '', 'egp']]);

    expect($config->currencies)->toBe(['AED', 'SAR', 'EGP']);
});

it('answers allowsCurrency case-insensitively against the configured list', function (): void {
    $config = ApsConfig::fromArray(['currencies' => ['AED', 'SAR']]);

    expect($config->allowsCurrency('AED'))->toBeTrue()
        ->and($config->allowsCurrency('aed'))->toBeTrue()
        ->and($config->allowsCurrency('sar'))->toBeTrue()
        ->and($config->allowsCurrency('EGP'))->toBeFalse()
        ->and($config->allowsCurrency('USD'))->toBeFalse();
});

// ── Coercions ─────────────────────────────────────────────────────────────────

it('coerces string credentials, a string timeout, and a non-array defaults block', function (): void {
    expect(ApsConfig::fromArray(['access_code' => 12345])->accessCode)->toBe('12345')
        ->and(ApsConfig::fromArray(['timeout' => '60'])->timeout)->toBe(60)
        ->and(ApsConfig::fromArray(['defaults' => 'nope'])->defaults)->toBe([])
        ->and(ApsConfig::fromArray(['defaults' => null])->defaults)->toBe([]);
});

it('defaults language to en and lower-cases a configured language', function (): void {
    expect(ApsConfig::fromArray([])->language)->toBe('en')
        ->and(ApsConfig::fromArray(['language' => 'AR'])->language)->toBe('ar')
        ->and(ApsConfig::fromArray(['language' => '  En  '])->language)->toBe('en');
});
