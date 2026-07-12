<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\PayTabs\PayTabsConfig;
use Gulf\Payments\Gateways\PayTabs\PayTabsSignature;
use Gulf\Payments\Gateways\PayTabs\PayTabsStatusMapper;
use Gulf\Payments\Gateways\PayTabs\PayTabsWebhookParser;

const PAYTABS_PARSER_KEY = 'SBJNPARSERKEY0000000000000000DZ';
const PAYTABS_PARSER_TRAN_REF = 'TST2231101374414';

function paytabsParser(string $key = PAYTABS_PARSER_KEY): PayTabsWebhookParser
{
    $config = PayTabsConfig::fromArray(['server_key' => $key]);

    return new PayTabsWebhookParser($config, new PayTabsStatusMapper);
}

/**
 * A snake_case PayTabs transaction object (the IPN body / query-response shape).
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function paytabsTx(array $overrides = []): array
{
    return array_merge([
        'tran_ref' => PAYTABS_PARSER_TRAN_REF,
        'tran_type' => 'sale',
        'cart_id' => 'CART-1',
        'cart_currency' => 'SAR',
        'cart_amount' => '200.00',
        'payment_result' => [
            'response_status' => 'A',
            'response_code' => 'G10046',
            'response_message' => 'Authorised',
            'transaction_time' => '2023-05-01T10:00:00Z',
        ],
    ], $overrides);
}

function paytabsRaw(array $tx): string
{
    return (string) json_encode($tx);
}

/**
 * The genuinely-signed `Signature` header (raw-body scheme) over the EXACT bytes.
 *
 * @param  array<string, mixed>  $tx
 * @return array<string, list<string>>
 */
function paytabsIpnHeaders(array $tx, string $key = PAYTABS_PARSER_KEY): array
{
    return ['signature' => [(new PayTabsSignature($key))->signRawBody(paytabsRaw($tx))]];
}

/**
 * A signed camelCase return field set (the sorted-query scheme).
 *
 * @param  array<string, mixed>  $fields
 * @return array<string, mixed>
 */
function paytabsSignedReturn(array $fields, string $key = PAYTABS_PARSER_KEY): array
{
    $fields['signature'] = (new PayTabsSignature($key))->signReturnFields($fields);

    return $fields;
}

// ── Scheme 1: callback / IPN (fromWebhook) ────────────────────────────────────

it('fails CLOSED on an empty configured server key BEFORE anything else', function (): void {
    $tx = paytabsTx();

    expect(fn () => paytabsParser('')->fromWebhook(paytabsRaw($tx), paytabsIpnHeaders($tx, 'anything')))
        ->toThrow(WebhookSignatureException::class, 'missing_webhook_secret');
});

it('rejects an absent Signature header', function (): void {
    $tx = paytabsTx();

    expect(fn () => paytabsParser()->fromWebhook(paytabsRaw($tx), ['content-type' => ['application/json']]))
        ->toThrow(WebhookSignatureException::class, 'missing_signature');
});

it('rejects a mismatched Signature', function (): void {
    $tx = paytabsTx();

    expect(fn () => paytabsParser()->fromWebhook(paytabsRaw($tx), ['signature' => ['forged-digest']]))
        ->toThrow(WebhookSignatureException::class, 'signature_mismatch');
});

it('reads the Signature header case-insensitively', function (): void {
    $tx = paytabsTx();
    $signed = (new PayTabsSignature(PAYTABS_PARSER_KEY))->signRawBody(paytabsRaw($tx));

    $event = paytabsParser()->fromWebhook(paytabsRaw($tx), ['Signature' => [$signed]]);

    expect($event)->toBeInstanceOf(NormalizedEvent::class);
});

it('rejects a non-JSON payload and a payload with no tran_ref as invalid_payload', function (): void {
    // The mismatch check runs over the raw bytes first; sign the exact bytes so the
    // failure is invalid_payload (not signature_mismatch).
    $notJson = 'not json';
    $sigA = ['signature' => [(new PayTabsSignature(PAYTABS_PARSER_KEY))->signRawBody($notJson)]];
    expect(fn () => paytabsParser()->fromWebhook($notJson, $sigA))
        ->toThrow(WebhookSignatureException::class, 'invalid_payload');

    $noRef = ['tran_type' => 'sale', 'payment_result' => ['response_status' => 'A']];
    expect(fn () => paytabsParser()->fromWebhook(paytabsRaw($noRef), paytabsIpnHeaders($noRef)))
        ->toThrow(WebhookSignatureException::class, 'invalid_payload');
});

