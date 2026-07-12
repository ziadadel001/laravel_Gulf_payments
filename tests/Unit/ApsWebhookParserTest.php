<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\Aps\ApsConfig;
use Gulf\Payments\Gateways\Aps\ApsSignature;
use Gulf\Payments\Gateways\Aps\ApsStatusMapper;
use Gulf\Payments\Gateways\Aps\ApsWebhookParser;

/**
 * v2.9.0 (APS) — the ApsWebhookParser contract: the Response-phrase verify (fail-closed
 * FIRST), the content-sniff decode (JSON AND form-urlencoded verify identically), the two
 * status-routing rulings (04-capture → null; 06-refund → amountRefunded null + per-refund
 * discriminator), the fort_id + [merchant_reference] re-key axis, response_code-prefix-wins,
 * and the fixed-sentinel cross-channel eventId collapse. Fixtures are signed with a genuine
 * ApsSignature::signResponse so the whole verify path runs (no live APS).
 *
 * Distinct const/function names from ApsSignatureTest — Pest loads every test file into one
 * process, so a shared const/function name would be a fatal redeclaration.
 */
const APS_PARSER_REQUEST_PHRASE = 'REQPHRASE_PARSER';
const APS_PARSER_RESPONSE_PHRASE = 'RESPPHRASE_PARSER';
const APS_PARSER_FORT_ID = '149295435400084008';
const APS_PARSER_MERCHANT_REF = 'gp-aps-3f2a9c00-0001';

function apsParser(
    string $requestPhrase = APS_PARSER_REQUEST_PHRASE,
    string $responsePhrase = APS_PARSER_RESPONSE_PHRASE,
): ApsWebhookParser {
    $config = ApsConfig::fromArray([
        'sha_request_phrase' => $requestPhrase,
        'sha_response_phrase' => $responsePhrase,
        'sha_type' => 'sha256',
    ]);

    return new ApsWebhookParser($config, new ApsStatusMapper);
}

/**
 * A base APS feedback param family (the return / notification shape).
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function apsFeedback(array $overrides = []): array
{
    return array_merge([
        'command' => 'PURCHASE',
        'merchant_reference' => APS_PARSER_MERCHANT_REF,
        'amount' => '20000',
        'currency' => 'SAR',
        'fort_id' => APS_PARSER_FORT_ID,
        'response_code' => '14000',
        'status' => '14',
        'response_message' => 'Success',
    ], $overrides);
}

/**
 * Sign a feedback set with the RESPONSE phrase (what APS would append).
 *
 * @param  array<string, mixed>  $fields
 * @return array<string, mixed>
 */
function apsSignedFeedback(array $fields, string $responsePhrase = APS_PARSER_RESPONSE_PHRASE): array
{
    $fields['signature'] = (new ApsSignature('unused-request-phrase', $responsePhrase))->signResponse($fields);

    return $fields;
}

/**
 * @param  array<string, mixed>  $fields
 */
function apsJson(array $fields): string
{
    return (string) json_encode($fields);
}

/**
 * @param  array<string, mixed>  $fields
 */
function apsForm(array $fields): string
{
    return http_build_query($fields);
}

// ── Fail-closed / verify boundary (both channels) ─────────────────────────────

it('fails a webhook CLOSED on an empty configured Response phrase BEFORE anything else', function (): void {
    $signed = apsSignedFeedback(apsFeedback());

    expect(fn () => apsParser(APS_PARSER_REQUEST_PHRASE, '')->fromWebhook(apsJson($signed), []))
        ->toThrow(WebhookSignatureException::class, 'missing_webhook_secret');
});

it('fails a return CLOSED on an empty configured Response phrase FIRST', function (): void {
    $signed = apsSignedFeedback(apsFeedback());

    expect(fn () => apsParser(APS_PARSER_REQUEST_PHRASE, '')->fromReturn($signed, []))
        ->toThrow(WebhookSignatureException::class, 'missing_webhook_secret');
});

it('rejects a webhook with no signature FIELD (APS uses no header) as missing_signature', function (): void {
    expect(fn () => apsParser()->fromWebhook(apsJson(apsFeedback()), []))
        ->toThrow(WebhookSignatureException::class, 'missing_signature');
});

it('rejects a mismatched signature as signature_mismatch', function (): void {
    $forged = apsFeedback();
    $forged['signature'] = 'deadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeef0';

    expect(fn () => apsParser()->fromWebhook(apsJson($forged), []))
        ->toThrow(WebhookSignatureException::class, 'signature_mismatch');
});

