<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\PayPal;

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Support\EventDedup;

/**
 * The SINGLE normalize owner for the PayPal driver (design §4.2/§4.3): it turns a
 * RETRIEVED Orders v2 order object into the package's canonical NormalizedEvent, and it
 * resolves an inbound webhook envelope down to the order id the truth-GET must fetch. The
 * webhook channel, the browser-return channel and the retrieve() projection all funnel
 * through fromOrder(), so the cross-channel dedupe collapse holds by construction.
 *
 * ── Webhook = SIGNAL, order = TRUTH (design §4.2) ─────────────────────────────
 * PayPalGateway::parseWebhook VERIFIES the delivery (PayPalWebhookVerifier), then hands the
 * RAW event here only to RESOLVE the order id (resolveOrderId) — never to read money/status
 * off the event body. The gateway then GETs GET /v2/checkout/orders/{id} and hands the
 * retrieved order to fromOrder(). This mirrors the shipped Tamara webhook-as-signal posture.
 *
 * ── Reference model (design §0.7/§4.1) — SINGLE-AXIS order id, no re-keying ────
 * gatewayReference = the order id end to end (the create call returns it, the browser return
 * carries it as `token`, every webhook resolves to it). alternateReferences is ALWAYS [] →
 * WebhookController::ingest()'s alternate-reference loop stays dormant and the ingress is
 * byte-identical. The nested capture / authorization / refund ids ride in `raw`, never the key.
 *
 * ── The refund posture (design §4.2/§4.3) — the Tap-F1 fix baked in ───────────
 * amountCaptured is the CUMULATIVE captured minor units (overlay-safe: the transitioner SETs,
 * never accumulates). amountRefunded is the CUMULATIVE refunded minor units WHEN the order GET
 * exposes purchase_units[].payments.refunds[] — else NULL (status-confirm only), so a webhook
 * that cannot see the refund total never regresses the ledger under the ABSOLUTE overlay.
 *
 * ── Dedupe / eventId (design §4.3) — fixed sentinel (NativeEventDedup ❌) ──────
 * The return channel carries only the CONSTANT order id (no per-transition id), so both
 * channels synthesize the MyFatoorah/Tabby/Tamara/Tap fixed-sentinel eventId off the SAME
 * retrieved order (cumulative-minor discriminators keep successive partials in distinct
 * slots). The native `WH-…` id rides in `raw` for observability only. occurredAt stays REAL
 * (update_time ?? create_time ?? now-UTC) and drives only the monotonic stale guard.
 */
final class PayPalWebhookParser
{
    /**
     * The synthesized event type — IDENTICAL on both channels so observers see ONE logical
     * type per transition, and matching NO WebhookController side-branch (payout / customer /
     * connect / transfer / dispute prefixes all differ) → PayPal transitions are MAINLINE.
     */
    private const TYPE = 'paypal.order_updated';

    /**
     * The FIXED sentinel fed to EventDedup::key() — NEVER the event time (design §4.3). The
     * two confirmation channels share no per-transition timestamp, so the timestamp axis is
     * excluded from the key and this constant stands in its place.
     */
    private const DEDUPE_EPOCH = '2000-01-01T00:00:00+00:00';

    private readonly EventDedup $dedup;

    /**
     * Mirrors the package's parser convention ((status[, dedup])). Unlike the HMAC drivers'
     * parsers, PayPal's verification lives entirely in the separate PayPalWebhookVerifier (it owns
     * the cert cache + the postback I/O), so the parser needs no config/secret here — it only
     * normalizes an already-retrieved order. EventDedup is a pure helper, injectable for tests but
     * defaulted so the provider binding stays a one-argument call.
     */
    public function __construct(
        private readonly PayPalStatusMapper $status,
        ?EventDedup $dedup = null,
    ) {
        $this->dedup = $dedup ?? new EventDedup;
    }

