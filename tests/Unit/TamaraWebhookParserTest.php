<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\Tamara\TamaraConfig;
use Gulf\Payments\Gateways\Tamara\TamaraJwtVerifier;
use Gulf\Payments\Gateways\Tamara\TamaraStatusMapper;
use Gulf\Payments\Gateways\Tamara\TamaraWebhookParser;

const TAMARA_PARSER_SECRET = 'tamara-parser-notification-token-000001';
const TAMARA_PARSER_ORDER_ID = 'ord_a1b2c3d4-0000-4000-8000-000000000001';

function tamaraParser(string $secret = TAMARA_PARSER_SECRET): TamaraWebhookParser
{
    $config = TamaraConfig::fromArray([
        'api_token' => 'tamara_api_parser',
        'notification_token' => $secret,
    ]);

    return new TamaraWebhookParser($config, new TamaraStatusMapper);
}

/**
 * A genuinely-signed tamaraToken bearer header (Laravel-shaped: lower-cased key,
 * array-wrapped value), signed with the SAME notification token the parser verifies.
 *
 * @param  array<string, mixed>  $claims
 * @return array<string, list<string>>
 */
function tamaraSignedHeaders(array $claims = [], string $secret = TAMARA_PARSER_SECRET): array
{
    $token = (new TamaraJwtVerifier($secret))->sign($claims);

    return ['authorization' => ['Bearer '.$token]];
}

/**
 * The webhook SIGNAL body: {order_id, event_type, data: []}. Its data[] amounts are
 * documented-untrustworthy — the parser resolves ONLY order_id from it (the retrieved
 * order is the truth source), so the numbers here MUST NOT surface on the event.
 *
 * @param  array<string, mixed>  $overrides
 */
function tamaraWebhookBody(array $overrides = []): string
{
    return (string) json_encode(array_merge([
        'order_id' => TAMARA_PARSER_ORDER_ID,
        'order_reference_id' => 'ref-9',
        'event_type' => 'order_approved',
        // Poisoned amounts — the parser must ignore data[] entirely.
        'data' => ['captured_amount' => ['amount' => '999999.00', 'currency' => 'SAR']],
    ], $overrides));
}

