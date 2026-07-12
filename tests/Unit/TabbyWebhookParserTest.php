<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\Tabby\TabbyConfig;
use Gulf\Payments\Gateways\Tabby\TabbyStatusMapper;
use Gulf\Payments\Gateways\Tabby\TabbyWebhookParser;

const TABBY_PARSER_SECRET = 'tabby_parser_secret_value_000001';
const TABBY_PARSER_PAYMENT_ID = 'a1b2c3d4-0000-0000-0000-000000000001';

function tabbyParser(string $secret = TABBY_PARSER_SECRET): TabbyWebhookParser
{
    $config = TabbyConfig::fromArray([
        'secret_key' => 'sk_test_parser',
        'merchant_code' => 'ae_store',
        'webhook_secret' => $secret,
    ]);

    return new TabbyWebhookParser($config, new TabbyStatusMapper);
}

/**
 * The static shared-secret header, Laravel-shaped (lower-cased key, array-wrapped value).
 *
 * @return array<string, list<string>>
 */
function tabbyWebhookHeaders(string $value = TABBY_PARSER_SECRET): array
{
    return ['x-tabby-webhook-secret' => [$value]];
}

/**
 * A payment-object webhook payload (the payload IS the payment object — no event field).
 *
 * @param  array<string, mixed>  $overrides
 */
function tabbyPaymentPayload(array $overrides = []): string
{
    return (string) json_encode(array_merge([
        'id' => TABBY_PARSER_PAYMENT_ID,
        'status' => 'authorized',
        'amount' => '300.00',
        'currency' => 'SAR',
        'created_at' => '2026-01-01T00:00:00Z',
        'order' => ['reference_id' => 'order-9'],
    ], $overrides));
}

it('verifies the static header BEFORE parsing (fail-closed empty secret)', function (): void {
    $parser = tabbyParser('');

    expect(fn () => $parser->fromWebhook(tabbyPaymentPayload(), tabbyWebhookHeaders()))
        ->toThrow(WebhookSignatureException::class, 'missing_webhook_secret');
});

it('rejects a missing static header', function (): void {
    expect(fn () => tabbyParser()->fromWebhook(tabbyPaymentPayload(), ['content-type' => ['application/json']]))
        ->toThrow(WebhookSignatureException::class, 'missing_signature');
});

it('rejects a mismatched static header value', function (): void {
    expect(fn () => tabbyParser()->fromWebhook(tabbyPaymentPayload(), tabbyWebhookHeaders('forged')))
        ->toThrow(WebhookSignatureException::class, 'signature_mismatch');
});

it('rejects a non-JSON / non-array payload as invalid_payload', function (): void {
    expect(fn () => tabbyParser()->fromWebhook('not json', tabbyWebhookHeaders()))
        ->toThrow(WebhookSignatureException::class, 'invalid_payload');
});

it('rejects a payload with no non-empty id as invalid_payload', function (): void {
    $payload = (string) json_encode(['status' => 'authorized']);

    expect(fn () => tabbyParser()->fromWebhook($payload, tabbyWebhookHeaders()))
        ->toThrow(WebhookSignatureException::class, 'invalid_payload');
});

it('200-ignores a created webhook (returns null)', function (): void {
    $event = tabbyParser()->fromWebhook(tabbyPaymentPayload(['status' => 'created']), tabbyWebhookHeaders());

    expect($event)->toBeNull();
});

it('normalizes an authorized webhook to RequiresCapture with the payment.id reference and no alternates', function (): void {
    $event = tabbyParser()->fromWebhook(tabbyPaymentPayload(), tabbyWebhookHeaders());

    expect($event)->toBeInstanceOf(NormalizedEvent::class);
    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::RequiresCapture)
        ->and($event->gatewayReference)->toBe(TABBY_PARSER_PAYMENT_ID)
        ->and($event->type)->toBe('tabby.payment_updated')
        ->and($event->alternateReferences)->toBe([])
        ->and($event->connectedAccountId)->toBeNull()
        // authorized rides gateway-grade Money (whole-payload static-header integrity).
        ->and($event->amountAuthorized?->minorUnits())->toBe(30000)
        ->and($event->amountAuthorized?->currency())->toBe('SAR')
        ->and($event->amountCaptured)->toBeNull()
        ->and($event->amountRefunded)->toBeNull();
});

it('normalizes a CLOSED full-capture webhook to Succeeded with the cumulative captured amount', function (): void {
    $payload = tabbyPaymentPayload([
        'status' => 'closed',
        'closed_at' => '2026-01-01T00:05:00Z',
        'captures' => [['id' => 'cap_1', 'amount' => '300.00']],
    ]);

    $event = tabbyParser()->fromWebhook($payload, tabbyWebhookHeaders());

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->amountCaptured?->minorUnits())->toBe(30000)
        ->and($event->amountAuthorized)->toBeNull()
        // occurredAt prefers closed_at over created_at.
        ->and($event->occurredAt->format('H:i'))->toBe('00:05');
});

