<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\Paymob\PaymobConfig;
use Gulf\Payments\Gateways\Paymob\PaymobHmac;
use Gulf\Payments\Gateways\Paymob\PaymobStatusMapper;
use Gulf\Payments\Gateways\Paymob\PaymobWebhookParser;

const PAYMOB_PARSER_SECRET = 'PARSERSECRET000000000000000000';

function makePaymobParser(string $secret = PAYMOB_PARSER_SECRET): PaymobWebhookParser
{
    return new PaymobWebhookParser(
        PaymobConfig::fromArray(['hmac_secret' => $secret]),
        new PaymobStatusMapper,
    );
}

/**
 * A base successful-standalone-payment `obj` node (RESEARCH §4b shape).
 *
 * @param  array<string, mixed>  $over  Shallow overrides.
 * @return array<string, mixed>
 */
function paymobObj(array $over = []): array
{
    return array_replace([
        'amount_cents' => 100000,
        'created_at' => '2024-06-13T11:33:44.592345',
        'currency' => 'EGP',
        'error_occured' => false,
        'has_parent_transaction' => false,
        'id' => 192036465,
        'integration_id' => 4097558,
        'is_3d_secure' => true,
        'is_auth' => false,
        'is_capture' => false,
        'is_refunded' => false,
        'is_standalone_payment' => true,
        'is_voided' => false,
        'order' => ['id' => 217503754, 'merchant_order_id' => null],
        'owner' => 302852,
        'pending' => false,
        'parent_transaction' => null,
        'refunded_amount_cents' => null,
        'captured_amount' => null,
        'source_data' => ['pan' => '2346', 'sub_type' => 'MasterCard', 'type' => 'card'],
        'success' => true,
    ], $over);
}

/**
 * Sign an `obj` node and wrap it into a Transaction Processed POST payload.
 *
 * @param  array<string, mixed>  $obj
 */
function paymobWebhookPayload(array $obj, string $secret = PAYMOB_PARSER_SECRET): string
{
    $hmac = (new PaymobHmac($secret))->signWebhook($obj);

    return (string) json_encode(['type' => 'TRANSACTION', 'obj' => $obj, 'hmac' => $hmac]);
}

/**
 * A flat return query mirroring a webhook `obj` (same logical transaction),
 * signed with the return key map.
 *
 * @param  array<string, mixed>  $obj
 * @return array<string, mixed>
 */
function paymobReturnQuery(array $obj, string $secret = PAYMOB_PARSER_SECRET): array
{
    $order = is_array($obj['order'] ?? null) ? $obj['order'] : [];
    $source = is_array($obj['source_data'] ?? null) ? $obj['source_data'] : [];

    $render = static function (mixed $v): string {
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }

        return $v === null ? '' : (string) $v;
    };

    $query = [
        'amount_cents' => $render($obj['amount_cents']),
        'created_at' => $render($obj['created_at']),
        'currency' => $render($obj['currency']),
        'error_occured' => $render($obj['error_occured']),
        'has_parent_transaction' => $render($obj['has_parent_transaction']),
        'id' => $render($obj['id']),
        'integration_id' => $render($obj['integration_id']),
        'is_3d_secure' => $render($obj['is_3d_secure']),
        'is_auth' => $render($obj['is_auth']),
        'is_capture' => $render($obj['is_capture']),
        'is_refunded' => $render($obj['is_refunded']),
        'is_standalone_payment' => $render($obj['is_standalone_payment']),
        'is_voided' => $render($obj['is_voided']),
        'order_id' => $render($order['id'] ?? null),
        'owner' => $render($obj['owner']),
        'pending' => $render($obj['pending']),
        'parent_transaction' => $render($obj['parent_transaction'] ?? null),
        'refunded_amount_cents' => $render($obj['refunded_amount_cents'] ?? null),
        'captured_amount' => $render($obj['captured_amount'] ?? null),
        'source_data.pan' => $render($source['pan'] ?? null),
        'source_data.sub_type' => $render($source['sub_type'] ?? null),
        'source_data.type' => $render($source['type'] ?? null),
        'success' => $render($obj['success']),
    ];

    $query['hmac'] = (new PaymobHmac($secret))->signReturn($query);

    return $query;
}

it('rejects BOTH channels when no hmac_secret is configured (fail-closed)', function (): void {
    // An empty hmac_secret makes HMAC-SHA512 forgeable by anyone, so the parser must
    // reject every delivery on the webhook AND the browser-return channel rather than
    // "verify" against '' — matching Stripe's no_webhook_secret_configured precedent.
    // Even a delivery validly signed under a real secret is refused here.
    $parser = makePaymobParser('');
    $obj = paymobObj();

    expect(fn () => $parser->fromWebhook(paymobWebhookPayload($obj), []))
        ->toThrow(WebhookSignatureException::class);
    expect(fn () => $parser->fromReturn(paymobReturnQuery($obj), []))
        ->toThrow(WebhookSignatureException::class);
});

