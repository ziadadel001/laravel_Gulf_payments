<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Fawry;

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Support\EventDedup;

/**
 * Owns Fawry inbound VERIFICATION (the Notification V2 `messageSignature` — a PLAIN
 * secret-suffixed SHA-256, NOT HMAC, via FawrySignature) and the SINGLE normalization of a
 * Fawry Notification V2 / Status V2 body into a NormalizedEvent (design §3.4–§3.6). It
 * occupies the TapWebhookParser / ApsWebhookParser slot, and — like Paymob/Tap — the WEBHOOK
 * body IS the authoritative object: the `messageSignature` covers reference / amounts /
 * orderStatus / paymentMethod, so money, currency and status are gateway-grade the instant
 * `hash_equals` passes and `parseWebhook` stays a PURE verify+normalize (no inline retrieve,
 * no HTTP inside the ingest transaction). Reconciliation-by-retrieve is the RETURN channel's
 * job (§3.6) and the reconcile sweep's job.
 *
 * ── ONE normalize owner, TWO channels (design §3.4/§3.5/§3.6) ──────────────────
 *  - fromWebhook(payload, headers): VERIFY (fail-closed on an empty configured secret FIRST;
 *    the `messageSignature` is a BODY FIELD, NOT a header — unlike Tap's `hashstring`), then
 *    normalize. Any verify failure → WebhookSignatureException → ingress 400. Returns NULL
 *    for the ignorable NEW/PENDING order-creation notification (200-ignore, §0.10 — the Tap
 *    INITIATED → null / Tabby created → null precedent).
 *  - fromRetrieve(body): the SAME normalization owner for the browser-return channel (and any
 *    shared projection) — but it maps NEW/PENDING → Processing (never null; the retrieve /
 *    reconcile channel keeps the long-lived PayAtFawry pending row alive). No secret needed:
 *    the TLS retrieve IS the integrity signal (the MyFatoorah/Paymob split — the fail-closed
 *    guard lives only on the webhook channel).
 * Both channels share the SAME normalize owner ⇒ the SAME eventId component ⇒ a return and
 * its notification twin collapse onto ONE dedupe slot by construction (§3.5).
 *
 * ── Reference model (design §3.1) — single axis, no re-keying ─────────────────
 * gatewayReference = `merchantRefNumber` (= the ledger idempotency key), which round-trips
 * through EVERY confirmation channel (charge echo / Notification V2 / return query / Status
 * V2). alternateReferences is ALWAYS [] → WebhookController::ingest()'s alternate-reference
 * loop never runs and the ingress stays byte-identical. The Fawry `referenceNumber` (the
 * cash-outlet reference) rides in `raw` — never the ledger key.
 *
 * ── The two money/refund rulings baked in here (§0.7/§0.9) ────────────────────
 *  - a PAID notification → amountCaptured = `orderAmount` (the fee-EXCLUSIVE figure the row
 *    was created with, NOT `paymentAmount` which is fee-inclusive), signature-covered.
 *  - a REFUNDED / PARTIAL_REFUNDED notification → status-confirm with amountRefunded === null
 *    (the Tap F1 posture verbatim): PaymentTransitioner::applyLedger OVERLAYS amountRefunded
 *    (absolute, never accumulates), so writing any posted per-event figure would REGRESS the
 *    cumulative on the 2nd+ partial (the MyFatoorah-blocker class). The API refund() path
 *    returns the increment PaymentManager accumulates; the per-refund figure is kept ONLY as
 *    the dedupe discriminator so two distinct partials never collide.
 *
 * ── Dedupe / eventId (design §3.5) — fixed sentinel (NativeEventDedup ❌) ──────
 * Fawry sends no delivery/event id (its `requestId` is a per-DELIVERY UUID — a redelivery
 * mints a NEW one, the opposite of a dedupe key) and the two channels share no per-transition
 * timestamp the return-retrieve could reproduce, so the timestamp axis is EXCLUDED from the
 * key and the Tabby/Tamara/MyFatoorah/Tap fixed-sentinel epoch stands in. occurredAt stays
 * REAL (`paymentTime`, ms epoch → UTC, fallback now-UTC) and drives only the monotonic stale
 * guard.
 */
final class FawryWebhookParser
{
    /**
     * The synthesized event type, IDENTICAL on both channels so observers see ONE logical
     * event type per transition, and matching NO WebhookController side-branch (payout /
     * customer / connect / transfer / dispute / refund-lifecycle all start with a different
     * prefix) — Fawry transitions are MAINLINE (the Tap/Tabby/PayTabs precedent).
     */
    private const TYPE = 'fawry.payment_updated';

    /**
     * The FIXED sentinel fed to EventDedup::key() — NEVER the event time (design §3.5). The
     * two confirmation channels share no per-transition timestamp, so the timestamp axis is
     * excluded from the key and this constant stands in its place.
     */
    private const DEDUPE_EPOCH = '2000-01-01T00:00:00+00:00';