    /**
     * THE single normalize owner (design §4.2/§4.3): map a retrieved Orders v2 order onto a
     * NormalizedEvent, or NULL for the initiation states the webhook/return channels 200-ignore
     * (CREATED / SAVED / PAYER_ACTION_REQUIRED — the mapper returns null). Called on BOTH
     * channels AND the retrieve() projection so their eventIds collapse by construction.
     *
     * @param  array<string, mixed>  $order  A PayPal Orders v2 order object.
     *
     * @throws UnmappedGatewayStatus loud on any unrecognized status on any axis.
     */
    public function fromOrder(array $order): ?NormalizedEvent
    {
        $status = $this->status->fromOrder($order);
        if ($status === null) {
            return null;
        }

        $orderId = $this->str($order['id'] ?? null);
        $currency = $this->orderCurrency($order);
        $capturedMinor = $this->status->cumulativeCapturedMinor($order);
        $refundedMinor = $this->status->cumulativeRefundedMinor($order);

        // amountCaptured: the CUMULATIVE captured total (overlay-safe) whenever any capture
        // has landed; else null (an approved-but-uncaptured order holds no funds).
        $amountCaptured = $capturedMinor > 0 && $currency !== ''
            ? Money::ofMinor($capturedMinor, $currency)
            : null;

        // amountRefunded: the CUMULATIVE refunded total when refunds[] is exposed, else NULL
        // (the Tap-F1 status-confirm posture — NEVER a per-refund increment under the overlay).
        $amountRefunded = $refundedMinor !== null && $currency !== ''
            ? Money::ofMinor($refundedMinor, $currency)
            : null;

        return new NormalizedEvent(
            eventId: $this->dedup->key(
                'paypal',
                $orderId,
                $this->statusComponent($status, $order, $capturedMinor, $refundedMinor),
                new \DateTimeImmutable(self::DEDUPE_EPOCH),
            ),
            type: self::TYPE,
            gatewayReference: $orderId,
            status: $status,
            occurredAt: $this->occurredAt($order),
            amountCaptured: $amountCaptured,
            amountRefunded: $amountRefunded,
            raw: $order,
            // Single-axis reference model (§0.7): the order id round-trips through every channel.
            alternateReferences: [],
        );
    }

    /**
     * Resolve the order id a verified webhook envelope refers to (design §4.2): CHECKOUT.ORDER.*
     * → resource.id; PAYMENT.CAPTURE.* / PAYMENT.AUTHORIZATION.* →
     * resource.supplementary_data.related_ids.order_id, falling back to the links[rel=up] chain;
     * anything else → null (the gateway 200-ignores and the reconcile sweep self-heals).
     *
     * @param  array<string, mixed>  $event  The decoded webhook envelope { id, event_type, resource }.
     */
    public function resolveOrderId(array $event): ?string
    {
        $type = strtoupper($this->str($event['event_type'] ?? null));
        $resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];

        if (str_starts_with($type, 'CHECKOUT.ORDER.')) {
            $id = $this->str($resource['id'] ?? null);

            return $id !== '' ? $id : null;
        }

        if (str_starts_with($type, 'PAYMENT.CAPTURE.') || str_starts_with($type, 'PAYMENT.AUTHORIZATION.')) {
            $related = $this->relatedOrderId($resource);
            if ($related !== '') {
                return $related;
            }

            $fromLinks = $this->orderIdFromLinks($resource);

            return $fromLinks !== '' ? $fromLinks : null;
        }