it('sums multiple partial captures into the cumulative captured amount', function (): void {
    $payload = tabbyPaymentPayload([
        'status' => 'closed',
        'closed_at' => '2026-01-01T00:05:00Z',
        'captures' => [['amount' => '100.00'], ['amount' => '200.00']],
    ]);

    $event = tabbyParser()->fromWebhook($payload, tabbyWebhookHeaders());

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->amountCaptured?->minorUnits())->toBe(30000);
});

it('normalizes a CLOSED zero-capture webhook to Canceled', function (): void {
    $payload = tabbyPaymentPayload(['status' => 'closed', 'closed_at' => '2026-01-01T00:05:00Z']);

    $event = tabbyParser()->fromWebhook($payload, tabbyWebhookHeaders());

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Canceled)
        ->and($event->amountCaptured)->toBeNull()
        ->and($event->amountRefunded)->toBeNull();
});

it('normalizes a CLOSED refunded webhook to Refunded with the cumulative refunded amount', function (): void {
    $payload = tabbyPaymentPayload([
        'status' => 'closed',
        'closed_at' => '2026-01-01T00:05:00Z',
        'captures' => [['amount' => '300.00']],
        'refunds' => [['amount' => '50.00'], ['amount' => '25.00']],
    ]);

    $event = tabbyParser()->fromWebhook($payload, tabbyWebhookHeaders());

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->amountRefunded?->minorUnits())->toBe(7500)
        ->and($event->amountCaptured)->toBeNull();
});

it('maps rejected → Failed and expired → Expired', function (string $status, PaymentStatus $expected): void {
    $event = tabbyParser()->fromWebhook(tabbyPaymentPayload(['status' => $status]), tabbyWebhookHeaders());

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe($expected);
})->with([
    'rejected' => ['rejected', PaymentStatus::Failed],
    'expired' => ['expired', PaymentStatus::Expired],
]);

it('falls occurredAt back to created_at then now-UTC', function (): void {
    // closed_at absent → created_at.
    $withCreated = tabbyParser()->fromWebhook(tabbyPaymentPayload(), tabbyWebhookHeaders());
    /** @var NormalizedEvent $withCreated */
    expect($withCreated->occurredAt->format('Y-m-d'))->toBe('2026-01-01');

    // both absent → now (roughly).
    $payload = tabbyPaymentPayload(['created_at' => null]);
    $withNow = tabbyParser()->fromWebhook($payload, tabbyWebhookHeaders());
    /** @var NormalizedEvent $withNow */
    expect($withNow->occurredAt->getTimestamp())->toBeGreaterThan(time() - 5);
});

it('is deterministic — identical bytes twice yield the identical eventId', function (): void {
    $payload = tabbyPaymentPayload();
    $headers = tabbyWebhookHeaders();

    $first = tabbyParser()->fromWebhook($payload, $headers);
    $second = tabbyParser()->fromWebhook($payload, $headers);

    /** @var NormalizedEvent $first */
    /** @var NormalizedEvent $second */
    expect($first->eventId)->toBe($second->eventId);
});

it('gives two distinct partial refunds (different cumulative) distinct eventIds', function (): void {
    $base = ['status' => 'closed', 'closed_at' => '2026-01-01T00:05:00Z', 'captures' => [['amount' => '300.00']]];

    $first = tabbyParser()->fromWebhook(
        tabbyPaymentPayload($base + ['refunds' => [['amount' => '50.00']]]),
        tabbyWebhookHeaders(),
    );
    $second = tabbyParser()->fromWebhook(
        tabbyPaymentPayload($base + ['refunds' => [['amount' => '50.00'], ['amount' => '25.00']]]),
        tabbyWebhookHeaders(),
    );

    /** @var NormalizedEvent $first */
    /** @var NormalizedEvent $second */
    expect($first->eventId)->not->toBe($second->eventId);
});

it('collapses fromRetrieve onto the webhook dedupe slot for the same transition', function (): void {
    // The webhook (lowercase status) and the retrieve (UPPERCASE) of the SAME authorized
    // payment must synthesize the IDENTICAL eventId (single-axis + fixed sentinel).
    $webhook = tabbyParser()->fromWebhook(tabbyPaymentPayload(), tabbyWebhookHeaders());

    $retrieve = tabbyParser()->fromRetrieve([
        'id' => TABBY_PARSER_PAYMENT_ID,
        'status' => 'AUTHORIZED',   // REST casing
        'amount' => '300.00',
        'currency' => 'SAR',
        'created_at' => '2026-01-01T00:00:00Z',
    ]);

    /** @var NormalizedEvent $webhook */
    /** @var NormalizedEvent $retrieve */
    expect($retrieve->eventId)->toBe($webhook->eventId)
        ->and($retrieve->gatewayReference)->toBe($webhook->gatewayReference)
        ->and($retrieve->status)->toBe(PaymentStatus::RequiresCapture);
});

it('200-ignores a created retrieve (returns null)', function (): void {
    $event = tabbyParser()->fromRetrieve(['id' => TABBY_PARSER_PAYMENT_ID, 'status' => 'CREATED']);

    expect($event)->toBeNull();
});
