<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Gateways\PayPal\PayPalStatusMapper;
use Gulf\Payments\Gateways\PayPal\PayPalWebhookParser;

/**
 * v2.11.0 (PayPal) — the PayPalWebhookParser contract: the single normalize owner (fromOrder)
 * over a RETRIEVED order object, and the webhook envelope → order id resolution (resolveOrderId).
 * Covers the null-ignore initiation states, APPROVED → Processing, COMPLETED capture → Succeeded +
 * cumulative amountCaptured, the refund F1 posture (amountRefunded null when refunds[] absent,
 * cumulative when present), single-axis alternateReferences === [], eventId determinism + the §4.3
 * components, and resolveOrderId for each event family + null for the unknown.
 *
 * Distinct const/function names (Pest single-process) — the `ppp*` prefix.
 */
const PPP_ORDER_ID = 'ORDER-9XY-000001';

function pppParser(): PayPalWebhookParser
{
    return new PayPalWebhookParser(new PayPalStatusMapper);
}

/**
 * A retrieved PayPal Orders v2 order object.
 *
 * @param  list<array<string, mixed>>  $captures
 * @param  list<array<string, mixed>>  $auths
 * @param  list<array<string, mixed>>|null  $refunds  null → the refunds[] key is ABSENT (the "not exposed" signal)
 * @return array<string, mixed>
 */
function pppOrder(string $intent, string $status, array $captures = [], array $auths = [], ?array $refunds = null): array
{
    $payments = [];
    if ($captures !== []) {
        $payments['captures'] = $captures;
    }
    if ($auths !== []) {
        $payments['authorizations'] = $auths;
    }
    if ($refunds !== null) {
        $payments['refunds'] = $refunds;
    }

    return [
        'id' => PPP_ORDER_ID,
        'intent' => $intent,
        'status' => $status,
        'update_time' => '2024-06-01T12:00:00Z',
        'create_time' => '2024-06-01T11:59:00Z',
        'purchase_units' => [[
            'amount' => ['currency_code' => 'USD', 'value' => '100.00'],
            'payments' => $payments,
        ]],
    ];
}

/**
 * @return array<string, mixed>
 */
function pppCapture(string $status, string $value = '100.00'): array
{
    return ['id' => 'CAP-'.$status, 'status' => $status, 'amount' => ['currency_code' => 'USD', 'value' => $value]];
}

/**
 * @return array<string, mixed>
 */
function pppRefund(string $value = '40.00'): array
{
    return ['id' => 'RF-1', 'status' => 'COMPLETED', 'amount' => ['currency_code' => 'USD', 'value' => $value]];
}

// ── null-ignore initiation states ─────────────────────────────────────────────

it('fromOrder null-ignores the initiation order statuses', function (string $status): void {
    expect(pppParser()->fromOrder(pppOrder('CAPTURE', $status)))->toBeNull();
})->with(['CREATED', 'SAVED', 'PAYER_ACTION_REQUIRED']);

// ── APPROVED → Processing (the reactor-pending state) ─────────────────────────

it('normalizes an APPROVED order to a Processing event, single-axis, no amounts', function (): void {
    $event = pppParser()->fromOrder(pppOrder('CAPTURE', 'APPROVED'));

    expect($event)->toBeInstanceOf(NormalizedEvent::class);
    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Processing)
        ->and($event->type)->toBe('paypal.order_updated')
        ->and($event->gatewayReference)->toBe(PPP_ORDER_ID)
        ->and($event->alternateReferences)->toBe([])           // single-axis (§0.7)
        ->and($event->amountCaptured)->toBeNull()
        ->and($event->amountRefunded)->toBeNull()
        ->and($event->occurredAt->format('Y-m-d'))->toBe('2024-06-01');
});

// ── COMPLETED capture → Succeeded + cumulative amountCaptured ─────────────────

it('normalizes a COMPLETED capture to Succeeded with the CUMULATIVE amountCaptured', function (): void {
    $order = pppOrder('CAPTURE', 'COMPLETED', [pppCapture('COMPLETED', '60.00'), pppCapture('COMPLETED', '40.00')]);

    $event = pppParser()->fromOrder($order);

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->amountCaptured?->minorUnits())->toBe(10000)   // 60 + 40, cumulative
        ->and($event->amountCaptured?->currency())->toBe('USD')
        ->and($event->amountRefunded)->toBeNull();                  // refunds[] absent → null
});

// ── The refund F1 posture: amountRefunded null when refunds[] absent, cumulative when present ──

it('keeps amountRefunded null on a PARTIALLY_REFUNDED capture when refunds[] is NOT exposed', function (): void {
    $order = pppOrder('CAPTURE', 'COMPLETED', [pppCapture('PARTIALLY_REFUNDED')]);

    $event = pppParser()->fromOrder($order);

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::PartiallyRefunded)
        ->and($event->amountRefunded)->toBeNull()                  // the Tap-F1 status-confirm posture
        ->and($event->amountCaptured?->minorUnits())->toBe(10000); // the ever-captured total stays
});

