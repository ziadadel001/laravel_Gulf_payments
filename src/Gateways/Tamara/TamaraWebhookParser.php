<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tamara;

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Support\EventDedup;

/**
 * Owns Tamara webhook VERIFICATION (the tamaraToken HS256 JWT) and the SINGLE
 * normalization of a retrieved order object into a NormalizedEvent (design §6).
 * It occupies the TabbyWebhookParser / MyFatoorahWebhookParser slot, but Tamara's
 * webhook body is only a SIGNAL: the `data[]` amounts are documented-untrustworthy,
 * so the authoritative shape is always the RETRIEVED order (GET /orders/{id}) — an
 * outbound call the GATEWAY makes (it owns http()), exactly the MyFatoorah
 * verify→retrieve→normalize split. This parser therefore does two jobs:
 *
 *  - resolveWebhookOrderId(payload, headers): VERIFY the JWT (fail-closed on an
 *    empty secret FIRST, then the six ordered guards in TamaraJwtVerifier) and
 *    resolve the order_id used as the GET key — claims['order_id'] ?? body['order_id']
 *    (the retrieve is the truth source regardless, §6.1). Any verify failure →
 *    WebhookSignatureException → ingress 400, state untouched.
 *  - fromOrder(order): the ONE normalization owner for BOTH the webhook and the
 *    browser-return channels, so a return collapses onto the webhook's dedupe slot
 *    by construction. Returns NULL for the ignorable `new` status (200-ignore, the
 *    Tabby `created→null` precedent).
 *
 * ── Reference model (design §4/§6.1) — single axis, no re-keying ──────────────
 * gatewayReference is ALWAYS the Tamara order_id (returned SYNCHRONOUSLY by
 * POST /checkout, so creation-time and confirmation-time keys are ONE axis).
 * alternateReferences is ALWAYS [] → WebhookController::ingest()'s alternate-
 * reference loop never runs and the ingress stays byte-identical.
 *
 * ── Dedupe / eventId (design §6.2) — fixed-sentinel (NativeEventDedup ❌) ──────
 * Tamara has no native event id and no per-transition timestamp shared across
 * channels, so the MyFatoorah/Tabby fixed-sentinel design is adopted verbatim: the
 * timestamp axis is EXCLUDED from the key (the DEDUPE_EPOCH constant stands in its
 * place) and per-logical-event uniqueness rides order_id + a status component with
 * a cumulative money discriminator (the Paymob cumulative-component lesson):
 *
 *   | retrieved order status                 | component                       |
 *   | approved                               | approved                        |
 *   | authorised                             | authorised                      |
 *   | partially_captured / fully_captured    | captured:{cumCapturedMinor}     |
 *   | partially_refunded / fully_refunded    | refunded:{cumRefundedMinor}     |
 *   | canceled                               | canceled                        |
 *   | updated (partial authorised-cancel)    | updated:{cumCanceledMinor}      |
 *   | declined                               | declined                        |
 *   | expired                                | expired                         |
 *
 * `approved` and `authorised` are DISTINCT components → distinct slots (two real
 * transitions — their interplay is the state machine's job, not dedupe's). Both
 * channels compute the component from the SAME retrieved order → identical eventId →
 * the (gateway, event_id) slot is claimed at most once. $occurredAt stays REAL (it
 * drives the monotonic guard only; the sentinel lives only inside the key).
 *
 * ── Money discipline (design §6.1, §7.1) ──────────────────────────────────────
 * Amounts come from the order's FIRST-CLASS {amount, currency} fields
 * (captured_amount / refunded_amount / total_amount / canceled_amount) via
 * brick/money — NEVER the webhook data[]. The WEBHOOK channel emits CUMULATIVE
 * figures because applyEventResult OVERLAYS the ledger (SETs, never accumulates) —
 * contrast the refund() PRIMITIVE, which returns the increment because
 * PaymentManager::refund accumulates.
 */
final class TamaraWebhookParser
{
    /**
     * The synthesized event type, IDENTICAL on both channels so observers see ONE
     * logical event type per transition, and matching NO WebhookController side-branch
     * (payout/customer/connect/transfer/dispute/refund-lifecycle all start with a
     * different prefix) — Tamara transitions are MAINLINE. Fixed (not derived from the
     * webhook event_type) so the webhook and its retrieve-based return twin are
     * byte-identical here too (the Tabby `tabby.payment_updated` precedent).
     */
    private const TYPE = 'tamara.order_updated';