it('rejects a tampered field (amount inflated after signing) as signature_mismatch', function (): void {
    $signed = apsSignedFeedback(apsFeedback());
    $signed['amount'] = '999999'; // attacker inflates AFTER the signature was minted

    expect(fn () => apsParser()->fromWebhook(apsJson($signed), []))
        ->toThrow(WebhookSignatureException::class, 'signature_mismatch');
});

it('rejects a non-decodable webhook body as invalid_payload', function (): void {
    expect(fn () => apsParser()->fromWebhook('', []))
        ->toThrow(WebhookSignatureException::class, 'invalid_payload');
});

it('requires BOTH fort_id and merchant_reference on a verified webhook (else invalid_payload)', function (string $drop): void {
    $fields = apsFeedback();
    unset($fields[$drop]);
    $signed = apsSignedFeedback($fields);

    expect(fn () => apsParser()->fromWebhook(apsJson($signed), []))
        ->toThrow(WebhookSignatureException::class, 'invalid_payload');
})->with(['fort_id', 'merchant_reference']);

// ── Content-sniff decode: JSON and form-urlencoded verify IDENTICALLY (§4.3) ──

it('decodes and verifies a JSON notification and a form-urlencoded notification identically', function (): void {
    $signed = apsSignedFeedback(apsFeedback());

    $fromJson = apsParser()->fromWebhook(apsJson($signed), []);
    $fromForm = apsParser()->fromWebhook(apsForm($signed), []);

    expect($fromJson)->toBeInstanceOf(NormalizedEvent::class)
        ->and($fromForm)->toBeInstanceOf(NormalizedEvent::class);
    /** @var NormalizedEvent $fromJson */
    /** @var NormalizedEvent $fromForm */
    expect($fromForm->eventId)->toBe($fromJson->eventId)
        ->and($fromForm->status)->toBe($fromJson->status)
        ->and($fromForm->gatewayReference)->toBe($fromJson->gatewayReference);
});

// ── Mainline normalization + the reference re-key axis (§4.1, §4.4) ───────────

it('normalizes a 14 purchase-success to Succeeded with fort_id + [merchant_reference] and minor-unit captured', function (): void {
    $signed = apsSignedFeedback(apsFeedback());

    $event = apsParser()->fromWebhook(apsJson($signed), []);

    expect($event)->toBeInstanceOf(NormalizedEvent::class);
    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->gatewayReference)->toBe(APS_PARSER_FORT_ID)
        ->and($event->alternateReferences)->toBe([APS_PARSER_MERCHANT_REF]) // the Paymob re-key
        ->and($event->type)->toBe('aps.payment_updated')
        ->and($event->amountCaptured?->minorUnits())->toBe(20000)
        ->and($event->amountCaptured?->currency())->toBe('SAR')
        ->and($event->amountAuthorized)->toBeNull()
        ->and($event->amountRefunded)->toBeNull();
});

it('normalizes a 02 authorization to RequiresCapture with the held amount', function (): void {
    $signed = apsSignedFeedback(apsFeedback([
        'command' => 'AUTHORIZATION',
        'response_code' => '02000',
        'status' => '02',
    ]));

    $event = apsParser()->fromWebhook(apsJson($signed), []);

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::RequiresCapture)
        ->and($event->amountAuthorized?->minorUnits())->toBe(20000)
        ->and($event->amountCaptured)->toBeNull();
});

it('maps a 20 to Processing and an 08 to Canceled', function (string $status2, PaymentStatus $expected): void {
    $signed = apsSignedFeedback(apsFeedback(['response_code' => $status2.'000', 'status' => $status2]));

    $event = apsParser()->fromWebhook(apsJson($signed), []);

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe($expected);
})->with([
    ['20', PaymentStatus::Processing],
    ['08', PaymentStatus::Canceled],
]);

it('lets the response_code prefix WIN over a disagreeing status field (the void-doc typo lesson)', function (): void {
    // response_code 14000 (14 = success) but status "02" — the prefix wins → Succeeded.
    $signed = apsSignedFeedback(apsFeedback(['response_code' => '14000', 'status' => '02']));

    $event = apsParser()->fromWebhook(apsJson($signed), []);

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Succeeded);
});

// ── The 04-capture ignore + the 06-refund F1 posture (§0.4, §0.5) ─────────────

it('200-IGNORES a 04 capture-confirmation notification (returns null — the premature-Succeeded hazard)', function (): void {
    $signed = apsSignedFeedback(apsFeedback(['response_code' => '04000', 'status' => '04']));

    expect(apsParser()->fromWebhook(apsJson($signed), []))->toBeNull();
});

