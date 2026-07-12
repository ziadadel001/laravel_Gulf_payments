<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\Fawry\FawryConfig;
use Gulf\Payments\Gateways\Fawry\FawrySignature;
use Gulf\Payments\Gateways\Fawry\FawryStatusMapper;
use Gulf\Payments\Gateways\Fawry\FawryWebhookParser;

/**
 * v2.10.0 (Fawry) — the FawryWebhookParser contract: the plain-SHA-not-HMAC verify (fail-closed
 * FIRST on an empty secret; the messageSignature is a BODY FIELD, not a header), the NEW/PENDING
 * 200-ignore (§0.10), the PAID → amountCaptured = orderAmount (NOT paymentAmount, §0.9), the
 * REFUNDED/PARTIAL_REFUNDED → amountRefunded === null + paymentRefrenceNumber discriminator
 * (§0.7), the single-axis alternateReferences === [] (§3.1), the occurredAt-from-paymentTime,
 * and the fixed-sentinel eventId determinism. Fixtures are signed with a genuine
 * FawrySignature::signNotification so the whole verify path runs (no live Fawry).
 *
 * Distinct const/function names from FawrySignatureTest — Pest loads every test file into one
 * process, so a shared const/function name would be a fatal redeclaration.
 */
const FAWRY_PARSER_SECRET = 'parsersecret';
const FAWRY_PARSER_MERCHANT_REF = 'gp-fawry-3f2a9c00-0001';

function fawryParser(string $secret = FAWRY_PARSER_SECRET): FawryWebhookParser
{
    return new FawryWebhookParser(
        FawryConfig::fromArray(['secure_key' => $secret]),
        new FawryStatusMapper,
    );
}

/**
 * A base Fawry Notification V2 body (PAID). paymentAmount (fee-INCLUSIVE) deliberately differs
 * from orderAmount (fee-EXCLUSIVE) so the "captured = orderAmount" ruling is provable.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function fawryNotification(array $overrides = []): array
{
    return array_merge([
        'fawryRefNumber' => '963455678',
        'merchantRefNumber' => FAWRY_PARSER_MERCHANT_REF,
        'paymentAmount' => '250.50',   // fee-inclusive — must NOT become the ledger figure
        'orderAmount' => '250.00',     // fee-exclusive — THE ledger figure
        'orderStatus' => 'PAID',
        'paymentMethod' => 'PayAtFawry',
        'paymentRefrenceNumber' => 'PMT-1001',
        'paymentTime' => 1704067200000, // ms epoch → 2024-01-01T00:00:00Z
    ], $overrides);
}

/**
 * Sign a notification body with the given secret (what Fawry would append as messageSignature).
 *
 * @param  array<string, mixed>  $fields
 * @return array<string, mixed>
 */
function fawrySignedNotification(array $fields, string $secret = FAWRY_PARSER_SECRET): array
{
    $fields['messageSignature'] = (new FawrySignature($secret))->signNotification($fields);

    return $fields;
}

/**
 * @param  array<string, mixed>  $fields
 */
function fawryParserJson(array $fields): string
{
    return (string) json_encode($fields);
}

// ── Fail-closed / verify boundary (design §3.4) ───────────────────────────────

it('fails a webhook CLOSED on an empty configured secret BEFORE touching the body', function (): void {
    // Sign with a real secret, but hand the parser an EMPTY secret → the guard rejects the
    // CONFIG first (even though verify() would separately short-circuit on the digest).
    $signed = fawrySignedNotification(fawryNotification());

    expect(fn () => fawryParser('')->fromWebhook(fawryParserJson($signed), []))
        ->toThrow(WebhookSignatureException::class, 'missing_webhook_secret');
});

it('rejects a webhook with no messageSignature FIELD (it is a BODY field, not a header) as missing_signature', function (): void {
    expect(fn () => fawryParser()->fromWebhook(fawryParserJson(fawryNotification()), []))
        ->toThrow(WebhookSignatureException::class, 'missing_signature');
});

it('rejects a mismatched messageSignature as signature_mismatch', function (): void {
    $forged = fawryNotification();
    $forged['messageSignature'] = 'deadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeef0';

    expect(fn () => fawryParser()->fromWebhook(fawryParserJson($forged), []))
        ->toThrow(WebhookSignatureException::class, 'signature_mismatch');
});

it('rejects a tampered field (orderAmount inflated after signing) as signature_mismatch', function (): void {
    $signed = fawrySignedNotification(fawryNotification());
    $signed['orderAmount'] = '999999'; // attacker inflates AFTER the signature was minted

    expect(fn () => fawryParser()->fromWebhook(fawryParserJson($signed), []))
        ->toThrow(WebhookSignatureException::class, 'signature_mismatch');
});