    private readonly string $secureKey;

    private readonly FawrySignature $signature;

    private readonly EventDedup $dedup;

    /**
     * Mirrors the package's parser convention (Tap/Tabby/APS (config, status[, dedup])): the
     * parser owns verification, building its own FawrySignature from `config->secureKey` (the
     * SAME key that suffixes every REQUEST signature — there is deliberately NO separate
     * webhook secret, design §1, §5). The secureKey is retained for the fail-closed
     * empty-secret guard (a plain SHA over a known-empty suffix is attacker-computable).
     * EventDedup is a pure helper, injectable for tests but defaulted so the provider's
     * (config, status) binding stays a two-argument call.
     */
    public function __construct(
        FawryConfig $config,
        private readonly FawryStatusMapper $status,
        ?EventDedup $dedup = null,
    ) {
        $this->secureKey = $config->secureKey;
        $this->signature = new FawrySignature($config->secureKey);
        $this->dedup = $dedup ?? new EventDedup;
    }

    /**
     * Verify + normalize a Notification V2 delivery (POST, JSON body; the `messageSignature`
     * is a BODY FIELD). Returns null for the ignorable NEW/PENDING order-creation notification
     * (200-ignore, §0.10).
     *
     * @param  array<string, mixed>  $headers  Laravel's lower-cased header bag (unused — the
     *                                         signature is a body field; kept for the contract).
     *
     * @throws WebhookSignatureException
     */
    public function fromWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        // (1) Fail CLOSED on an empty configured secret — BEFORE touching the body. A plain
        // hash('sha256', … . '') is attacker-computable, so an unset secret would accept
        // forged callbacks (the Paymob requireHmacSecret / Tap fail-closed precedent). This
        // runs FIRST even though FawrySignature::verify short-circuits false on an empty
        // expected digest — the guard must reject the CONFIG, not merely a missing signature.
        if ($this->secureKey === '') {
            throw WebhookSignatureException::for('fawry', 'missing_webhook_secret');
        }

        // (2) Decode the raw JSON body; a non-array is not a Fawry notification.
        /** @var mixed $decoded */
        $decoded = json_decode($payload, true);
        if (! is_array($decoded)) {
            throw WebhookSignatureException::for('fawry', 'invalid_payload');
        }

        /** @var array<string, mixed> $body */
        $body = $decoded;

        // (3) Read the `messageSignature` BODY field (Fawry uses no header). Absent/empty →
        // not verifiable. A missing non-empty `merchantRefNumber` is not a confirmable object.
        $received = $this->str($body['messageSignature'] ?? null);
        if ($received === '') {
            throw WebhookSignatureException::for('fawry', 'missing_signature');
        }
        if ($this->str($body['merchantRefNumber'] ?? null) === '') {
            throw WebhookSignatureException::for('fawry', 'invalid_payload');
        }

        // (4) Rebuild the §5.3 pre-image over the posted fields AS RECEIVED (amounts 2dp,
        // paymentRefrenceNumber defaulting to '') and hash_equals vs the received signature.
        if (! $this->signature->verifyNotification($body, $received)) {
            throw WebhookSignatureException::for('fawry', 'signature_mismatch');
        }

        // (5) A NEW/PENDING re-announcement carries nothing the initiation row does not
        // already hold → 200-ignore (§0.10 — the webhook channel ONLY; the retrieve channel
        // maps it to Processing).
        if ($this->status->isIgnorableStatus($this->str($body['orderStatus'] ?? null))) {
            return null;
        }