    /**
     * The FIXED sentinel fed to EventDedup::key() — NEVER the event time (design
     * §6.2). The webhook and the retrieve-based return share no per-transition
     * timestamp, so the timestamp axis is excluded from the key and this constant
     * stands in its place.
     */
    private const DEDUPE_EPOCH = '2000-01-01T00:00:00+00:00';

    private readonly TamaraJwtVerifier $verifier;

    private readonly EventDedup $dedup;

    /**
     * Mirrors the package's parser convention (Tabby/Stripe/Paymob (config, status[,
     * dedup])): the parser owns verification, building its pure TamaraJwtVerifier from
     * the config's notification_token. EventDedup is a pure helper, injectable for
     * tests but defaulted so the provider's (config, status) binding stays a
     * two-argument call.
     */
    public function __construct(
        TamaraConfig $config,
        private readonly TamaraStatusMapper $status,
        ?EventDedup $dedup = null,
    ) {
        $this->verifier = new TamaraJwtVerifier($config->notificationToken);
        $this->dedup = $dedup ?? new EventDedup;
    }

    /**
     * VERIFY the delivery's tamaraToken JWT and resolve the order_id used as the
     * GET /orders/{id} key. The verify runs BEFORE the gateway's outbound retrieve
     * (and BEFORE the ingest transaction), the security boundary the whole ingress
     * relies on. claims['order_id'] wins; the POST body's order_id is the fallback;
     * the retrieve is the truth source regardless.
     *
     * @param  array<string, mixed>  $headers  Laravel's lower-cased header bag.
     *
     * @throws WebhookSignatureException on any JWT verify failure OR a missing order_id
     */
    public function resolveWebhookOrderId(string $payload, array $headers): string
    {
        // (1) Verify the JWT — fail-closed empty secret, alg-none/RS→HS confusion,
        // tampered signature, exp/nbf are all rejected here (WebhookSignatureException).
        $claims = $this->verifier->verify($headers);

        /** @var mixed $decoded */
        $decoded = json_decode($payload, true);
        $body = is_array($decoded) ? $decoded : [];

        // (2) order_id: the JWT claim first, then the POST body. Either way it is only
        // the GET key — GET /orders/{id} is the authoritative shape.
        $orderId = $this->str($claims['order_id'] ?? null);
        if ($orderId === '') {
            $orderId = $this->str($body['order_id'] ?? null);
        }

        if ($orderId === '') {
            throw WebhookSignatureException::for('tamara', 'missing_order_id');
        }

        return $orderId;
    }

    /**
     * Normalize a retrieved Tamara order (GET /orders/{id}) into a NormalizedEvent —
     * the SAME owner for the webhook and the browser-return channels, so a return
     * collapses onto the webhook's dedupe slot by construction. Returns NULL for the
     * ignorable `new` status (an order the initiation row already covers).
     *
     * @param  array<string, mixed>  $order  The retrieved Tamara order object.
     */
    public function fromOrder(array $order): ?NormalizedEvent
    {
        $rawStatus = $this->normalizeStatus($this->str($order['status'] ?? null));

        // `new` carries no information beyond the initiation row → 200-ignore (the
        // parser gates BEFORE the mapper, which throws on `new` by design).
        if ($this->status->isIgnorableStatus($rawStatus)) {
            return null;
        }

        $orderId = $this->str($order['order_id'] ?? null);
        $currency = $this->currency($order);

        $status = $this->status->fromOrderStatus($rawStatus, [
            'gateway_reference' => $orderId,
            'type' => self::TYPE,
        ]);

        // Cumulative minor-unit ledgers from the order's FIRST-CLASS amount objects —
        // reused for the amounts AND the dedupe component.
        $capturedMinor = $this->amountMinor($order, 'captured_amount', $currency);
        $refundedMinor = $this->amountMinor($order, 'refunded_amount', $currency);
        $canceledMinor = $this->amountMinor($order, 'canceled_amount', $currency);
        $authorizedMinor = max(0, $this->amountMinor($order, 'total_amount', $currency) - $canceledMinor);

        return new NormalizedEvent(
            eventId: $this->dedup->key(
                'tamara',
                $orderId,
                $this->statusComponent($rawStatus, $capturedMinor, $refundedMinor, $canceledMinor),
                new \DateTimeImmutable(self::DEDUPE_EPOCH),
            ),
            type: self::TYPE,
            gatewayReference: $orderId,
            status: $status,
            occurredAt: $this->occurredAt($order),
            // RequiresCapture family (authorised / partially_captured / updated): the
            // currently-held amount = total − canceled.
            amountAuthorized: $status === PaymentStatus::RequiresCapture
                ? $this->moneyMinor($authorizedMinor, $currency)
                : null,
            // CUMULATIVE captured / refunded (overlay semantics) whenever present, so
            // an order_captured / order_refunded webhook lands the ledger even if the
            // capture()/refund() primitive was not the trigger.
            amountCaptured: $capturedMinor > 0 ? $this->moneyMinor($capturedMinor, $currency) : null,
            amountRefunded: $refundedMinor > 0 ? $this->moneyMinor($refundedMinor, $currency) : null,
            raw: $order,
            // Single-axis reference model (design §4/§6.1): order_id round-trips
            // through every channel, so the row is never re-keyed.
            alternateReferences: [],
        );
    }