it('rejects an hmac-computed messageSignature (the plain-SHA-not-HMAC guarantee)', function (): void {
    $body = fawryNotification();
    $preimage = implode('', (new FawrySignature(FAWRY_PARSER_SECRET))->notificationSegments($body));
    $body['messageSignature'] = hash_hmac('sha256', $preimage, FAWRY_PARSER_SECRET);

    expect(fn () => fawryParser()->fromWebhook(fawryParserJson($body), []))
        ->toThrow(WebhookSignatureException::class, 'signature_mismatch');
});

it('rejects a non-decodable webhook body as invalid_payload', function (): void {
    expect(fn () => fawryParser()->fromWebhook('not-json', []))
        ->toThrow(WebhookSignatureException::class, 'invalid_payload');
});

it('rejects a verified-but-merchantRefNumber-less body as invalid_payload', function (): void {
    $fields = fawryNotification();
    unset($fields['merchantRefNumber']);
    $signed = fawrySignedNotification($fields);

    expect(fn () => fawryParser()->fromWebhook(fawryParserJson($signed), []))
        ->toThrow(WebhookSignatureException::class, 'invalid_payload');
});

// ── The NEW/PENDING 200-ignore (design §0.10) ─────────────────────────────────

it('200-IGNORES a NEW order-creation notification (returns null)', function (): void {
    $signed = fawrySignedNotification(fawryNotification([
        'orderStatus' => 'NEW',
        'paymentRefrenceNumber' => '',   // the order-creation shape
    ]));

    expect(fawryParser()->fromWebhook(fawryParserJson($signed), []))->toBeNull();
});

it('200-IGNORES a PENDING notification (returns null)', function (): void {
    $signed = fawrySignedNotification(fawryNotification(['orderStatus' => 'PENDING']));

    expect(fawryParser()->fromWebhook(fawryParserJson($signed), []))->toBeNull();
});

// ── Mainline PAID normalization (design §0.9, §3.1) ───────────────────────────

it('normalizes a PAID notification to Succeeded with amountCaptured = orderAmount (NOT paymentAmount)', function (): void {
    $signed = fawrySignedNotification(fawryNotification());

    $event = fawryParser()->fromWebhook(fawryParserJson($signed), []);

    expect($event)->toBeInstanceOf(NormalizedEvent::class);
    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->gatewayReference)->toBe(FAWRY_PARSER_MERCHANT_REF)
        ->and($event->alternateReferences)->toBe([])                       // single-axis (§3.1)
        ->and($event->type)->toBe('fawry.payment_updated')
        ->and($event->amountCaptured?->minorUnits())->toBe(25000)          // 250.00 orderAmount
        ->and($event->amountCaptured?->currency())->toBe('EGP')
        ->and($event->amountAuthorized)->toBeNull()
        ->and($event->amountRefunded)->toBeNull()
        ->and($event->occurredAt->getTimestamp())->toBe(1704067200);       // paymentTime ms → s
});

it('locks the worked-example digest (98fc7b38…) through the whole verify path', function (): void {
    // The FawrySignatureTest worked example: secret 'testsecret', a PAID body.
    $body = [
        'fawryRefNumber' => '963455678',
        'merchantRefNumber' => '9990d0642040',
        'paymentAmount' => 20,
        'orderAmount' => 20,
        'orderStatus' => 'PAID',
        'paymentMethod' => 'PayAtFawry',
        'paymentRefrenceNumber' => '',
        'messageSignature' => '98fc7b38b7fea41bdea39da31020af8b85880f8645c7fd2702bfa2c47c8b9da4',
    ];

    $event = fawryParser('testsecret')->fromWebhook(fawryParserJson($body), []);

    expect($event)->toBeInstanceOf(NormalizedEvent::class);
    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->gatewayReference)->toBe('9990d0642040')
        ->and($event->amountCaptured?->minorUnits())->toBe(2000);          // 20.00
});

// ── Terminal statuses (design §3.3) ───────────────────────────────────────────

it('maps EXPIRED → Expired, CANCELED → Canceled, FAILED → Failed', function (string $orderStatus, PaymentStatus $expected): void {
    $signed = fawrySignedNotification(fawryNotification(['orderStatus' => $orderStatus]));

    $event = fawryParser()->fromWebhook(fawryParserJson($signed), []);

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe($expected)
        ->and($event->amountCaptured)->toBeNull()   // captured only on PAID
        ->and($event->amountRefunded)->toBeNull();
})->with([
    ['EXPIRED', PaymentStatus::Expired],
    ['CANCELED', PaymentStatus::Canceled],
    ['FAILED', PaymentStatus::Failed],
]);

