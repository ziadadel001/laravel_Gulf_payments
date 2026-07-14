<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\Tap\TapConfig;
use Gulf\Payments\Gateways\Tap\TapErrorMapper;
use Gulf\Payments\Gateways\Tap\TapGateway;
use Gulf\Payments\Gateways\Tap\TapHashstring;
use Gulf\Payments\Gateways\Tap\TapStatusMapper;
use Gulf\Payments\Gateways\Tap\TapWebhookParser;
use Illuminate\Support\Facades\Http;

/**
 * The MEDIUM audit finding (security): Tap's `hashstring` covers the refund object's OWN id
 * (x_id, re_…) but NOT its `charge_id`, and the parser re-keys the canonical reference to that
 * unsigned `charge_id` and forces Refunded. So a genuinely-signed refund webhook (captured
 * WITHOUT the secret) could be retargeted at an UNRELATED victim charge to flip it to Refunded.
 * TapGateway::parseWebhook now corroborates the refund's authoritative `charge_id` via
 * GET /v2/refunds/{re_id} (keyed on the SIGNED refund id) — the Paymob corroborateChildParent
 * analogue. Distinct const/function names (Pest single-process).
 */
const TAP_CORR_SECRET = 'sk_test_tap_corroboration_00001';

function tapCorrGateway(): TapGateway
{
    $config = TapConfig::fromArray(['secret_key' => TAP_CORR_SECRET, 'base_url' => 'https://api.tap.company']);
    $status = new TapStatusMapper;

    return new TapGateway($config, $status, new TapErrorMapper, new TapWebhookParser($config, $status));
}

/**
 * A genuinely-signed refund webhook (the body IS the refund object). The `hashstring` is valid
 * regardless of `charge_id` because Tap does not sign that field — which is exactly the vector.
 *
 * @return array{payload: string, headers: array<string, list<string>>}
 */
function tapCorrRefundWebhook(string $refundId, string $chargeId): array
{
    $object = [
        'id' => $refundId,
        'status' => 'REFUNDED',
        'amount' => '5.000',
        'currency' => 'KWD',
        'charge_id' => $chargeId,
        'reference' => ['gateway' => 'gw_1', 'payment' => 'pay_1'],
        'transaction' => ['created' => '1662544525491'],
    ];

    return [
        'payload' => (string) json_encode($object),
        'headers' => ['hashstring' => [(new TapHashstring(TAP_CORR_SECRET))->sign($object)]],
    ];
}

it('ACCEPTS a refund webhook whose delivered charge_id matches the authoritative refund record', function (): void {
    Http::fake(['*/v2/refunds/*' => Http::response(['id' => 're_ok', 'charge_id' => 'chg_genuine', 'status' => 'REFUNDED'], 200)]);

    $wh = tapCorrRefundWebhook('re_ok', 'chg_genuine');
    $event = tapCorrGateway()->parseWebhook($wh['payload'], $wh['headers']);

    expect($event)->toBeInstanceOf(NormalizedEvent::class);
    /** @var NormalizedEvent $event */
    expect($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->gatewayReference)->toBe('chg_genuine');

    Http::assertSent(fn ($r): bool => str_contains($r->url(), '/v2/refunds/re_ok'));
});

it('REJECTS a refund webhook whose (unsigned) charge_id was retargeted at a victim charge', function (): void {
    // The webhook is validly signed (over the refund's own id), but charge_id was swapped to a
    // victim. The authoritative refund record points at the attacker's REAL charge → mismatch.
    Http::fake(['*/v2/refunds/*' => Http::response(['id' => 're_evil', 'charge_id' => 'chg_attacker_own', 'status' => 'REFUNDED'], 200)]);

    $wh = tapCorrRefundWebhook('re_evil', 'chg_VICTIM');

    expect(fn () => tapCorrGateway()->parseWebhook($wh['payload'], $wh['headers']))
        ->toThrow(WebhookSignatureException::class, 'refund_charge_mismatch');
});

it('surfaces an unknown/forged refund id (Tap 4xx) as a signature-class rejection', function (): void {
    Http::fake(['*/v2/refunds/*' => Http::response(['errors' => [['code' => 'not_found']]], 404)]);

    $wh = tapCorrRefundWebhook('re_forged', 'chg_VICTIM');

    expect(fn () => tapCorrGateway()->parseWebhook($wh['payload'], $wh['headers']))
        ->toThrow(WebhookSignatureException::class, 'refund_corroboration_failed');
});

it('does NOT corroborate (no extra fetch) for a normal charge webhook', function (): void {
    Http::fake();

    $object = [
        'id' => 'chg_normal',
        'amount' => '3.000',
        'currency' => 'KWD',
        'status' => 'CAPTURED',
        'reference' => ['gateway' => 'gw_1', 'payment' => 'pay_1'],
        'transaction' => ['created' => '1662544525491'],
    ];
    $headers = ['hashstring' => [(new TapHashstring(TAP_CORR_SECRET))->sign($object)]];

    $event = tapCorrGateway()->parseWebhook((string) json_encode($object), $headers);

    expect($event)->toBeInstanceOf(NormalizedEvent::class)
        ->and($event->gatewayReference)->toBe('chg_normal');

    Http::assertNothingSent(); // the corroboration GET fires only on the refund path
});