    /**
     * The EventDedup status component (design §6.2): keyed on the NORMALIZED RAW
     * status (not the mapped PaymentStatus — three raw statuses collapse to
     * RequiresCapture but need DISTINCT slots), with a cumulative money discriminator
     * so two distinct partials never collide under one order_id. Both channels compute
     * the identical value → collapse.
     */
    private function statusComponent(string $rawStatus, int $capturedMinor, int $refundedMinor, int $canceledMinor): string
    {
        return match ($rawStatus) {
            'approved' => 'approved',
            'authorised' => 'authorised',
            'partially_captured', 'fully_captured' => 'captured:'.$capturedMinor,
            'partially_refunded', 'fully_refunded' => 'refunded:'.$refundedMinor,
            'canceled' => 'canceled',
            'updated' => 'updated:'.$canceledMinor,
            'declined' => 'declined',
            'expired' => 'expired',
            // Unreachable (fromOrderStatus would have thrown), but keep the key total.
            default => $rawStatus,
        };
    }

    /**
     * The order currency, upper-cased — total_amount.currency first (every order
     * carries it), then a top-level `currency`. '' when unresolvable.
     *
     * @param  array<string, mixed>  $order
     */
    private function currency(array $order): string
    {
        $total = $order['total_amount'] ?? null;
        if (is_array($total)) {
            $currency = $this->str($total['currency'] ?? null);
            if ($currency !== '') {
                return strtoupper($currency);
            }
        }

        return strtoupper($this->str($order['currency'] ?? null));
    }

    /**
     * The integer minor units of a first-class {amount, currency} order field
     * (captured_amount / refunded_amount / total_amount / canceled_amount) via
     * brick/money — deterministic scale, never a binary float. Absent / non-object /
     * over-precise → 0 (reconcile then supplies truth).
     *
     * @param  array<string, mixed>  $order
     */
    private function amountMinor(array $order, string $key, string $currency): int
    {
        $node = $order[$key] ?? null;
        if (! is_array($node) || $currency === '') {
            return 0;
        }

        $amount = $node['amount'] ?? null;
        if (! is_scalar($amount)) {
            return 0;
        }

        try {
            return Money::of((string) $amount, $currency)->minorUnits();
        } catch (\Throwable) {
            return 0;
        }
    }

    private function moneyMinor(int $minor, string $currency): ?Money
    {
        if ($currency === '') {
            return null;
        }

        return Money::ofMinor($minor, $currency);
    }

    /**
     * occurredAt = order.updated_at ?? created_at ?? now-UTC (design §6.1). Both
     * channels read the same order fields → identical timestamps → the strict `<`
     * stale guard never drops a cross-channel twin.
     *
     * @param  array<string, mixed>  $order
     */
    private function occurredAt(array $order): \DateTimeInterface
    {
        $timestamp = $this->str($order['updated_at'] ?? null);
        if ($timestamp === '') {
            $timestamp = $this->str($order['created_at'] ?? null);
        }

        if ($timestamp === '') {
            return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        }

        try {
            return new \DateTimeImmutable($timestamp, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        }
    }

    /**
     * The lowercase, whitespace→underscore-folded status — the single point that
     * reconciles Tamara's inconsistent spacing/casing ("fully captured" vs
     * `fully_captured`) so the component table and the ignorable-`new` check agree
     * with TamaraStatusMapper's own fold.
     */
    private function normalizeStatus(string $status): string
    {
        $trimmed = trim($status);
        if ($trimmed === '') {
            return '';
        }

        return (string) preg_replace('/\s+/', '_', strtolower($trimmed));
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
