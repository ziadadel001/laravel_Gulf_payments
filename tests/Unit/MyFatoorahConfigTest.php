<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahConfig;

it('applies the ratified defaults for an empty config block', function () {
    $config = MyFatoorahConfig::fromArray([]);

    expect($config->apiToken)->toBe('')
        ->and($config->webhookSecret)->toBe('')
        // The shipped default is the SANDBOX host (apitest) — a merchant must
        // consciously set a live per-country host.
        ->and($config->baseUrl)->toBe('https://apitest.myfatoorah.com')
        ->and($config->timeout)->toBe(30);
});

it('reads every configured field', function () {
    $config = MyFatoorahConfig::fromArray([
        'api_token' => 'SK_KWT_test_token',
        'webhook_secret' => 'wh_secret_shhh',
        'base_url' => 'https://api-sa.myfatoorah.com',
        'timeout' => 45,
    ]);

    expect($config->apiToken)->toBe('SK_KWT_test_token')
        ->and($config->webhookSecret)->toBe('wh_secret_shhh')
        ->and($config->baseUrl)->toBe('https://api-sa.myfatoorah.com')
        ->and($config->timeout)->toBe(45);
});

it('normalizes each per-country base URL by trimming the trailing slash', function (string $given, string $expected) {
    expect(MyFatoorahConfig::fromArray(['base_url' => $given])->baseUrl)->toBe($expected);
})->with([
    'sandbox' => ['https://apitest.myfatoorah.com/', 'https://apitest.myfatoorah.com'],
    'kwt/bhr/jor/omn' => ['https://api.myfatoorah.com/', 'https://api.myfatoorah.com'],
    'uae' => ['https://api-ae.myfatoorah.com', 'https://api-ae.myfatoorah.com'],
    'ksa' => ['https://api-sa.myfatoorah.com/', 'https://api-sa.myfatoorah.com'],
    'qat' => ['https://api-qa.myfatoorah.com/', 'https://api-qa.myfatoorah.com'],
    'egy' => ['https://api-eg.myfatoorah.com/', 'https://api-eg.myfatoorah.com'],
]);

it('falls back to the sandbox base URL when base_url is blank or null', function () {
    expect(MyFatoorahConfig::fromArray(['base_url' => ''])->baseUrl)->toBe('https://apitest.myfatoorah.com')
        ->and(MyFatoorahConfig::fromArray(['base_url' => null])->baseUrl)->toBe('https://apitest.myfatoorah.com');
});

it('exposes the sandbox host as the DEFAULT_BASE_URL constant', function () {
    expect(MyFatoorahConfig::DEFAULT_BASE_URL)->toBe('https://apitest.myfatoorah.com');
});

it('coerces a string timeout to int', function () {
    expect(MyFatoorahConfig::fromArray(['timeout' => '60'])->timeout)->toBe(60);
});
