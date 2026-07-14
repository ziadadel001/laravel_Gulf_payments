<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\Tap\TapConfig;
use Gulf\Payments\Gateways\Tap\TapHashstring;
use Gulf\Payments\Gateways\Tap\TapStatusMapper;
use Gulf\Payments\Gateways\Tap\TapWebhookParser;

const TAP_PARSER_SECRET = 'sk_test_tap_parser_secret_000001';
const TAP_PARSER_CHARGE_ID = 'chg_TAPparser00000000000001';
const TAP_PARSER_AUTH_ID = 'auth_TAPparser00000000000001';

function tapParser(string $secret = TAP_PARSER_SECRET): TapWebhookParser
{
    $config = TapConfig::fromArray(['secret_key' => $secret]);

    return new TapWebhookParser($config, new TapStatusMapper);
}

/**
 * A Tap charge/authorize object (the webhook body IS the object — no `obj` wrapper).
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function tapObject(array $overrides = []): array
{
    return array_merge([
        'id' => TAP_PARSER_CHARGE_ID,
        'amount' => '3.000',
        'currency' => 'KWD',
        'status' => 'CAPTURED',
        'reference' => ['gateway' => 'gw_1', 'payment' => 'pay_1'],
        'transaction' => ['created' => '1662544525491'],
    ], $overrides);
}

/**
 * The genuinely-signed `hashstring` header for an object (Laravel-shaped bag).
 *
 * @param  array<string, mixed>  $object
 * @return array<string, list<string>>
 */
function tapSignedHeaders(array $object, string $secret = TAP_PARSER_SECRET): array
{
    return ['hashstring' => [(new TapHashstring($secret))->sign($object)]];
}

function tapPayload(array $object): string
{
    return (string) json_encode($object);
}

it('fails CLOSED on an empty configured secret BEFORE anything else', function (): void {
    $object = tapObject();

    expect(fn () => tapParser('')->fromWebhook(tapPayload($object), tapSignedHeaders($object, 'anything')))
        ->toThrow(WebhookSignatureException::class, 'missing_webhook_secret');
});

it('rejects an absent hashstring header', function (): void {
    $object = tapObject();

    expect(fn () => tapParser()->fromWebhook(tapPayload($object), ['content-type' => ['application/json']]))
        ->toThrow(WebhookSignatureException::class, 'missing_signature');
});

it('rejects a mismatched hashstring', function (): void {
    $object = tapObject();

    expect(fn () => tapParser()->fromWebhook(tapPayload($object), ['hashstring' => ['forged-digest']]))
        ->toThrow(WebhookSignatureException::class, 'signature_mismatch');
});

it('reads the hashstring header case-insensitively', function (): void {
    $object = tapObject();
    $signed = (new TapHashstring(TAP_PARSER_SECRET))->sign($object);

    $event = tapParser()->fromWebhook(tapPayload($object), ['HashString' => [$signed]]);

    expect($event)->toBeInstanceOf(NormalizedEvent::class);
});

it('rejects a non-JSON payload and a payload with no id as invalid_payload', function (): void {
    expect(fn () => tapParser()->fromWebhook('not json', ['hashstring' => ['x']]))
        ->toThrow(WebhookSignatureException::class, 'invalid_payload');

    $noId = ['status' => 'CAPTURED', 'amount' => '3.000', 'currency' => 'KWD'];
    expect(fn () => tapParser()->fromWebhook(tapPayload($noId), tapSignedHeaders($noId)))
        ->toThrow(WebhookSignatureException::class, 'invalid_payload');
});

it('200-ignores an INITIATED webhook (returns null) even when signed', function (): void {
    $object = tapObject(['status' => 'INITIATED']);

    $event = tapParser()->fromWebhook(tapPayload($object), tapSignedHeaders($object));

    expect($event)->toBeNull();
});