it('normalizes a 06 refund to Refunded with amountRefunded === null (the Tap F1 posture)', function (): void {
    $signed = apsSignedFeedback(apsFeedback([
        'command' => 'REFUND',
        'amount' => '5000',
        'response_code' => '06000',
        'status' => '06',
    ]));

    $event = apsParser()->fromWebhook(apsJson($signed), []);

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->amountRefunded)->toBeNull()          // NEVER the per-refund figure (overlay-safe)
        ->and($event->gatewayReference)->toBe(APS_PARSER_FORT_ID)
        ->and($event->alternateReferences)->toBe([APS_PARSER_MERCHANT_REF]);
});

it('gives two DISTINCT partial refunds distinct eventIds, and a redelivery the SAME eventId', function (): void {
    $first = apsSignedFeedback(apsFeedback(['amount' => '5000', 'response_code' => '06000', 'status' => '06']));
    $second = apsSignedFeedback(apsFeedback(['amount' => '7500', 'response_code' => '06000', 'status' => '06']));

    $eventA = apsParser()->fromWebhook(apsJson($first), []);
    $eventARedelivered = apsParser()->fromWebhook(apsJson($first), []);
    $eventB = apsParser()->fromWebhook(apsJson($second), []);

    /** @var NormalizedEvent $eventA */
    /** @var NormalizedEvent $eventARedelivered */
    /** @var NormalizedEvent $eventB */
    expect($eventARedelivered->eventId)->toBe($eventA->eventId)   // idempotent redelivery
        ->and($eventB->eventId)->not->toBe($eventA->eventId);     // distinct partial amounts don't collide
});

// ── Dedupe determinism + the cross-channel collapse (§4.6) ────────────────────

it('is deterministic — identical feedback yields the identical eventId', function (): void {
    $signed = apsSignedFeedback(apsFeedback());

    $one = apsParser()->fromWebhook(apsJson($signed), []);
    $two = apsParser()->fromWebhook(apsJson($signed), []);

    /** @var NormalizedEvent $one */
    /** @var NormalizedEvent $two */
    expect($two->eventId)->toBe($one->eventId);
});

it('collapses the return channel onto the webhook dedupe slot (same fort_id + component ⇒ same eventId)', function (): void {
    $signed = apsSignedFeedback(apsFeedback());

    $webhook = apsParser()->fromWebhook(apsJson($signed), []);
    $return = apsParser()->fromReturn($signed, []);

    expect($webhook)->toBeInstanceOf(NormalizedEvent::class)
        ->and($return)->toBeInstanceOf(NormalizedEvent::class);
    /** @var NormalizedEvent $webhook */
    /** @var NormalizedEvent $return */
    expect($return->eventId)->toBe($webhook->eventId)
        ->and($return->status)->toBe($webhook->status)
        ->and($return->gatewayReference)->toBe($webhook->gatewayReference);
});

// ── fromReturn's null / loud boundaries ───────────────────────────────────────

it('fromReturn 200-ignores a NON-APS return (no signature, no ids)', function (): void {
    expect(apsParser()->fromReturn(['foo' => 'bar'], []))->toBeNull();
});

it('fromReturn rejects a tampered return signature as signature_mismatch', function (): void {
    $signed = apsSignedFeedback(apsFeedback());
    $signed['fort_id'] = 'ATTACKER-SUBSTITUTED';

    expect(fn () => apsParser()->fromReturn($signed, []))
        ->toThrow(WebhookSignatureException::class, 'signature_mismatch');
});

it('fromReturn 200-ignores a verified return that carries no confirmable id pair', function (): void {
    // Signed over a field set with neither id → verified but unconfirmable → 200-ignore.
    $fields = ['command' => 'PURCHASE', 'amount' => '20000', 'currency' => 'SAR', 'status' => '14', 'response_code' => '14000'];
    $signed = apsSignedFeedback($fields);

    expect(apsParser()->fromReturn($signed, []))->toBeNull();
});

it('fromReturn verifies a genuine return and carries the fort_id + [merchant_reference]', function (): void {
    $signed = apsSignedFeedback(apsFeedback());

    $event = apsParser()->fromReturn($signed, []);

    expect($event)->toBeInstanceOf(NormalizedEvent::class);
    /** @var NormalizedEvent $event */
    expect($event->gatewayReference)->toBe(APS_PARSER_FORT_ID)
        ->and($event->alternateReferences)->toBe([APS_PARSER_MERCHANT_REF])
        ->and($event->status)->toBe(PaymentStatus::Succeeded);
});