// ── The refund F1 posture: amountRefunded === null + the discriminator (design §0.7, §3.5) ──

it('normalizes REFUNDED / PARTIAL_REFUNDED to a status-confirm with amountRefunded === null', function (string $orderStatus, PaymentStatus $expected): void {
    $signed = fawrySignedNotification(fawryNotification(['orderStatus' => $orderStatus]));

    $event = fawryParser()->fromWebhook(fawryParserJson($signed), []);

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe($expected)
        ->and($event->amountRefunded)->toBeNull()          // NEVER the per-refund figure (overlay-safe)
        ->and($event->gatewayReference)->toBe(FAWRY_PARSER_MERCHANT_REF)
        ->and($event->alternateReferences)->toBe([]);
})->with([
    ['REFUNDED', PaymentStatus::Refunded],
    ['PARTIAL_REFUNDED', PaymentStatus::PartiallyRefunded],
]);

it('gives two DISTINCT partial refunds distinct eventIds (paymentRefrenceNumber discriminator), a redelivery the SAME', function (): void {
    $first = fawrySignedNotification(fawryNotification(['orderStatus' => 'PARTIAL_REFUNDED', 'paymentRefrenceNumber' => 'REF-A']));
    $second = fawrySignedNotification(fawryNotification(['orderStatus' => 'PARTIAL_REFUNDED', 'paymentRefrenceNumber' => 'REF-B']));

    $eventA = fawryParser()->fromWebhook(fawryParserJson($first), []);
    $eventARedelivered = fawryParser()->fromWebhook(fawryParserJson($first), []);
    $eventB = fawryParser()->fromWebhook(fawryParserJson($second), []);

    /** @var NormalizedEvent $eventA */
    /** @var NormalizedEvent $eventARedelivered */
    /** @var NormalizedEvent $eventB */
    expect($eventARedelivered->eventId)->toBe($eventA->eventId)   // idempotent redelivery
        ->and($eventB->eventId)->not->toBe($eventA->eventId);     // distinct tracking numbers don't collide
});

it('falls back to paymentAmount minor units when the refund carries no paymentRefrenceNumber', function (): void {
    $a = fawrySignedNotification(fawryNotification(['orderStatus' => 'REFUNDED', 'paymentRefrenceNumber' => '', 'paymentAmount' => '100.00']));
    $b = fawrySignedNotification(fawryNotification(['orderStatus' => 'REFUNDED', 'paymentRefrenceNumber' => '', 'paymentAmount' => '150.00']));

    $eventA = fawryParser()->fromWebhook(fawryParserJson($a), []);
    $eventB = fawryParser()->fromWebhook(fawryParserJson($b), []);

    /** @var NormalizedEvent $eventA */
    /** @var NormalizedEvent $eventB */
    expect($eventB->eventId)->not->toBe($eventA->eventId);   // distinct amounts → distinct slots
});

// ── Determinism + the retrieve channel (design §3.5, §3.6) ────────────────────

it('is deterministic — identical bytes yield the identical eventId', function (): void {
    $signed = fawrySignedNotification(fawryNotification());

    $one = fawryParser()->fromWebhook(fawryParserJson($signed), []);
    $two = fawryParser()->fromWebhook(fawryParserJson($signed), []);

    /** @var NormalizedEvent $one */
    /** @var NormalizedEvent $two */
    expect($two->eventId)->toBe($one->eventId);
});

it('fromRetrieve maps NEW/PENDING to Processing (never null) — the reconcile channel keeps the row alive', function (): void {
    // The retrieve channel does NOT verify (TLS is the integrity signal) and does NOT ignore
    // NEW/PENDING — it maps them to Processing so the multi-day pending row is never abandoned.
    $event = fawryParser()->fromRetrieve(fawryNotification(['orderStatus' => 'PENDING']));

    expect($event->status)->toBe(PaymentStatus::Processing)
        ->and($event->gatewayReference)->toBe(FAWRY_PARSER_MERCHANT_REF)
        ->and($event->alternateReferences)->toBe([]);
});

it('collapses the retrieve channel onto the webhook dedupe slot (same ref + component ⇒ same eventId)', function (): void {
    $signed = fawrySignedNotification(fawryNotification());

    $webhook = fawryParser()->fromWebhook(fawryParserJson($signed), []);
    $retrieve = fawryParser()->fromRetrieve(fawryNotification());   // same PAID body

    /** @var NormalizedEvent $webhook */
    expect($retrieve->eventId)->toBe($webhook->eventId)
        ->and($retrieve->status)->toBe($webhook->status)
        ->and($retrieve->gatewayReference)->toBe($webhook->gatewayReference);
});
