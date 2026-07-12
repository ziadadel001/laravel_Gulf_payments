<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahConfig;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahHmac;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahStatusMapper;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahWebhookParser;

const MYFATOORAH_PARSER_SECRET = 'PARSERSECRET00000000000000000000';

/**
 * A real parser over MyFatoorahConfig (A2-owned; referenced by FQCN per the slice
 * boundary) — the config's ONLY parser-relevant axis is the webhook secret.
 */
function mfParser(string $secret = MYFATOORAH_PARSER_SECRET): MyFatoorahWebhookParser
{
    return new MyFatoorahWebhookParser(
        MyFatoorahConfig::fromArray(['webhook_secret' => $secret]),
        new MyFatoorahStatusMapper,
    );
}

/**
 * Build a signed PAYMENT_STATUS_CHANGED delivery: [payload JSON, headers].
 *
 * @param  array<string, mixed>  $data
 * @return array{0: string, 1: array<string, mixed>}
 */
function mfPaymentDelivery(array $data, string $secret = MYFATOORAH_PARSER_SECRET): array
{
    $sig = (new MyFatoorahHmac($secret))->signPayment($data);
    $payload = (string) json_encode([
        'Event' => [
            'Code' => 1,
            'Name' => 'PAYMENT_STATUS_CHANGED',
            'CreationDate' => '2026-01-01T00:00:00.0000000Z',
            'Reference' => 'WH-128044',
        ],
        'Data' => $data,
    ]);

    return [$payload, ['myfatoorah-signature' => [$sig]]];
}

/**
 * Build a signed REFUND_STATUS_CHANGED delivery: [payload JSON, headers].
 *
 * @param  array<string, mixed>  $data
 * @return array{0: string, 1: array<string, mixed>}
 */
function mfRefundDelivery(array $data, string $secret = MYFATOORAH_PARSER_SECRET): array
{
    $sig = (new MyFatoorahHmac($secret))->signRefund($data);
    $payload = (string) json_encode([
        'Event' => [
            'Code' => 2,
            'Name' => 'REFUND_STATUS_CHANGED',
            'CreationDate' => '2025-05-13T06:06:20.4000000Z',
            'Reference' => 'WH-200000',
        ],
        'Data' => $data,
    ]);

    return [$payload, ['myfatoorah-signature' => [$sig]]];
}