it('surfaces the CUMULATIVE amountRefunded when refunds[] IS exposed', function (): void {
    $order = pppOrder('CAPTURE', 'COMPLETED', [pppCapture('REFUNDED')], [], [pppRefund('100.00')]);

    $event = pppParser()->fromOrder($order);

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->amountRefunded?->minorUnits())->toBe(10000)
        ->and($event->amountRefunded?->currency())->toBe('USD');
});

// ── AUTHORIZE flow → RequiresCapture ──────────────────────────────────────────

it('normalizes an AUTHORIZE order with an active hold to RequiresCapture', function (): void {
    $order = pppOrder('AUTHORIZE', 'COMPLETED', [], [['id' => 'AUTH-1', 'status' => 'CREATED', 'amount' => ['currency_code' => 'USD', 'value' => '100.00']]]);

    $event = pppParser()->fromOrder($order);

    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::RequiresCapture)
        ->and($event->amountCaptured)->toBeNull();   // nothing captured yet
});

// ── eventId determinism + the §4.3 components ─────────────────────────────────

it('is deterministic — the identical order yields the identical eventId', function (): void {
    $order = pppOrder('CAPTURE', 'COMPLETED', [pppCapture('COMPLETED')]);

    $one = pppParser()->fromOrder($order);
    $two = pppParser()->fromOrder($order);

    /** @var NormalizedEvent $one */
    /** @var NormalizedEvent $two */
    expect($two->eventId)->toBe($one->eventId);
});

it('discriminates successive partial captures by the cumulative-minor component', function (): void {
    $first = pppParser()->fromOrder(pppOrder('AUTHORIZE', 'COMPLETED', [pppCapture('COMPLETED', '40.00')], [['id' => 'A', 'status' => 'PARTIALLY_CAPTURED']]));
    $second = pppParser()->fromOrder(pppOrder('AUTHORIZE', 'COMPLETED', [pppCapture('COMPLETED', '80.00')], [['id' => 'A', 'status' => 'PARTIALLY_CAPTURED']]));

    /** @var NormalizedEvent $first */
    /** @var NormalizedEvent $second */
    expect($first->status)->toBe(PaymentStatus::RequiresCapture)
        ->and($second->eventId)->not->toBe($first->eventId);   // requires_capture:4000 ≠ requires_capture:8000
});

it('collapses an approved and a captured transition into DIFFERENT slots', function (): void {
    $approved = pppParser()->fromOrder(pppOrder('CAPTURE', 'APPROVED'));
    $captured = pppParser()->fromOrder(pppOrder('CAPTURE', 'COMPLETED', [pppCapture('COMPLETED')]));

    /** @var NormalizedEvent $approved */
    /** @var NormalizedEvent $captured */
    expect($captured->eventId)->not->toBe($approved->eventId);
});

// ── resolveOrderId — every event family + the unknown ─────────────────────────

it('resolves CHECKOUT.ORDER.* to resource.id', function (string $type): void {
    $event = ['event_type' => $type, 'resource' => ['id' => PPP_ORDER_ID]];

    expect(pppParser()->resolveOrderId($event))->toBe(PPP_ORDER_ID);
})->with(['CHECKOUT.ORDER.APPROVED', 'CHECKOUT.ORDER.COMPLETED']);

it('resolves PAYMENT.CAPTURE.* to supplementary_data.related_ids.order_id', function (): void {
    $event = [
        'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
        'resource' => ['id' => 'CAP-1', 'supplementary_data' => ['related_ids' => ['order_id' => PPP_ORDER_ID]]],
    ];

    expect(pppParser()->resolveOrderId($event))->toBe(PPP_ORDER_ID);
});

it('resolves PAYMENT.AUTHORIZATION.* via the links[rel=up] chain when related_ids is absent', function (): void {
    $event = [
        'event_type' => 'PAYMENT.AUTHORIZATION.CREATED',
        'resource' => ['id' => 'AUTH-1', 'links' => [
            ['rel' => 'self', 'href' => 'https://api-m.paypal.com/v2/payments/authorizations/AUTH-1'],
            ['rel' => 'up', 'href' => 'https://api-m.paypal.com/v2/checkout/orders/'.PPP_ORDER_ID],
        ]],
    ];

    expect(pppParser()->resolveOrderId($event))->toBe(PPP_ORDER_ID);
});

it('returns null for an unknown / uninteresting event type', function (): void {
    expect(pppParser()->resolveOrderId(['event_type' => 'BILLING.SUBSCRIPTION.CREATED', 'resource' => ['id' => 'I-1']]))->toBeNull()
        ->and(pppParser()->resolveOrderId(['event_type' => 'CHECKOUT.ORDER.APPROVED', 'resource' => []]))->toBeNull();
});
