<?php

declare(strict_types=1);

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\Paymob\PaymobAuthTokenProvider;
use Gulf\Payments\Gateways\Paymob\PaymobConfig;
use Gulf\Payments\Gateways\Paymob\PaymobErrorMapper;
use Gulf\Payments\Gateways\Paymob\PaymobGateway;
use Gulf\Payments\Gateways\Paymob\PaymobHmac;
use Gulf\Payments\Gateways\Paymob\PaymobStatusMapper;
use Gulf\Payments\Gateways\Paymob\PaymobWebhookParser;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Paymob child-callback corroboration on the RETURN channel — Layer 2 (DESIGN §10c).
 *
 * The return channel commits state through the SAME transitioner as the webhook
 * (WebhookController::return -> ingest), so a genuinely-signed refund/void/capture
 * child callback REPLAYED as a browser return must be corroborated too — otherwise
 * its UNSIGNED parent_transaction could steer the transition onto an unrelated row
 * (the #3 row-steering, on the return channel). This mirrors PaymobChildCrossCheckTest
 * but drives parseReturn() (the flat GET query) instead of parseWebhook().
 *
 * Every return query here is a GENUINELY-signed PaymobHmac fixture (never a
 * hand-pasted signature) and every network call is faked — no live Paymob.
 */
const PMCCR_HMAC = 'paymob_childcross_return_hmac_secret_001';
const PMCCR_CHILD_ID = '900001';
const PMCCR_PARENT_ID = '192036465';
const PMCCR_ORDER_ID = '265715202';

/**
 * Build the driver with the given api_key (null => the legacy inquiry credential
 * is unconfigured, so Layer 2 must skip + warn).
 */
function makePaymobChildReturnDriver(?string $apiKey): PaymobGateway
{
    $config = new PaymobConfig(
        secretKey: 'sk_test_childcross_return',
        publicKey: 'pk_test_childcross_return',
        apiKey: $apiKey,
        hmacSecret: PMCCR_HMAC,
        baseUrl: 'https://accept.paymob.com',
        integrationIds: ['card' => 4097558, 'wallet' => null],
        timeout: 30,
    );
    $status = new PaymobStatusMapper;

    return new PaymobGateway(
        $config,
        $status,
        new PaymobErrorMapper,
        new PaymobWebhookParser($config, $status),
        new PaymobAuthTokenProvider($config, app(CacheRepository::class)),
    );
}

/**
 * A signed refund CHILD return query: has_parent_transaction true, its own id, a
 * parent_transaction pointer (UNSIGNED), and a SIGNED order_id. Flat, string-valued
 * (the GET-return shape).
 *
 * @param  array<string, mixed>  $over  Shallow overrides on the flat query.
 * @return array<string, mixed>
 */
function paymobChildReturnQuery(array $over = []): array
{
    $query = array_replace([
        'amount_cents' => '4000',
        'created_at' => '2024-06-13T11:33:44.592345',
        'currency' => 'EGP',
        'error_occured' => 'false',
        'has_parent_transaction' => 'true',
        'id' => PMCCR_CHILD_ID,
        'integration_id' => '4097558',
        'is_3d_secure' => 'true',
        'is_auth' => 'false',
        'is_capture' => 'false',
        'is_refunded' => 'true',
        'is_standalone_payment' => 'false',
        'is_voided' => 'false',
        'order_id' => PMCCR_ORDER_ID,
        'owner' => '302852',
        'pending' => 'false',
        'refunded_amount_cents' => '1000',
        'success' => 'true',
        'parent_transaction' => PMCCR_PARENT_ID,
    ], $over);

    $query['hmac'] = (new PaymobHmac(PMCCR_HMAC))->signReturn($query);

    return $query;
}

/**
 * Fake the legacy auth-token mint + the authoritative child-transaction inquiry.
 *
 * @param  array<string, mixed>  $authoritative  The record Paymob returns for the child id.
 */
function fakePaymobChildReturnInquiry(array $authoritative): void
{
    Http::fake([
        '*/api/auth/tokens' => Http::response(['token' => 'legacy-token-childcross-return'], 200),
        '*/api/acceptance/transactions/*' => Http::response($authoritative, 200),
    ]);
}

/** The authoritative record whose parent + order.id MATCH the callback. */
function paymobReturnMatchingAuthoritative(): array
{
    return [
        'id' => (int) PMCCR_CHILD_ID,
        'parent_transaction' => (int) PMCCR_PARENT_ID,
        'has_parent_transaction' => true,
        'order' => ['id' => (int) PMCCR_ORDER_ID],
    ];
}

it('proceeds when the authoritative parent + order corroborate the signed child return', function (): void {
    fakePaymobChildReturnInquiry(paymobReturnMatchingAuthoritative());

    $event = makePaymobChildReturnDriver('legacy_key')->parseReturn(paymobChildReturnQuery(), []);

    // Canonical reference normalizes to the PARENT (the original payment row).
    expect($event->gatewayReference)->toBe(PMCCR_PARENT_ID)
        ->and($event->status)->toBe(PaymentStatus::Refunded);

    // The corroboration inquiry was fired against the SIGNED child id.
    Http::assertSent(fn ($r): bool => str_contains($r->url(), '/api/acceptance/transactions/'.PMCCR_CHILD_ID));
});

it('rejects a child return whose authoritative parent does NOT match the pointer', function (): void {
    fakePaymobChildReturnInquiry([
        'id' => (int) PMCCR_CHILD_ID,
        'parent_transaction' => 111111111, // a DIFFERENT parent — tampered pointer
        'order' => ['id' => (int) PMCCR_ORDER_ID],
    ]);

    expect(fn () => makePaymobChildReturnDriver('legacy_key')->parseReturn(paymobChildReturnQuery(), []))
        ->toThrow(WebhookSignatureException::class);
});

it('rejects a child return whose authoritative order.id does NOT match the signed order_id', function (): void {
    fakePaymobChildReturnInquiry([
        'id' => (int) PMCCR_CHILD_ID,
        'parent_transaction' => (int) PMCCR_PARENT_ID,
        'order' => ['id' => 999999999], // authoritative order disagrees with the signed one
    ]);

    expect(fn () => makePaymobChildReturnDriver('legacy_key')->parseReturn(paymobChildReturnQuery(), []))
        ->toThrow(WebhookSignatureException::class);
});

it('skips the cross-check and warns when PAYMOB_API_KEY is unconfigured (api_key-optional contract) on the return channel', function (): void {
    Log::spy();
    // No inquiry fake needed — the cross-check must be skipped entirely.
    Http::fake([
        '*/api/acceptance/transactions/*' => Http::response(['should' => 'never be called'], 500),
    ]);

    $event = makePaymobChildReturnDriver(null)->parseReturn(paymobChildReturnQuery(), []);

    expect($event->gatewayReference)->toBe(PMCCR_PARENT_ID)
        ->and($event->status)->toBe(PaymentStatus::Refunded);

    // The residual-trust warning is emitted, and NO inquiry was attempted.
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => $message === 'payments.webhook.paymob_child_parent_unverified')
        ->once();
    Http::assertNothingSent();
});

it('does NOT corroborate (or inquire) for a normal non-child payment return', function (): void {
    Http::fake([
        '*/api/acceptance/transactions/*' => Http::response(['should' => 'never be called'], 500),
    ]);

    $event = makePaymobChildReturnDriver('legacy_key')->parseReturn(
        paymobChildReturnQuery([
            'has_parent_transaction' => 'false',
            'parent_transaction' => null,
            'is_refunded' => 'false',
            'id' => PMCCR_PARENT_ID,
        ]),
        [],
    );

    expect($event->gatewayReference)->toBe(PMCCR_PARENT_ID)
        ->and($event->status)->toBe(PaymentStatus::Succeeded);

    Http::assertNothingSent();
});