it('normalizes a CAPTURED charge webhook to Succeeded (payment.id reference, no alternates)', function (): void {
    $object = tapObject();

    $event = tapParser()->fromWebhook(tapPayload($object), tapSignedHeaders($object));

    expect($event)->toBeInstanceOf(NormalizedEvent::class);
    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->gatewayReference)->toBe(TAP_PARSER_CHARGE_ID)
        ->and($event->type)->toBe('tap.payment_updated')
        ->and($event->alternateReferences)->toBe([])
        ->and($event->connectedAccountId)->toBeNull()
        ->and($event->amountCaptured?->minorUnits())->toBe(3000)
        ->and($event->amountCaptured?->currency())->toBe('KWD')
        ->and($event->amountAuthorized)->toBeNull()
        ->and($event->amountRefunded)->toBeNull();
});

it('normalizes an AUTHORIZED authorize webhook to RequiresCapture with the held amount', function (): void {
    $object = tapObject(['id' => TAP_PARSER_AUTH_ID, 'status' => 'AUTHORIZED', 'amount' => '12.500']);

    $event = tapParser()->fromWebhook(tapPayload($object), tapSignedHeaders($object));

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::RequiresCapture)
        ->and($event->gatewayReference)->toBe(TAP_PARSER_AUTH_ID)
        ->and($event->amountAuthorized?->minorUnits())->toBe(12500)
        ->and($event->amountCaptured)->toBeNull();
});

it('maps the VOID / CANCELLED / ABANDONED / FAILED buckets', function (string $status, PaymentStatus $expected): void {
    $object = tapObject(['status' => $status]);

    $event = tapParser()->fromWebhook(tapPayload($object), tapSignedHeaders($object));

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe($expected);
})->with([
    'VOID' => ['VOID', PaymentStatus::Canceled],
    'CANCELLED' => ['CANCELLED', PaymentStatus::Canceled],
    'ABANDONED' => ['ABANDONED', PaymentStatus::Expired],
    'TIMEDOUT' => ['TIMEDOUT', PaymentStatus::Expired],
    'FAILED' => ['FAILED', PaymentStatus::Failed],
    'DECLINED' => ['DECLINED', PaymentStatus::Failed],
]);

it('normalizes a refund object to its parent charge_id (Paymob-style, no alternates)', function (): void {
    // A refund object (re_…) posted to the refund's post.url carries a charge_id
    // pointing at the parent charge — gatewayReference normalizes to it, while the
    // hashstring is still verified over the object's OWN id (re_…).
    $refund = tapObject([
        'id' => 're_TAPparser0000000000001',
        'status' => 'REFUNDED',
        'amount' => '1.000',
        'charge_id' => TAP_PARSER_CHARGE_ID,
    ]);

    $event = tapParser()->fromWebhook(tapPayload($refund), tapSignedHeaders($refund));

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->gatewayReference)->toBe(TAP_PARSER_CHARGE_ID)   // parent, not re_
        ->and($event->alternateReferences)->toBe([])
        // STATUS CONFIRMATION only — NO amountRefunded. A per-refund figure written to the
        // ABSOLUTE overlay slot would regress the cumulative on the 2nd+ partial (the
        // MyFatoorah-blocker class); the API refund path + reconcile own the ledger. The
        // per-refund amount survives only as the dedupe discriminator (next test).
        ->and($event->amountRefunded)->toBeNull()
        ->and($event->amountCaptured)->toBeNull();
});

it('derives occurredAt from the Unix-milliseconds transaction.created', function (): void {
    $object = tapObject(['transaction' => ['created' => '1662544525491']]);

    $event = tapParser()->fromWebhook(tapPayload($object), tapSignedHeaders($object));

    /** @var NormalizedEvent $event */
    // 1662544525491 ms => 1662544525 s => 2022-09-07 UTC.
    expect($event->occurredAt->getTimestamp())->toBe(1662544525)
        ->and($event->occurredAt->format('Y-m-d'))->toBe('2022-09-07');
});

