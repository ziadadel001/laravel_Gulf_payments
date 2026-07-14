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
 * Paymob child-callback corroboration — Layer 2 (DESIGN §10c). parent_transaction
 * is NOT HMAC-covered, so a genuinely-signed refund/void/capture child callback
 * could re-point the canonical reference at an unrelated payment row. parseWebhook
 * corroborates the unsigned pointer against Paymob's authoritative record (fetched
 * by the SIGNED child id) and cross-checks the resolved order.id against the
 * callback's SIGNED order_id.
 *
 * Every callback here is a GENUINELY-signed PaymobHmac fixture (never a hand-pasted
 * signature) and every network call is faked — no live Paymob.
 */
const PMCC_HMAC = 'paymob_childcross_hmac_secret_001';
const PMCC_CHILD_ID = '900001';
const PMCC_PARENT_ID = '192036465';
const PMCC_ORDER_ID = '265715202';

/**
 * Build the driver with the given api_key (null => the legacy inquiry credential
 * is unconfigured, so Layer 2 must skip + warn).
 */
function makePaymobChildDriver(?string $apiKey): PaymobGateway
{
    $config = new PaymobConfig(
        secretKey: 'sk_test_childcross',
        publicKey: 'pk_test_childcross',
        apiKey: $apiKey,
        hmacSecret: PMCC_HMAC,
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
 * A signed refund CHILD webhook body: has_parent_transaction true, its own obj.id,
 * a parent_transaction pointer (UNSIGNED), and a SIGNED order.id.
 *
 * @param  array<string, mixed>  $over  Shallow overrides on the obj node.
 */
function paymobChildWebhookBody(array $over = []): string
{
    $obj = array_replace([
        'id' => (int) PMCC_CHILD_ID,
        'pending' => false,
        'amount_cents' => 4000,
        'success' => true,
        'is_auth' => false,
        'is_capture' => false,
        'is_standalone_payment' => false,
        'is_voided' => false,
        'is_refunded' => true,
        'is_3d_secure' => true,
        'integration_id' => 4097558,
        'has_parent_transaction' => true,
        'error_occured' => false,
        'owner' => 302852,
        'created_at' => '2024-06-13T11:33:44.592345',
        'currency' => 'EGP',
        'refunded_amount_cents' => 1000,
        'source_data' => ['pan' => '2346', 'type' => 'card', 'sub_type' => 'MasterCard'],
        'order' => ['id' => (int) PMCC_ORDER_ID, 'merchant_order_id' => 'childcross'],
        'parent_transaction' => (int) PMCC_PARENT_ID,
    ], $over);

    $hmac = (new PaymobHmac(PMCC_HMAC))->signWebhook($obj);

    return (string) json_encode(['type' => 'TRANSACTION', 'obj' => $obj, 'hmac' => $hmac]);
}

/**
 * Fake the legacy auth-token mint + the authoritative child-transaction inquiry.
 *
 * @param  array<string, mixed>  $authoritative  The record Paymob returns for the child id.
 */
function fakePaymobChildInquiry(array $authoritative): void
{
    Http::fake([
        '*/api/auth/tokens' => Http::response(['token' => 'legacy-token-childcross'], 200),
        '*/api/acceptance/transactions/*' => Http::response($authoritative, 200),
    ]);
}

/** The authoritative record whose parent + order.id MATCH the callback. */
function paymobMatchingAuthoritative(): array
{
    return [
        'id' => (int) PMCC_CHILD_ID,
        'parent_transaction' => (int) PMCC_PARENT_ID,
        'has_parent_transaction' => true,
        'order' => ['id' => (int) PMCC_ORDER_ID],
    ];
}

it('proceeds when the authoritative parent + order corroborate the signed child callback', function (): void {
    fakePaymobChildInquiry(paymobMatchingAuthoritative());

    $event = makePaymobChildDriver('legacy_key')->parseWebhook(paymobChildWebhookBody(), []);

    // Canonical reference normalizes to the PARENT (the original payment row).
    expect($event->gatewayReference)->toBe(PMCC_PARENT_ID)
        ->and($event->status)->toBe(PaymentStatus::Refunded);

    // The corroboration inquiry was fired against the SIGNED child id.
    Http::assertSent(fn ($r): bool => str_contains($r->url(), '/api/acceptance/transactions/'.PMCC_CHILD_ID));
});

it('recovers a mid-inquiry 401 by force-refreshing the legacy token and retrying the corroboration ONCE', function (): void {
    // The gateway-level 401 → token(forceRefresh) → retry wiring (bearerGet) guards this
    // security-critical authoritative fetch; without it an expired legacy token would make the
    // corroboration see an empty parent/order and throw a FALSE child_parent_mismatch.
    Http::fake([
        // Two mints: the initial (stale) token, then the force-refreshed one after the 401.
        '*/api/auth/tokens' => Http::sequence()
            ->push(['token' => 'legacy-stale'], 200)
            ->push(['token' => 'legacy-fresh'], 200),
        // The authoritative child inquiry: 401 (expired token) then 200 (refreshed token).
        '*/api/acceptance/transactions/*' => Http::sequence()
            ->push(['message' => 'unauthorized'], 401)
            ->push(paymobMatchingAuthoritative(), 200),
    ]);

    $event = makePaymobChildDriver('legacy_key')->parseWebhook(paymobChildWebhookBody(), []);

    // The refreshed retry corroborated cleanly — NO false child_parent_mismatch.
    expect($event->gatewayReference)->toBe(PMCC_PARENT_ID)
        ->and($event->status)->toBe(PaymentStatus::Refunded);

    // The retried inquiry carried the FRESH bearer token.
    Http::assertSent(fn ($r): bool => str_contains($r->url(), '/api/acceptance/transactions/')
        && ($r->header('Authorization')[0] ?? '') === 'Bearer legacy-fresh');
});

it('rejects a child callback whose authoritative parent does NOT match the pointer', function (): void {
    fakePaymobChildInquiry([
        'id' => (int) PMCC_CHILD_ID,
        'parent_transaction' => 111111111, // a DIFFERENT parent — tampered pointer
        'order' => ['id' => (int) PMCC_ORDER_ID],
    ]);

    expect(fn () => makePaymobChildDriver('legacy_key')->parseWebhook(paymobChildWebhookBody(), []))
        ->toThrow(WebhookSignatureException::class);
});

it('rejects a child callback whose authoritative order.id does NOT match the signed order_id', function (): void {
    fakePaymobChildInquiry([
        'id' => (int) PMCC_CHILD_ID,
        'parent_transaction' => (int) PMCC_PARENT_ID,
        'order' => ['id' => 999999999], // authoritative order disagrees with the signed one
    ]);

    expect(fn () => makePaymobChildDriver('legacy_key')->parseWebhook(paymobChildWebhookBody(), []))
        ->toThrow(WebhookSignatureException::class);
});

it('skips the cross-check and warns when PAYMOB_API_KEY is unconfigured (api_key-optional contract)', function (): void {
    Log::spy();
    // No inquiry fake needed — the cross-check must be skipped entirely.
    Http::fake([
        '*/api/acceptance/transactions/*' => Http::response(['should' => 'never be called'], 500),
    ]);

    $event = makePaymobChildDriver(null)->parseWebhook(paymobChildWebhookBody(), []);

    expect($event->gatewayReference)->toBe(PMCC_PARENT_ID)
        ->and($event->status)->toBe(PaymentStatus::Refunded);

    // The residual-trust warning is emitted, and NO inquiry was attempted.
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => $message === 'payments.webhook.paymob_child_parent_unverified')
        ->once();
    Http::assertNothingSent();
});

it('does NOT corroborate (or inquire) for a normal non-child payment webhook', function (): void {
    Http::fake([
        '*/api/acceptance/transactions/*' => Http::response(['should' => 'never be called'], 500),
    ]);

    $event = makePaymobChildDriver('legacy_key')->parseWebhook(
        paymobChildWebhookBody([
            'has_parent_transaction' => false,
            'parent_transaction' => null,
            'is_refunded' => false,
            'id' => (int) PMCC_PARENT_ID,
        ]),
        [],
    );

    expect($event->gatewayReference)->toBe(PMCC_PARENT_ID)
        ->and($event->status)->toBe(PaymentStatus::Succeeded);

    Http::assertNothingSent();
});
