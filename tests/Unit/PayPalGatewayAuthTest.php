<?php

declare(strict_types=1);

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Gateways\PayPal\PayPalConfig;
use Gulf\Payments\Gateways\PayPal\PayPalErrorMapper;
use Gulf\Payments\Gateways\PayPal\PayPalGateway;
use Gulf\Payments\Gateways\PayPal\PayPalStatusMapper;
use Gulf\Payments\Gateways\PayPal\PayPalTokenProvider;
use Gulf\Payments\Gateways\PayPal\PayPalWebhookParser;
use Gulf\Payments\Gateways\PayPal\PayPalWebhookVerifier;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Http;

/**
 * v2.11.0 (PayPal) — the sendAuthed() 401-refresh-retry discipline (design §1.3): every
 * authenticated business call attaches a Bearer token; a mid-TTL 401 re-mints ONCE with a
 * force-refreshed token, and a second 401 is a credential config error. Driven through
 * retrieve() (the simplest authed GET). Distinct const/function names (Pest single-process).
 */
function paypalAuthGateway(): PayPalGateway
{
    $config = PayPalConfig::fromArray([
        'client_id' => 'id', 'client_secret' => 'sec',
        'webhook_id' => 'WH', 'base_url' => 'https://api-m.sandbox.paypal.com',
    ]);
    $cache = app(CacheRepository::class);
    $tokens = new PayPalTokenProvider($config, $cache);
    $status = new PayPalStatusMapper;

    return new PayPalGateway(
        $config,
        $tokens,
        $status,
        new PayPalErrorMapper,
        new PayPalWebhookParser($status),
        new PayPalWebhookVerifier($config, $cache, $tokens),
    );
}

function paypalAuthOrder(): array
{
    return [
        'id' => 'ORDER-AUTH-1',
        'intent' => 'CAPTURE',
        'status' => 'COMPLETED',
        'purchase_units' => [[
            'amount' => ['currency_code' => 'USD', 'value' => '40.00'],
            'payments' => ['captures' => [['id' => 'CAP-1', 'status' => 'COMPLETED', 'amount' => ['currency_code' => 'USD', 'value' => '40.00']]]],
        ]],
    ];
}

it('recovers from a mid-TTL 401 by force-refreshing the token and retrying the call ONCE', function (): void {
    Http::fake([
        // Two mints: the initial token(), then the forceRefresh after the 401.
        '*/v1/oauth2/token' => Http::sequence()
            ->push(['access_token' => 'tok_stale', 'expires_in' => 3600], 200)
            ->push(['access_token' => 'tok_fresh', 'expires_in' => 3600], 200),
        // The order GET: 401 with the stale token, then 200 on the refreshed retry.
        '*/v2/checkout/orders/*' => Http::sequence()
            ->push(['error' => 'invalid_token'], 401)
            ->push(paypalAuthOrder(), 200),
    ]);

    $response = paypalAuthGateway()->retrieve('ORDER-AUTH-1');

    expect($response->status())->toBe(PaymentStatus::Succeeded)
        ->and($response->amountCaptured()?->minorUnits())->toBe(4000);

    // Both the second (force-refreshed) mint AND the retried GET happened.
    Http::assertSent(fn ($r): bool => str_contains($r->url(), '/v2/checkout/orders/')
        && ($r->header('Authorization')[0] ?? '') === 'Bearer tok_fresh');
});

it('surfaces a SECOND 401 as a credential GatewayConfigurationException (no infinite retry)', function (): void {
    Http::fake([
        '*/v1/oauth2/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600], 200),
        '*/v2/checkout/orders/*' => Http::response(['error' => 'invalid_token'], 401),   // always 401
    ]);

    expect(fn () => paypalAuthGateway()->retrieve('ORDER-AUTH-1'))
        ->toThrow(GatewayConfigurationException::class, 'rejected the OAuth token twice');
});