/**
 * A base successful payment `Data` node (webhook vocab).
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function mfPayment(array $over = []): array
{
    return array_replace_recursive([
        'Invoice' => ['Id' => 6409988, 'Status' => 'PAID', 'ExternalIdentifier' => 'ord-777'],
        'Transaction' => ['Status' => 'SUCCESS', 'PaymentId' => '07076409988323998875'],
        'Amount' => ['BaseCurrency' => 'KWD', 'ValueInBaseCurrency' => '100'],
    ], $over);
}

/**
 * A base refund `Data` node (webhook vocab).
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function mfRefund(array $over = []): array
{
    return array_replace_recursive([
        'Refund' => ['Id' => '111147', 'Status' => 'REFUNDED'],
        'Amount' => ['ValueInBaseCurrency' => '30', 'BaseCurrency' => 'KWD'],
        'ReferencedInvoice' => ['Id' => '5620277'],
    ], $over);
}

// ── Code 1: payment ──────────────────────────────────────────────────────────

it('normalizes a signed Code-1 payment: InvoiceId ref, Succeeded, no covered amount', function (): void {
    [$payload, $headers] = mfPaymentDelivery(mfPayment());

    $event = mfParser()->fromWebhook($payload, $headers);

    expect($event)->toBeInstanceOf(NormalizedEvent::class)
        ->and($event->type)->toBe('myfatoorah.payment_status_changed')
        ->and($event->gatewayReference)->toBe('6409988')
        ->and($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->alternateReferences)->toBe([]) // single-axis InvoiceId — never re-keyed
        // No amount is HMAC-covered on a payment event → no gateway-grade Money.
        ->and($event->amountAuthorized)->toBeNull()
        ->and($event->amountCaptured)->toBeNull()
        ->and($event->amountRefunded)->toBeNull()
        ->and($event->occurredAt->format('Y-m-d\TH:i:s'))->toBe('2026-01-01T00:00:00');
});

it('maps a PENDING payment webhook to Processing', function (): void {
    [$payload, $headers] = mfPaymentDelivery(mfPayment([
        'Invoice' => ['Status' => 'PENDING'],
        'Transaction' => ['Status' => null, 'PaymentId' => 'PID-1'],
    ]));

    expect(mfParser()->fromWebhook($payload, $headers)->status)->toBe(PaymentStatus::Processing);
});

it('throws UnmappedGatewayStatus on an AUTHORIZE payment webhook (disclaimed holds)', function (): void {
    [$payload, $headers] = mfPaymentDelivery(mfPayment(['Transaction' => ['Status' => 'AUTHORIZE']]));

    mfParser()->fromWebhook($payload, $headers);
})->throws(UnmappedGatewayStatus::class);

// ── Fail-closed: no webhook secret configured ────────────────────────────────

it('rejects EVERY webhook delivery when no webhook secret is configured (fail-closed)', function (): void {
    // An empty MYFATOORAH_WEBHOOK_SECRET makes HMAC-SHA256 forgeable by anyone, so
    // the parser must reject the delivery outright rather than "verify" against '' —
    // matching StripeWebhookParser's no_webhook_secret_configured precedent. Even a
    // delivery that IS validly signed under a real secret is refused, because THIS
    // endpoint holds no secret to trust.
    $parser = new MyFatoorahWebhookParser(
        MyFatoorahConfig::fromArray(['webhook_secret' => '']),
        new MyFatoorahStatusMapper,
    );
    [$payload, $headers] = mfPaymentDelivery(mfPayment());

    expect(fn () => $parser->fromWebhook($payload, $headers))
        ->toThrow(WebhookSignatureException::class);
});

// ── Code 2: refund ───────────────────────────────────────────────────────────

it('normalizes a signed Code-2 refund: ReferencedInvoice ref, Refunded, status-confirmation only', function (): void {
    [$payload, $headers] = mfRefundDelivery(mfRefund());

    $event = mfParser()->fromWebhook($payload, $headers);

    expect($event->type)->toBe('myfatoorah.refund_status_changed')
        ->and($event->gatewayReference)->toBe('5620277') // the ORIGINAL invoice, not Refund.Id
        ->and($event->status)->toBe(PaymentStatus::Refunded)
        // A refund webhook is a STATUS CONFIRMATION only — it emits NO gateway-grade
        // amountRefunded. The signed Amount.ValueInBaseCurrency is a per-refund DELTA
        // and the ledger slot is ABSOLUTE, so writing it would regress the cumulative
        // on the 2nd+ partial. The MakeRefund API path + reconcile own the amount.
        ->and($event->amountRefunded)->toBeNull()
        ->and($event->alternateReferences)->toBe([]);
});

it('returns null (200-ignore) for a CANCELED refund', function (): void {
    [$payload, $headers] = mfRefundDelivery(mfRefund(['Refund' => ['Status' => 'CANCELED']]));

    expect(mfParser()->fromWebhook($payload, $headers))->toBeNull();
});

it('throws UnmappedGatewayStatus on an unknown refund status', function (): void {
    [$payload, $headers] = mfRefundDelivery(mfRefund(['Refund' => ['Status' => 'PARTIALLY_WEIRD']]));

    mfParser()->fromWebhook($payload, $headers);
})->throws(UnmappedGatewayStatus::class);

it('separates two distinct partial refunds by their Refund.Id in the eventId', function (): void {
    [$p1, $h1] = mfRefundDelivery(mfRefund(['Refund' => ['Id' => '111147'], 'Amount' => ['ValueInBaseCurrency' => '20']]));
    [$p2, $h2] = mfRefundDelivery(mfRefund(['Refund' => ['Id' => '111148'], 'Amount' => ['ValueInBaseCurrency' => '10']]));

    $first = mfParser()->fromWebhook($p1, $h1);
    $second = mfParser()->fromWebhook($p2, $h2);

    expect($second->eventId)->not->toBe($first->eventId)
        ->and($second->gatewayReference)->toBe($first->gatewayReference);
});

// ── Codes 3-7 + malformed dispatch ───────────────────────────────────────────

it('returns null for an out-of-scope event code (3-7)', function (int $code): void {
    $payload = (string) json_encode(['Event' => ['Code' => $code, 'Name' => 'SOMETHING'], 'Data' => []]);

    // No signature header needed — codes 3-7 are ignored UNVERIFIED (never reach state).
    expect(mfParser()->fromWebhook($payload, []))->toBeNull();
})->with([3, 4, 5, 6, 7]);

it('dispatches on Event.Name when Event.Code is absent', function (): void {
    $data = mfPayment();
    $sig = (new MyFatoorahHmac(MYFATOORAH_PARSER_SECRET))->signPayment($data);
    $payload = (string) json_encode(['Event' => ['Name' => 'PAYMENT_STATUS_CHANGED'], 'Data' => $data]);

    $event = mfParser()->fromWebhook($payload, ['myfatoorah-signature' => [$sig]]);

    expect($event?->status)->toBe(PaymentStatus::Succeeded);
});

// ── Signature failures (all → WebhookSignatureException → ingress 400) ────────

it('throws when the signature header is absent on an in-scope event', function (): void {
    [$payload] = mfPaymentDelivery(mfPayment());

    mfParser()->fromWebhook($payload, []); // no headers
})->throws(WebhookSignatureException::class);

it('reads the signature header case-insensitively (Laravel lower-cases keys)', function (): void {
    $data = mfPayment();
    $sig = (new MyFatoorahHmac(MYFATOORAH_PARSER_SECRET))->signPayment($data);
    $payload = (string) json_encode(['Event' => ['Code' => 1], 'Data' => $data]);

    // Mixed-case header key still resolves.
    $event = mfParser()->fromWebhook($payload, ['MyFatoorah-Signature' => [$sig]]);

    expect($event?->status)->toBe(PaymentStatus::Succeeded);
});

it('throws on a tampered payment body (signature no longer matches)', function (): void {
    [$payload, $headers] = mfPaymentDelivery(mfPayment());
    $decoded = json_decode($payload, true);
    $decoded['Data']['Invoice']['Status'] = 'PENDING'; // tamper after signing
    $tampered = (string) json_encode($decoded);

    mfParser()->fromWebhook($tampered, $headers);
})->throws(WebhookSignatureException::class);

it('throws when signed with the wrong secret', function (): void {
    [$payload, $headers] = mfPaymentDelivery(mfPayment(), 'a-different-secret');

    mfParser(MYFATOORAH_PARSER_SECRET)->fromWebhook($payload, $headers);
})->throws(WebhookSignatureException::class);

it('throws on an unparseable payload', function (): void {
    mfParser()->fromWebhook('not-json', []);
})->throws(WebhookSignatureException::class);

it('throws on a payload missing the Event envelope', function (): void {
    mfParser()->fromWebhook((string) json_encode(['Data' => []]), []);
})->throws(WebhookSignatureException::class);

// ── fromInquiry (retrieve-based return) + the collapse ───────────────────────

/**
 * A GetPaymentStatus `Data` node for a paid invoice, one attempt.
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function mfInquiry(array $over = []): array
{
    return array_replace_recursive([
        'InvoiceId' => 6409988,
        'InvoiceStatus' => 'Paid',
        'InvoiceValue' => 100.0,
        'InvoiceTransactions' => [[
            'PaymentId' => '07076409988323998875',
            'TransactionStatus' => 'Succss',
            'TransactionDate' => '2026-01-01T00:00:05.000Z',
            'Currency' => 'KWD',
            'PaidCurrency' => 'KWD',
        ]],
    ], $over);
}

it('normalizes a Paid inquiry to Succeeded with the authoritative captured amount', function (): void {
    $event = mfParser()->fromInquiry(mfInquiry(), '07076409988323998875');

    expect($event->type)->toBe('myfatoorah.payment_status_changed') // pinned: same as the webhook
        ->and($event->gatewayReference)->toBe('6409988')
        ->and($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->amountCaptured?->currency())->toBe('KWD')
        ->and($event->amountCaptured?->minorUnits())->toBe(100000)
        ->and($event->alternateReferences)->toBe([]);
});

it('walks InvoiceTransactions[] by PaymentId for a Pending invoice', function (): void {
    $data = mfInquiry([
        'InvoiceStatus' => 'Pending',
        'InvoiceTransactions' => [
            ['PaymentId' => 'ATTEMPT-A', 'TransactionStatus' => 'Failed', 'Currency' => 'KWD'],
            ['PaymentId' => 'ATTEMPT-B', 'TransactionStatus' => 'InProgress', 'Currency' => 'KWD'],
        ],
    ]);

    expect(mfParser()->fromInquiry($data, 'ATTEMPT-A')->status)->toBe(PaymentStatus::Failed)
        ->and(mfParser()->fromInquiry($data, 'ATTEMPT-B')->status)->toBe(PaymentStatus::Processing);
});

it('collapses the webhook and the retrieve-based return onto ONE eventId', function (): void {
    [$payload, $headers] = mfPaymentDelivery(mfPayment());

    $webhook = mfParser()->fromWebhook($payload, $headers);
    $return = mfParser()->fromInquiry(mfInquiry(), '07076409988323998875');

    // Same InvoiceId + same "succeeded:{PaymentId}" component + fixed sentinel →
    // identical id, so the browser return and its later webhook dedupe to one slot.
    expect($return->eventId)->toBe($webhook->eventId)
        ->and($return->gatewayReference)->toBe($webhook->gatewayReference)
        ->and($return->status)->toBe($webhook->status);
});

it('separates two attempts on one invoice by PaymentId in the eventId', function (): void {
    [$p1, $h1] = mfPaymentDelivery(mfPayment(['Transaction' => ['PaymentId' => 'ATTEMPT-1']]));
    [$p2, $h2] = mfPaymentDelivery(mfPayment(['Transaction' => ['PaymentId' => 'ATTEMPT-2']]));

    $first = mfParser()->fromWebhook($p1, $h1);
    $second = mfParser()->fromWebhook($p2, $h2);

    expect($second->eventId)->not->toBe($first->eventId);
});