it('normalizes a mainline sale IPN to Succeeded (single-axis tran_ref, no alternates)', function (): void {
    $tx = paytabsTx();

    $event = paytabsParser()->fromWebhook(paytabsRaw($tx), paytabsIpnHeaders($tx));

    expect($event)->toBeInstanceOf(NormalizedEvent::class);
    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->gatewayReference)->toBe(PAYTABS_PARSER_TRAN_REF)
        ->and($event->type)->toBe('paytabs.payment_updated')
        ->and($event->alternateReferences)->toBe([])
        ->and($event->connectedAccountId)->toBeNull()
        ->and($event->amountCaptured?->minorUnits())->toBe(20000)
        ->and($event->amountCaptured?->currency())->toBe('SAR')
        ->and($event->amountAuthorized)->toBeNull()
        ->and($event->amountRefunded)->toBeNull();
});

it('normalizes a mainline auth IPN to RequiresCapture with the held amount', function (): void {
    $tx = paytabsTx(['tran_type' => 'auth']);

    $event = paytabsParser()->fromWebhook(paytabsRaw($tx), paytabsIpnHeaders($tx));

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::RequiresCapture)
        ->and($event->gatewayReference)->toBe(PAYTABS_PARSER_TRAN_REF)
        ->and($event->amountAuthorized?->minorUnits())->toBe(20000)
        ->and($event->amountCaptured)->toBeNull();
});

it('maps H and P to Processing events (not null-ignored)', function (string $status): void {
    $tx = paytabsTx(['payment_result' => ['response_status' => $status]]);

    $event = paytabsParser()->fromWebhook(paytabsRaw($tx), paytabsIpnHeaders($tx));

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Processing)
        ->and($event->amountAuthorized)->toBeNull()
        ->and($event->amountCaptured)->toBeNull();
})->with(['H', 'P']);

// ── Child-transaction routing (design §0.7/§0.8, §3.4) ─────────────────────────

it('200-IGNORES a capture-child IPN (returns null — the premature-Succeeded hazard)', function (): void {
    $child = paytabsTx([
        'tran_ref' => 'TSTcapturechild01',
        'tran_type' => 'capture',
        'previous_tran_ref' => PAYTABS_PARSER_TRAN_REF,
    ]);

    $event = paytabsParser()->fromWebhook(paytabsRaw($child), paytabsIpnHeaders($child));

    expect($event)->toBeNull();
});

it('normalizes a refund-child IPN to its PARENT with amountRefunded === null (the Tap F1 posture)', function (): void {
    $child = paytabsTx([
        'tran_ref' => 'TSTrefundchild01',
        'tran_type' => 'refund',
        'previous_tran_ref' => PAYTABS_PARSER_TRAN_REF,
        'cart_amount' => '50.00',
    ]);

    $event = paytabsParser()->fromWebhook(paytabsRaw($child), paytabsIpnHeaders($child));

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->gatewayReference)->toBe(PAYTABS_PARSER_TRAN_REF)   // parent, not the child
        ->and($event->alternateReferences)->toBe([])
        // STATUS CONFIRMATION only — a per-refund figure in the ABSOLUTE overlay slot
        // would regress the cumulative on the 2nd+ partial (the MyFatoorah-blocker class).
        ->and($event->amountRefunded)->toBeNull()
        ->and($event->amountCaptured)->toBeNull();
});

it('gives two distinct partial refund children (different tran_ref) distinct eventIds', function (): void {
    $first = paytabsTx(['tran_ref' => 'TSTrefund1', 'tran_type' => 'refund', 'previous_tran_ref' => PAYTABS_PARSER_TRAN_REF, 'cart_amount' => '50.00']);
    $second = paytabsTx(['tran_ref' => 'TSTrefund2', 'tran_type' => 'refund', 'previous_tran_ref' => PAYTABS_PARSER_TRAN_REF, 'cart_amount' => '50.00']);

    $firstEvent = paytabsParser()->fromWebhook(paytabsRaw($first), paytabsIpnHeaders($first));
    $secondEvent = paytabsParser()->fromWebhook(paytabsRaw($second), paytabsIpnHeaders($second));

    /** @var NormalizedEvent $firstEvent */
    /** @var NormalizedEvent $secondEvent */
    // Same parent + same amount, but the child tran_ref discriminator keeps them distinct.
    expect($firstEvent->eventId)->not->toBe($secondEvent->eventId);
});

it('normalizes a void-child IPN to its PARENT → Canceled', function (): void {
    $child = paytabsTx([
        'tran_ref' => 'TSTvoidchild01',
        'tran_type' => 'void',
        'previous_tran_ref' => PAYTABS_PARSER_TRAN_REF,
    ]);

    $event = paytabsParser()->fromWebhook(paytabsRaw($child), paytabsIpnHeaders($child));

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Canceled)
        ->and($event->gatewayReference)->toBe(PAYTABS_PARSER_TRAN_REF);
});

// ── occurredAt + determinism ──────────────────────────────────────────────────