it('normalizes a successful webhook: canonical txn id, alternates, covered captured amount', function (): void {
    $obj = paymobObj(['order' => ['id' => 217503754, 'merchant_order_id' => 'ORD-2026-1']]);

    $event = makePaymobParser()->fromWebhook(paymobWebhookPayload($obj), []);

    expect($event)->toBeInstanceOf(NormalizedEvent::class)
        ->and($event->type)->toBe('transaction.processed')
        ->and($event->gatewayReference)->toBe('192036465')
        ->and($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->alternateReferences)->toBe(['217503754', 'ORD-2026-1'])
        ->and($event->amountCaptured?->minorUnits())->toBe(100000)
        ->and($event->amountCaptured?->currency())->toBe('EGP')
        ->and($event->amountRefunded)->toBeNull()
        ->and($event->amountAuthorized)->toBeNull()
        ->and($event->occurredAt->format('Y-m-d\TH:i:s'))->toBe('2024-06-13T11:33:44');
});

it('drops an absent merchant_order_id from the alternate references', function (): void {
    $event = makePaymobParser()->fromWebhook(paymobWebhookPayload(paymobObj()), []);

    expect($event->alternateReferences)->toBe(['217503754']);
});

it('maps an auth-hold landing to RequiresCapture with the covered amount authorized', function (): void {
    $obj = paymobObj(['is_auth' => true, 'is_capture' => false]);

    $event = makePaymobParser()->fromWebhook(paymobWebhookPayload($obj), []);

    expect($event->status)->toBe(PaymentStatus::RequiresCapture)
        ->and($event->amountAuthorized?->minorUnits())->toBe(100000)
        ->and($event->amountCaptured)->toBeNull();
});

it('normalizes a refund CHILD event to the PARENT transaction id', function (): void {
    $obj = paymobObj([
        'id' => 800000001,                 // the child refund txn's own id
        'has_parent_transaction' => true,
        'parent_transaction' => 192036465, // the original payment
        'is_refunded' => true,
        'refunded_amount_cents' => 30000,
    ]);

    $event = makePaymobParser()->fromWebhook(paymobWebhookPayload($obj), []);

    expect($event->gatewayReference)->toBe('192036465') // parent, not the child id
        ->and($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->amountRefunded?->minorUnits())->toBe(30000);
});

it('rejects a signed CHILD webhook whose parent_transaction is empty (Layer 1)', function (): void {
    // has_parent_transaction is HMAC-covered (asserts a parent), but
    // parent_transaction is NOT — an empty pointer would silently fall back to the
    // child's own id and mis-key the row. Layer 1 hard-rejects it.
    $obj = paymobObj([
        'has_parent_transaction' => true,
        'parent_transaction' => null,
        'is_refunded' => true,
    ]);

    makePaymobParser()->fromWebhook(paymobWebhookPayload($obj), []);
})->throws(WebhookSignatureException::class);

it('rejects a signed CHILD webhook whose order id is empty (Layer 1)', function (): void {
    // The SIGNED order.id is the required corroboration anchor for a child event;
    // its absence is a hard reject.
    $obj = paymobObj([
        'has_parent_transaction' => true,
        'parent_transaction' => 192036465,
        'order' => ['id' => null, 'merchant_order_id' => null],
        'is_refunded' => true,
    ]);

    makePaymobParser()->fromWebhook(paymobWebhookPayload($obj), []);
})->throws(WebhookSignatureException::class);

it('accepts a well-formed signed CHILD webhook (parent + order both present)', function (): void {
    // The positive twin of the Layer-1 rejects: parent + order present → the child
    // normalizes to the parent reference (Layer 2's cross-check lives on the gateway).
    $obj = paymobObj([
        'id' => 800000001,
        'has_parent_transaction' => true,
        'parent_transaction' => 192036465,
        'order' => ['id' => 217503754, 'merchant_order_id' => null],
        'is_refunded' => true,
        'refunded_amount_cents' => 30000,
    ]);

    $event = makePaymobParser()->fromWebhook(paymobWebhookPayload($obj), []);

    expect($event->gatewayReference)->toBe('192036465')
        ->and($event->status)->toBe(PaymentStatus::Refunded);
});