it('falls occurredAt back to now-UTC when transaction.created is absent/non-numeric', function (): void {
    $object = tapObject(['transaction' => ['created' => 'not-a-timestamp']]);

    $event = tapParser()->fromWebhook(tapPayload($object), tapSignedHeaders($object));

    /** @var NormalizedEvent $event */
    expect($event->occurredAt->getTimestamp())->toBeGreaterThan(time() - 5);
});

it('is deterministic — identical bytes twice yield the identical eventId', function (): void {
    $object = tapObject();
    $payload = tapPayload($object);
    $headers = tapSignedHeaders($object);

    $first = tapParser()->fromWebhook($payload, $headers);
    $second = tapParser()->fromWebhook($payload, $headers);

    /** @var NormalizedEvent $first */
    /** @var NormalizedEvent $second */
    expect($first->eventId)->toBe($second->eventId);
});

it('gives two distinct partial refunds (different cumulative) distinct eventIds', function (): void {
    $first = tapObject(['id' => 're_1', 'status' => 'REFUNDED', 'amount' => '1.000', 'charge_id' => TAP_PARSER_CHARGE_ID]);
    $second = tapObject(['id' => 're_2', 'status' => 'REFUNDED', 'amount' => '2.000', 'charge_id' => TAP_PARSER_CHARGE_ID]);

    $firstEvent = tapParser()->fromWebhook(tapPayload($first), tapSignedHeaders($first));
    $secondEvent = tapParser()->fromWebhook(tapPayload($second), tapSignedHeaders($second));

    /** @var NormalizedEvent $firstEvent */
    /** @var NormalizedEvent $secondEvent */
    expect($firstEvent->eventId)->not->toBe($secondEvent->eventId);
});

it('gives two SAME-amount partial refunds distinct eventIds (dedupe keys on the refund id, not the amount)', function (): void {
    // Two portal-initiated partial refunds of the IDENTICAL amount against one charge. The
    // dedupe discriminator is each refund's OWN id (re_…), so the second does NOT collapse
    // onto the first's slot and get silently dropped (the pre-fix amount discriminator did).
    $first = tapObject(['id' => 're_same_a', 'status' => 'REFUNDED', 'amount' => '5.000', 'charge_id' => TAP_PARSER_CHARGE_ID]);
    $second = tapObject(['id' => 're_same_b', 'status' => 'REFUNDED', 'amount' => '5.000', 'charge_id' => TAP_PARSER_CHARGE_ID]);

    $firstEvent = tapParser()->fromWebhook(tapPayload($first), tapSignedHeaders($first));
    $secondEvent = tapParser()->fromWebhook(tapPayload($second), tapSignedHeaders($second));

    /** @var NormalizedEvent $firstEvent */
    /** @var NormalizedEvent $secondEvent */
    expect($firstEvent->eventId)->not->toBe($secondEvent->eventId);
});

it('collapses fromRetrieve onto the webhook dedupe slot for the same transition', function (): void {
    // The webhook and the retrieve of the SAME CAPTURED charge must synthesize the
    // IDENTICAL eventId (single axis + fixed sentinel + status+amount component).
    $object = tapObject();

    $webhook = tapParser()->fromWebhook(tapPayload($object), tapSignedHeaders($object));
    $retrieve = tapParser()->fromRetrieve($object);

    /** @var NormalizedEvent $webhook */
    /** @var NormalizedEvent $retrieve */
    expect($retrieve->eventId)->toBe($webhook->eventId)
        ->and($retrieve->gatewayReference)->toBe($webhook->gatewayReference)
        ->and($retrieve->status)->toBe(PaymentStatus::Succeeded);
});

it('200-ignores an INITIATED retrieve (returns null, no secret needed)', function (): void {
    $event = tapParser()->fromRetrieve(['id' => TAP_PARSER_CHARGE_ID, 'status' => 'INITIATED']);

    expect($event)->toBeNull();
});