it('derives occurredAt from payment_result.transaction_time', function (): void {
    $tx = paytabsTx();

    $event = paytabsParser()->fromWebhook(paytabsRaw($tx), paytabsIpnHeaders($tx));

    /** @var NormalizedEvent $event */
    expect($event->occurredAt->format('Y-m-d'))->toBe('2023-05-01');
});

it('falls occurredAt back to now-UTC when transaction_time is absent/unparseable', function (): void {
    $tx = paytabsTx(['payment_result' => ['response_status' => 'A', 'transaction_time' => 'not-a-time']]);

    $event = paytabsParser()->fromWebhook(paytabsRaw($tx), paytabsIpnHeaders($tx));

    /** @var NormalizedEvent $event */
    expect($event->occurredAt->getTimestamp())->toBeGreaterThan(time() - 5);
});

it('is deterministic — identical bytes twice yield the identical eventId', function (): void {
    $tx = paytabsTx();
    $raw = paytabsRaw($tx);
    $headers = paytabsIpnHeaders($tx);

    $first = paytabsParser()->fromWebhook($raw, $headers);
    $second = paytabsParser()->fromWebhook($raw, $headers);

    /** @var NormalizedEvent $first */
    /** @var NormalizedEvent $second */
    expect($first->eventId)->toBe($second->eventId);
});

// ── Scheme 2: browser return (fromReturn) + the fromInquiry collapse ───────────

it('fromReturn fails CLOSED on an empty server key FIRST', function (): void {
    $fields = paytabsSignedReturn(['tranRef' => PAYTABS_PARSER_TRAN_REF, 'respStatus' => 'A', 'cartId' => 'CART-1']);

    expect(fn () => paytabsParser('')->fromReturn($fields, []))
        ->toThrow(WebhookSignatureException::class, 'missing_webhook_secret');
});

it('fromReturn 200-ignores a NON-PayTabs return (no tranRef, no signature)', function (): void {
    expect(paytabsParser()->fromReturn(['foo' => 'bar'], []))->toBeNull();
});

it('fromReturn rejects a tampered return signature', function (): void {
    $fields = paytabsSignedReturn(['tranRef' => PAYTABS_PARSER_TRAN_REF, 'respStatus' => 'A', 'cartId' => 'CART-1']);
    $fields['tranRef'] = 'TST_ATTACKER_SUBSTITUTED';

    expect(fn () => paytabsParser()->fromReturn($fields, []))
        ->toThrow(WebhookSignatureException::class, 'signature_mismatch');
});

it('fromReturn 200-ignores a signed-but-unconfirmable return (no tranRef)', function (): void {
    $fields = paytabsSignedReturn(['respStatus' => 'A', 'cartId' => 'CART-1']);

    expect(paytabsParser()->fromReturn($fields, []))->toBeNull();
});

it('fromReturn rejects a tranRef-bearing return with NO signature as missing_signature', function (): void {
    // A return that IS ours (carries a confirmable tranRef) but omits the signature must
    // be rejected LOUDLY — never 200-ignored — so an UNSIGNED confirmation can never be
    // trusted (the fromReturn line-202 "a PayTabs return MUST be signed" guard).
    expect(fn () => paytabsParser()->fromReturn(['tranRef' => PAYTABS_PARSER_TRAN_REF, 'respStatus' => 'A', 'cartId' => 'CART-1'], []))
        ->toThrow(WebhookSignatureException::class, 'missing_signature');
});

it('fromReturn verifies a genuine return and carries the tranRef', function (): void {
    $fields = paytabsSignedReturn(['tranRef' => PAYTABS_PARSER_TRAN_REF, 'respStatus' => 'A', 'cartId' => 'CART-1']);

    $event = paytabsParser()->fromReturn($fields, []);

    expect($event)->toBeInstanceOf(NormalizedEvent::class);
    /** @var NormalizedEvent $event */
    expect($event->gatewayReference)->toBe(PAYTABS_PARSER_TRAN_REF);
});

it('collapses fromInquiry onto the webhook dedupe slot for the same transition', function (): void {
    // The webhook and the /payment/query retrieve of the SAME sale transaction must
    // synthesize the IDENTICAL eventId (single axis + fixed sentinel + status+amount
    // component computed off the SAME snake_case shape).
    $tx = paytabsTx();

    $webhook = paytabsParser()->fromWebhook(paytabsRaw($tx), paytabsIpnHeaders($tx));
    $inquiry = paytabsParser()->fromInquiry($tx);

    /** @var NormalizedEvent $webhook */
    expect($inquiry->eventId)->toBe($webhook->eventId)
        ->and($inquiry->gatewayReference)->toBe($webhook->gatewayReference)
        ->and($inquiry->status)->toBe(PaymentStatus::Succeeded);
});