/**
 * A retrieved Tamara order object (GET /orders/{id}) — the authoritative shape fromOrder()
 * normalizes.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function tamaraOrder(array $overrides = []): array
{
    return array_merge([
        'order_id' => TAMARA_PARSER_ORDER_ID,
        'status' => 'authorised',
        'total_amount' => ['amount' => '300.00', 'currency' => 'SAR'],
        'updated_at' => '2026-01-01T00:05:00Z',
        'created_at' => '2026-01-01T00:00:00Z',
    ], $overrides);
}

// --- resolveWebhookOrderId: verify BEFORE any retrieve ------------------------------

it('verifies the tamaraToken JWT and resolves order_id from the claim first', function (): void {
    $orderId = tamaraParser()->resolveWebhookOrderId(
        tamaraWebhookBody(),
        tamaraSignedHeaders(['order_id' => 'ord_from_claim']),
    );

    // claims['order_id'] wins over the body's order_id (both are only the GET key).
    expect($orderId)->toBe('ord_from_claim');
});

it('falls back to the body order_id when the JWT carries no order_id claim', function (): void {
    $orderId = tamaraParser()->resolveWebhookOrderId(
        tamaraWebhookBody(),
        tamaraSignedHeaders(['event_type' => 'order_approved']),
    );

    expect($orderId)->toBe(TAMARA_PARSER_ORDER_ID);
});

it('fails CLOSED on an empty configured notification token (missing_webhook_secret)', function (): void {
    expect(fn () => tamaraParser('')->resolveWebhookOrderId(tamaraWebhookBody(), tamaraSignedHeaders([], '')))
        ->toThrow(WebhookSignatureException::class, 'missing_webhook_secret');
});

it('rejects a delivery with no Authorization header (missing_signature)', function (): void {
    expect(fn () => tamaraParser()->resolveWebhookOrderId(tamaraWebhookBody(), ['content-type' => ['application/json']]))
        ->toThrow(WebhookSignatureException::class, 'missing_signature');
});

it('rejects a tamaraToken signed with a different secret (signature_mismatch)', function (): void {
    $forgedHeaders = tamaraSignedHeaders(['order_id' => TAMARA_PARSER_ORDER_ID], 'a-totally-different-secret');

    expect(fn () => tamaraParser()->resolveWebhookOrderId(tamaraWebhookBody(), $forgedHeaders))
        ->toThrow(WebhookSignatureException::class, 'signature_mismatch');
});

it('rejects the alg:none bypass before resolving order_id (unexpected_alg)', function (): void {
    $b64 = static fn (string $d): string => rtrim(strtr(base64_encode($d), '+/', '-_'), '=');
    $h64 = $b64((string) json_encode(['alg' => 'none', 'typ' => 'JWT']));
    $p64 = $b64((string) json_encode(['order_id' => 'forged']));
    $token = $h64.'.'.$p64.'.';

    expect(fn () => tamaraParser()->resolveWebhookOrderId(tamaraWebhookBody(), ['authorization' => ['Bearer '.$token]]))
        ->toThrow(WebhookSignatureException::class, 'unexpected_alg');
});

it('throws missing_order_id when neither the claim nor the body carries one', function (): void {
    $body = (string) json_encode(['event_type' => 'order_approved']);

    expect(fn () => tamaraParser()->resolveWebhookOrderId($body, tamaraSignedHeaders(['event_type' => 'x'])))
        ->toThrow(WebhookSignatureException::class, 'missing_order_id');
});

// --- fromOrder: the single normalize owner -----------------------------------------

it('200-ignores a still-`new` order (returns null)', function (): void {
    expect(tamaraParser()->fromOrder(tamaraOrder(['status' => 'new'])))->toBeNull();
});

it('normalizes an authorised order to RequiresCapture, single-axis, no alternates', function (): void {
    $event = tamaraParser()->fromOrder(tamaraOrder());

    expect($event)->toBeInstanceOf(NormalizedEvent::class);
    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::RequiresCapture)
        ->and($event->gatewayReference)->toBe(TAMARA_PARSER_ORDER_ID)
        ->and($event->type)->toBe('tamara.order_updated')
        ->and($event->alternateReferences)->toBe([])
        ->and($event->connectedAccountId)->toBeNull()
        // amountAuthorized = total − canceled = 300.00 (from the ORDER, not data[]).
        ->and($event->amountAuthorized?->minorUnits())->toBe(30000)
        ->and($event->amountAuthorized?->currency())->toBe('SAR')
        ->and($event->amountCaptured)->toBeNull()
        ->and($event->amountRefunded)->toBeNull();
});

it('reads cumulative money from the retrieved ORDER, never the webhook data[]', function (): void {
    // The poisoned data[] carries 999999.00; the order carries the truth (150.00 captured).
    $event = tamaraParser()->fromOrder(tamaraOrder([
        'status' => 'partially_captured',
        'captured_amount' => ['amount' => '150.00', 'currency' => 'SAR'],
    ]));

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::RequiresCapture)
        ->and($event->amountCaptured?->minorUnits())->toBe(15000);
});

it('normalizes a fully_captured order to Succeeded with the cumulative captured total', function (): void {
    $event = tamaraParser()->fromOrder(tamaraOrder([
        'status' => 'fully_captured',
        'captured_amount' => ['amount' => '300.00', 'currency' => 'SAR'],
    ]));

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->amountCaptured?->minorUnits())->toBe(30000)
        ->and($event->amountAuthorized)->toBeNull();
});

it('maps declined → Failed and the 72h approved-expiry → Expired', function (string $status, PaymentStatus $expected): void {
    $event = tamaraParser()->fromOrder(tamaraOrder(['status' => $status]));

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe($expected);
})->with([
    'declined' => ['declined', PaymentStatus::Failed],
    'expired' => ['expired', PaymentStatus::Expired],
]);

it('is deterministic — the fixed sentinel yields the identical eventId twice', function (): void {
    $order = tamaraOrder();

    $first = tamaraParser()->fromOrder($order);
    $second = tamaraParser()->fromOrder($order);

    /** @var NormalizedEvent $first */
    /** @var NormalizedEvent $second */
    expect($first->eventId)->toBe($second->eventId);
});

it('gives approved and authorised DISTINCT eventId slots (two real transitions)', function (): void {
    $approved = tamaraParser()->fromOrder(tamaraOrder(['status' => 'approved']));
    $authorised = tamaraParser()->fromOrder(tamaraOrder(['status' => 'authorised']));

    /** @var NormalizedEvent $approved */
    /** @var NormalizedEvent $authorised */
    expect($approved->eventId)->not->toBe($authorised->eventId);
});

it('gives two distinct partial captures (different cumulative) distinct eventIds', function (): void {
    $first = tamaraParser()->fromOrder(tamaraOrder([
        'status' => 'partially_captured',
        'captured_amount' => ['amount' => '100.00', 'currency' => 'SAR'],
    ]));
    $second = tamaraParser()->fromOrder(tamaraOrder([
        'status' => 'partially_captured',
        'captured_amount' => ['amount' => '200.00', 'currency' => 'SAR'],
    ]));

    /** @var NormalizedEvent $first */
    /** @var NormalizedEvent $second */
    expect($first->eventId)->not->toBe($second->eventId);
});

it('falls occurredAt back from updated_at to created_at to now-UTC', function (): void {
    $withUpdated = tamaraParser()->fromOrder(tamaraOrder());
    /** @var NormalizedEvent $withUpdated */
    expect($withUpdated->occurredAt->format('H:i'))->toBe('00:05');

    $withCreated = tamaraParser()->fromOrder(tamaraOrder(['updated_at' => null]));
    /** @var NormalizedEvent $withCreated */
    expect($withCreated->occurredAt->format('Y-m-d'))->toBe('2026-01-01');

    $withNow = tamaraParser()->fromOrder(tamaraOrder(['updated_at' => null, 'created_at' => null]));
    /** @var NormalizedEvent $withNow */
    expect($withNow->occurredAt->getTimestamp())->toBeGreaterThan(time() - 5);
});