        return null;
    }

    /**
     * The §4.3 eventId status component: the mapped status EXTENDED with a cumulative-minor
     * discriminator so distinct transitions of ONE order never collide while a true redelivery
     * (identical bytes) does. Both channels compute the identical value off the SAME retrieved
     * order → the cross-channel collapse holds.
     *
     * @param  array<string, mixed>  $order
     */
    private function statusComponent(PaymentStatus $status, array $order, int $capturedMinor, ?int $refundedMinor): string
    {
        return match ($status) {
            PaymentStatus::Processing => $this->hasPendingCapture($order) ? 'capture_pending' : 'approved',
            PaymentStatus::RequiresCapture => 'requires_capture:'.$capturedMinor,
            PaymentStatus::Succeeded => 'succeeded:'.$capturedMinor,
            PaymentStatus::PartiallyRefunded => $refundedMinor !== null ? 'refunded:'.$refundedMinor : 'partially_refunded',
            PaymentStatus::Refunded => $refundedMinor !== null ? 'refunded:'.$refundedMinor : 'refunded',
            PaymentStatus::Canceled => 'canceled',
            PaymentStatus::Failed => 'failed',
            default => $status->value,
        };
    }

    /**
     * occurredAt = order.update_time ?? order.create_time ?? now-UTC (design §4.2). Both
     * channels read the SAME field → identical timestamps → the strict `<` stale guard never
     * drops a cross-channel twin. A wrong value never breaks the collapse (the dedupe uses the
     * fixed sentinel).
     *
     * @param  array<string, mixed>  $order
     */
    private function occurredAt(array $order): \DateTimeInterface
    {
        foreach (['update_time', 'create_time'] as $key) {
            $value = $this->str($order[$key] ?? null);
            if ($value !== '') {
                try {
                    return new \DateTimeImmutable($value);
                } catch (\Exception) {
                    // fall through to now-UTC
                }
            }
        }

        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * Whether any capture on the order is PENDING (eCheck-style) — drives the `capture_pending`
     * eventId component so a pending-capture Processing never collapses with an approved one.
     *
     * @param  array<string, mixed>  $order
     */
    private function hasPendingCapture(array $order): bool
    {
        foreach ($this->captures($order) as $capture) {
            if (is_array($capture) && strtoupper($this->str($capture['status'] ?? null)) === 'PENDING') {
                return true;
            }
        }

        return false;
    }

    /**
     * The order currency, resolved from the first available amount object: purchase unit total,
     * then a capture / authorization / refund amount. '' when unresolvable.
     *
     * @param  array<string, mixed>  $order
     */
    private function orderCurrency(array $order): string
    {
        $unit = $this->purchaseUnit($order);

        $candidates = [
            $unit['amount'] ?? null,
            $this->firstAmount($this->captures($order)),
            $this->firstAmount($this->authorizations($order)),
            $this->firstAmount($this->refunds($order)),
        ];

        foreach ($candidates as $amount) {
            if (is_array($amount)) {
                $currency = $this->str($amount['currency_code'] ?? null);
                if ($currency !== '') {
                    return strtoupper($currency);
                }
            }
        }

        return '';
    }

    /**
     * The first `amount` object across a list of capture/authorization/refund nodes.
     *
     * @param  list<mixed>  $nodes
     * @return array<string, mixed>|null
     */
    private function firstAmount(array $nodes): ?array
    {
        foreach ($nodes as $node) {
            if (is_array($node) && is_array($node['amount'] ?? null)) {
                /** @var array<string, mixed> $amount */
                $amount = $node['amount'];

                return $amount;
            }
        }

        return null;
    }

    /**
     * resource.supplementary_data.related_ids.order_id, '' when absent.
     *
     * @param  array<string, mixed>  $resource
     */
    private function relatedOrderId(array $resource): string
    {
        $supplementary = $resource['supplementary_data'] ?? null;
        if (! is_array($supplementary)) {
            return '';
        }

        $related = $supplementary['related_ids'] ?? null;
        if (! is_array($related)) {
            return '';
        }

        return $this->str($related['order_id'] ?? null);
    }

    /**
     * Walk resource.links for rel=up and extract the order id from a
     * …/v2/checkout/orders/{id} href (design §4.2 needle). '' when unresolvable.
     *
     * @param  array<string, mixed>  $resource
     */
    private function orderIdFromLinks(array $resource): string
    {
        $links = $resource['links'] ?? null;
        if (! is_array($links)) {
            return '';
        }

        foreach ($links as $link) {
            if (! is_array($link) || strtolower($this->str($link['rel'] ?? null)) !== 'up') {
                continue;
            }

            $href = $this->str($link['href'] ?? null);
            $marker = '/checkout/orders/';
            $pos = strpos($href, $marker);
            if ($pos === false) {
                continue;
            }

            $tail = substr($href, $pos + strlen($marker));
            $id = explode('?', explode('/', $tail)[0])[0];
            if ($id !== '') {
                return $id;
            }
        }

        return '';
    }

    /**
     * The first purchase unit, or [] when absent.
     *
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private function purchaseUnit(array $order): array
    {
        $units = $order['purchase_units'] ?? null;
        if (! is_array($units) || $units === []) {
            return [];
        }

        $first = array_values($units)[0] ?? null;

        return is_array($first) ? $first : [];
    }

    /**
     * @param  array<string, mixed>  $order
     * @return list<mixed>
     */
    private function captures(array $order): array
    {
        return $this->payments($order, 'captures');
    }

    /**
     * @param  array<string, mixed>  $order
     * @return list<mixed>
     */
    private function authorizations(array $order): array
    {
        return $this->payments($order, 'authorizations');
    }

    /**
     * @param  array<string, mixed>  $order
     * @return list<mixed>
     */
    private function refunds(array $order): array
    {
        return $this->payments($order, 'refunds');
    }

    /**
     * A named list under purchase_units[0].payments, or [] when absent.
     *
     * @param  array<string, mixed>  $order
     * @return list<mixed>
     */
    private function payments(array $order, string $key): array
    {
        $payments = $this->purchaseUnit($order)['payments'] ?? null;
        if (! is_array($payments)) {
            return [];
        }

        $list = $payments[$key] ?? null;

        return is_array($list) ? array_values($list) : [];
    }

    private function str(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null || is_array($value)) {
            return '';
        }

        return (string) $value;
    }
}