        return $this->normalize($body);
    }

    /**
     * Normalize an authoritative Status V2 retrieve body — the browser-return confirmation
     * (§3.6) and any shared projection — into a NormalizedEvent, via the SAME owner as the
     * webhook so a return collapses onto the webhook's dedupe slot by construction. No secret
     * is needed here (the TLS retrieve is the integrity signal). Unlike fromWebhook, NEW/
     * PENDING is NOT ignored: it maps to Processing (via the mapper's map()), keeping the
     * long-lived pending row alive on the reconcile/return channel (§0.10).
     *
     * @param  array<string, mixed>  $body  The retrieved Fawry Status V2 body.
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromRetrieve(array $body): NormalizedEvent
    {
        return $this->normalize($body);
    }

    /**
     * The SINGLE normalization owner for both channels (design §3.4, §3.5). Consumes a
     * Notification V2 / Status V2 body (SAME shape) and emits the canonical NormalizedEvent.
     * Callers intercept the webhook-only NEW/PENDING 200-ignore BEFORE this (fromWebhook);
     * here NEW/PENDING resolves to Processing via the mapper.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws UnmappedGatewayStatus
     */
    private function normalize(array $body): NormalizedEvent
    {
        $merchantRefNumber = $this->str($body['merchantRefNumber'] ?? null);
        $orderStatusRaw = $this->str($body['orderStatus'] ?? null);
        $status = $this->status->map($orderStatusRaw, [
            'gateway_reference' => $merchantRefNumber,
            'type' => self::TYPE,
        ]);

        // §0.9 — on PAID the ledger figure is `orderAmount` (fee-EXCLUSIVE), NOT the
        // fee-inclusive `paymentAmount`; both amounts are signature-covered.
        $amountCaptured = $status === PaymentStatus::Succeeded
            ? $this->money($this->str($body['orderAmount'] ?? null))
            : null;

        return new NormalizedEvent(
            eventId: $this->dedup->key(
                'fawry',
                $merchantRefNumber,
                $this->statusComponent($status, $body),
                new \DateTimeImmutable(self::DEDUPE_EPOCH),
            ),
            type: self::TYPE,
            gatewayReference: $merchantRefNumber,
            status: $status,
            occurredAt: $this->occurredAt($body),
            amountCaptured: $amountCaptured,
            // §0.7 — a refund is STATUS CONFIRMATION only; amountRefunded is ALWAYS null (the
            // overlay-safe posture). The per-refund figure stays observable in `raw`.
            amountRefunded: null,
            raw: $body,
            // Single-axis reference model (§3.1): merchantRefNumber round-trips through every
            // channel, so the row is never re-keyed and the ingress alternate loop stays dormant.
            alternateReferences: [],
        );
    }

    /**
     * The EventDedup status component (design §3.5): the mapped status EXTENDED with a
     * discriminator so distinct transitions of ONE order never collide while a true
     * redelivery (identical bytes) does. Both channels compute the identical value off the
     * SAME body shape → the cross-channel collapse holds.
     *
     * @param  array<string, mixed>  $body
     */
    private function statusComponent(PaymentStatus $status, array $body): string
    {
        return match ($status) {
            // Both channels derive orderAmount from the same signature-covered / retrieved
            // figure → the webhook and the return-retrieve twin collapse onto ONE slot.
            PaymentStatus::Succeeded => 'succeeded:'.$this->minor($this->str($body['orderAmount'] ?? null)),
            PaymentStatus::Expired => 'expired',
            PaymentStatus::Canceled => 'canceled',
            PaymentStatus::Failed => 'failed',
            PaymentStatus::Processing => 'processing',
            // paymentRefrenceNumber is the per-payment Fawry tracking number — distinct per
            // refund notification so two partials never collide; the posted paymentAmount
            // minor units is the fallback discriminator (§3.5).
            PaymentStatus::Refunded, PaymentStatus::PartiallyRefunded => 'refunded:'.$this->refundDiscriminator($body),
            default => $status->value,
        };
    }

    /**
     * The refund dedupe discriminator (§3.5): the per-payment `paymentRefrenceNumber` when
     * present, else the posted `paymentAmount` minor units.
     *
     * @param  array<string, mixed>  $body
     */
    private function refundDiscriminator(array $body): string
    {
        $paymentRef = $this->str($body['paymentRefrenceNumber'] ?? null);

        return $paymentRef !== '' ? $paymentRef : (string) $this->minor($this->str($body['paymentAmount'] ?? null));
    }

    /**
     * occurredAt = `paymentTime` (Unix-MILLISECONDS → UTC) ?? now-UTC (design §3.5, §0.8 — the
     * Tap occurredAt template). Both channels read the same field → identical timestamps → the
     * strict `<` stale guard never drops a cross-channel twin. A wrong epoch never breaks the
     * collapse (the dedupe uses the fixed sentinel).
     *
     * @param  array<string, mixed>  $body
     */
    private function occurredAt(array $body): \DateTimeInterface
    {
        $paymentTime = $this->str($body['paymentTime'] ?? null);

        if ($paymentTime !== '' && ctype_digit($paymentTime)) {
            $seconds = intdiv((int) $paymentTime, 1000);

            try {
                return new \DateTimeImmutable('@'.$seconds);
            } catch (\Exception) {
                // fall through to now-UTC
            }
        }

        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * The integer minor units of a Fawry EGP amount (major-unit decimal / number) via
     * brick/money — deterministic scale, never a binary float. '' / over-precise → 0.
     */
    private function minor(string $amount): int
    {
        if ($amount === '') {
            return 0;
        }

        try {
            return Money::of($amount, 'EGP')->minorUnits();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Money::of an EGP amount, guarding a benign precision quirk → null (reconcile then
     * supplies truth). '' → null.
     */
    private function money(string $amount): ?Money
    {
        if ($amount === '') {
            return null;
        }

        try {
            return Money::of($amount, 'EGP');
        } catch (\Throwable) {
            return null;
        }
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