it('drops an uncovered refunded amount that exceeds the covered amount (bounds-check)', function (): void {
    $obj = paymobObj([
        'is_refunded' => true,
        'refunded_amount_cents' => 999999, // > amount_cents (100000): not trustworthy
    ]);

    $event = makePaymobParser()->fromWebhook(paymobWebhookPayload($obj), []);

    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->amountRefunded)->toBeNull(); // reconcile supplies the truth
});

it('collapses a return and a webhook for the same transaction onto ONE eventId', function (): void {
    $obj = paymobObj();

    $webhookEvent = makePaymobParser()->fromWebhook(paymobWebhookPayload($obj), []);
    $returnEvent = makePaymobParser()->fromReturn(paymobReturnQuery($obj), []);

    expect($returnEvent->eventId)->toBe($webhookEvent->eventId)
        ->and($returnEvent->gatewayReference)->toBe($webhookEvent->gatewayReference)
        ->and($returnEvent->status)->toBe($webhookEvent->status)
        ->and($returnEvent->type)->toBe('transaction.response')
        ->and($webhookEvent->type)->toBe('transaction.processed');
});

it('separates two distinct partial refunds by folding the cumulative amount into the eventId', function (): void {
    $first = paymobObj(['is_refunded' => true, 'refunded_amount_cents' => 20000]);
    $second = paymobObj(['is_refunded' => true, 'refunded_amount_cents' => 50000]);

    $firstEvent = makePaymobParser()->fromWebhook(paymobWebhookPayload($first), []);
    $secondEvent = makePaymobParser()->fromWebhook(paymobWebhookPayload($second), []);

    expect($secondEvent->eventId)->not->toBe($firstEvent->eventId);
});

it('parses a signed return query', function (): void {
    $event = makePaymobParser()->fromReturn(paymobReturnQuery(paymobObj()), []);

    expect($event->gatewayReference)->toBe('192036465')
        ->and($event->status)->toBe(PaymentStatus::Succeeded);
});

it('tolerates PHP dot→underscore query-param mangling on the source_data.* return keys', function (): void {
    // A REAL Paymob return: PHP rewrites '.' in a param NAME to '_', so the three
    // source_data.* keys arrive underscore-mangled. The signature is computed over
    // the DOTTED keys (what Paymob signs); the mangled arrival must still concat +
    // verify to the same HMAC, else every real return would 400.
    $signed = paymobReturnQuery(paymobObj());

    $mangled = $signed;
    foreach (['pan', 'sub_type', 'type'] as $leaf) {
        $mangled['source_data_'.$leaf] = $signed['source_data.'.$leaf];
        unset($mangled['source_data.'.$leaf]);
    }

    // Concatenation is identical dotted vs. underscore-mangled…
    $hmac = new PaymobHmac(PAYMOB_PARSER_SECRET);
    expect($hmac->concatenateReturn($mangled))->toBe($hmac->concatenateReturn($signed))
        ->and($hmac->verifyReturn($mangled, (string) $signed['hmac']))->toBeTrue();

    // …and the parser accepts the mangled return end-to-end.
    $event = makePaymobParser()->fromReturn($mangled, []);
    expect($event->gatewayReference)->toBe('192036465')
        ->and($event->status)->toBe(PaymentStatus::Succeeded);
});

it('throws WebhookSignatureException on a tampered webhook body', function (): void {
    $obj = paymobObj();
    $payload = paymobWebhookPayload($obj);
    // Tamper the amount AFTER signing.
    $decoded = json_decode($payload, true);
    $decoded['obj']['amount_cents'] = 1;
    $tampered = (string) json_encode($decoded);

    makePaymobParser()->fromWebhook($tampered, []);
})->throws(WebhookSignatureException::class);

it('throws WebhookSignatureException when the webhook hmac is absent', function (): void {
    $payload = (string) json_encode(['type' => 'TRANSACTION', 'obj' => paymobObj()]);

    makePaymobParser()->fromWebhook($payload, []);
})->throws(WebhookSignatureException::class);

it('throws WebhookSignatureException when the return hmac is absent', function (): void {
    $query = paymobReturnQuery(paymobObj());
    unset($query['hmac']);

    makePaymobParser()->fromReturn($query, []);
})->throws(WebhookSignatureException::class);

it('throws WebhookSignatureException when signed with the wrong secret', function (): void {
    $payload = paymobWebhookPayload(paymobObj(), 'a-different-secret');

    makePaymobParser(PAYMOB_PARSER_SECRET)->fromWebhook($payload, []);
})->throws(WebhookSignatureException::class);

it('throws WebhookSignatureException on an unparseable payload', function (): void {
    makePaymobParser()->fromWebhook('not-json', []);
})->throws(WebhookSignatureException::class);
