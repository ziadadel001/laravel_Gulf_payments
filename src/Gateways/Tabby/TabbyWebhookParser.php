<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tabby;

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Support\EventDedup;

/**
 * Verifies a Tabby webhook delivery's STATIC shared-secret header (NOT an HMAC —
 * DESIGN §5, RESEARCH §5.3) and normalizes the payment-object payload into a
 * NormalizedEvent (DESIGN §3.9, §5b). It also normalizes a server-side
 * GET /payments/{id} retrieve (the retrieve-based browser-return confirmation)
 * so the return channel and the webhook channel collapse onto ONE dedupe slot.
 *
 *  - fromWebhook(payload, headers): the server-to-server callback (POST, JSON).
 *    Verifies the shared-secret header via TabbyWebhookVerifier (fail-closed on an
 *    empty configured secret FIRST), then normalizes. Returns NULL for the ignorable
 *    `created` status (payment made, buyer not finished) — the ingress 200-ignores it.
 *  - fromRetrieve(data): the authoritative GET /payments/{id} payload projected into
 *    a NormalizedEvent — the browser return's integrity signal is a server-side
 *    retrieve (the unsigned redirect carries no secret), so the gateway performs the
 *    HTTP call and hands the response here. Returns NULL for the same ignorable
 *    `created` state (a customer who returned before finishing → 200-ignore).
 *
 * ── Reference model (DESIGN §4) — single axis, no re-keying ───────────────────
 * The canonical $gatewayReference is ALWAYS `payment.id`: on the webhook the payload
 * IS the payment object (top-level `id`); on the return it is the retrieved payment's
 * `id`. $alternateReferences is ALWAYS [] — the row is never re-keyed, so
 * WebhookController::ingest()'s alternate-reference loop never runs and the ingress
 * stays byte-identical.
 *
 * ── Dedupe / eventId (DESIGN §5b) — the deterministic collapse ────────────────
 * Tabby has NO native event id and NO per-transition timestamp shared verbatim across
 * channels, so the MyFatoorah fixed-sentinel design is adopted: the timestamp axis is
 * EXCLUDED from the dedupe key (a FIXED sentinel stands in its place) and
 * per-logical-event uniqueness rides `payment.id` + a status component with a
 * cumulative money discriminator (the Paymob cumulative-component lesson):
 *
 *   | logical transition            | component                          |
 *   | authorized                    | requires_capture                   |
 *   | closed, captures>0, refunds==0| succeeded:cap:{cumCapturedMinor}   |
 *   | closed, captures==0           | canceled                           |
 *   | closed, refunds>0             | refunded:{cumRefundedMinor}        |
 *   | rejected                      | failed                             |
 *   | expired                       | expired                            |
 *
 * The component is computed from the SAME payment-object shape on both channels →
 * identical by construction, so a webhook and its retrieve-based return twin claim
 * the SAME (gateway, event_id) slot and the payment is applied at most once. Two
 * distinct partial refunds carry different cumulative → distinct slots. $occurredAt
 * stays REAL (drives the monotonic stale guard only); the sentinel exists solely
 * inside the key derivation.
 *
 * ── Money discipline (DESIGN §3.9, §10 adjudication 4) ────────────────────────
 * The ENTIRE payload is authenticated by the shared-secret header over TLS — an
 * all-or-nothing integrity model like Paymob's whole-body HMAC (unlike MyFatoorah's
 * signed-field-list), so gateway-grade Money is emitted: `authorized` →
 * amountAuthorized; `closed`-capture → amountCaptured (Σ captures, cumulative —
 * overlay semantics); `closed`-refund → amountRefunded (Σ refunds, cumulative —
 * applyEventResult overlays, exactly right for a cumulative figure).
 */
final class TabbyWebhookParser
{
    /**
     * The synthesized event type, pinned IDENTICAL on both channels (webhook +
     * return) so observers see ONE logical event type for one logical transition,
     * and so it matches no WebhookController side-branch (payout/customer/connect/
     * transfer/dispute/refund-lifecycle) — Tabby transitions are MAINLINE.
     */
    private const TYPE = 'tabby.payment_updated';

    /**
     * The FIXED sentinel fed to EventDedup::key() — NEVER the event time (DESIGN
     * §5b). The webhook and the retrieve-based return share no per-transition
     * timestamp, so the timestamp axis is excluded from the key and this constant
     * stands in its place.
     */
    private const DEDUPE_EPOCH = '2000-01-01T00:00:00+00:00';

    private readonly TabbyWebhookVerifier $verifier;

    private readonly EventDedup $dedup;

    /**
     * Mirrors the package's parser convention (StripeWebhookParser / PaymobWebhookParser
     * (config, status[, dedup])): the parser owns verification, building its pure
     * TabbyWebhookVerifier from the config's webhook header title + value. EventDedup
     * is a pure helper, injectable for tests but defaulted so the provider's
     * (config, status) binding stays a two-argument call.
     */
    public function __construct(
        TabbyConfig $config,
        private readonly TabbyStatusMapper $status,
        ?EventDedup $dedup = null,
    ) {
        $this->verifier = new TabbyWebhookVerifier($config->webhookSecretHeader, $config->webhookSecret);
        $this->dedup = $dedup ?? new EventDedup;
    }

    /**
     * Verify + normalize a webhook delivery (POST, JSON body). Returns null for the
     * ignorable `created` status.
     *
     * @param  array<string, mixed>  $headers
     *
     * @throws WebhookSignatureException
     */
    public function fromWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        // (1)+(2) Verify the static shared-secret header — the verifier fails CLOSED
        // on an empty configured secret BEFORE reading the bag, then rejects an
        // absent/empty received header (missing_signature) or a value mismatch
        // (signature_mismatch). Any failure → WebhookSignatureException → ingress 400.
        $this->verifier->verify($headers);

        /** @var mixed $decoded */
        $decoded = json_decode($payload, true);
        if (! is_array($decoded)) {
            throw WebhookSignatureException::for('tabby', 'invalid_payload');
        }

        /** @var array<string, mixed> $decoded */
        if ($this->str($decoded['id'] ?? null) === '') {
            throw WebhookSignatureException::for('tabby', 'invalid_payload');
        }

        // The payload IS the payment object (no event/type field — RESEARCH §5.2).
        // A `created` delivery carries no information the initiation row does not
        // already hold, so 200-ignore it (the mapper throws on `created` by design).
        if ($this->status->isIgnorableStatus($decoded)) {
            return null;
        }

        return $this->normalize($decoded);
    }

    /**
     * Normalize an authoritative GET /payments/{id} payload (the browser-return
     * confirmation, and the shared retrieve projection) into a NormalizedEvent — the
     * SAME normalization + eventId owner as the webhook, so a return collapses onto
     * the webhook's dedupe slot by construction. No secret is needed here: the TLS
     * retrieve IS the integrity signal (the DESIGN §5 fail-closed guard lives only on
     * the webhook channel).
     *
     * Returns null for the ignorable `created` state (a customer who returned before
     * completing Tabby's flow) — the ingress 200-ignores it, consistent with the
     * webhook channel (DESIGN §3.7 degradation).
     *
     * @param  array<string, mixed>  $payment  The retrieved Tabby payment object.
     */
    public function fromRetrieve(array $payment): ?NormalizedEvent
    {
        if ($this->status->isIgnorableStatus($payment)) {
            return null;
        }

        return $this->normalize($payment);
    }

    /**
     * The single normalization owner for both channels (DESIGN §3.9). Consumes a
     * payment object (webhook payload OR retrieve response — same shape) and emits
     * the canonical NormalizedEvent.
     *
     * @param  array<string, mixed>  $payment
     */
    private function normalize(array $payment): NormalizedEvent
    {
        $paymentId = $this->str($payment['id'] ?? null);
        $currency = strtoupper($this->str($payment['currency'] ?? null));

        $status = $this->status->fromPayment($payment, [
            'gateway_reference' => $paymentId,
            'type' => self::TYPE,
        ]);

        // Cumulative minor-unit ledgers — the SAME figures the mapper's CLOSED
        // disambiguation consulted, reused for the amounts + the dedupe component.
        $capturedMinor = $this->sumMinorUnits($payment['captures'] ?? null, $currency);
        $refundedMinor = $this->sumMinorUnits($payment['refunds'] ?? null, $currency);

        $occurredAt = $this->occurredAt($payment);

        return new NormalizedEvent(
            eventId: $this->dedup->key(
                'tabby',
                $paymentId,
                $this->statusComponent($status, $capturedMinor, $refundedMinor),
                new \DateTimeImmutable(self::DEDUPE_EPOCH),
            ),
            type: self::TYPE,
            gatewayReference: $paymentId,
            status: $status,
            occurredAt: $occurredAt,
            // authorized → the full authorized amount rides the same integrity
            // envelope as the status (DESIGN §10 adjudication 4).
            amountAuthorized: $status === PaymentStatus::RequiresCapture
                ? $this->money($this->str($payment['amount'] ?? null), $currency)
                : null,
            // closed-capture → the CUMULATIVE captured total (overlay semantics,
            // DESIGN §3.2); closed-refund → the CUMULATIVE refunded total
            // (applyEventResult overlays, exactly right for a cumulative figure).
            amountCaptured: $status === PaymentStatus::Succeeded
                ? $this->moneyMinor($capturedMinor, $currency)
                : null,
            amountRefunded: $status === PaymentStatus::Refunded
                ? $this->moneyMinor($refundedMinor, $currency)
                : null,
            raw: $payment,
            // Single-axis reference model (DESIGN §4): payment.id round-trips through
            // every channel, so the row is never re-keyed.
            alternateReferences: [],
        );
    }

    /**
     * The EventDedup status component (DESIGN §5b): the mapped status EXTENDED for
     * the cumulative capture/refund states so two distinct partials never collide
     * even under one payment.id. Both channels compute the identical value → collapse.
     */
    private function statusComponent(PaymentStatus $status, int $capturedMinor, int $refundedMinor): string
    {
        return match ($status) {
            PaymentStatus::RequiresCapture => 'requires_capture',
            PaymentStatus::Succeeded => 'succeeded:cap:'.$capturedMinor,
            PaymentStatus::Canceled => 'canceled',
            PaymentStatus::Refunded => 'refunded:'.$refundedMinor,
            PaymentStatus::Failed => 'failed',
            PaymentStatus::Expired => 'expired',
            default => $status->value,
        };
    }

    /**
     * Sum the `amount` fields of a captures[]/refunds[] sub-array as integer minor
     * units (via brick/money — deterministic scale, never a binary float). Empty/
     * absent/non-array → 0 without touching the currency, so a captureless void /
     * an authorized payment never needs it. Mirrors TabbyStatusMapper's own sum so
     * both agree exactly.
     *
     * @param  mixed  $entries  The captures[] or refunds[] value off the payment.
     */
    private function sumMinorUnits(mixed $entries, string $currency): int
    {
        if (! is_array($entries)) {
            return 0;
        }

        $total = 0;
        foreach ($entries as $entry) {
            if (is_array($entry) && isset($entry['amount'])) {
                $total += Money::of((string) $entry['amount'], $currency)->minorUnits();
            }
        }

        return $total;
    }

    /**
     * occurredAt = closed_at ?? created_at ?? now-UTC (DESIGN §3.9, the Paymob
     * occurredAt rule). Both channels read the same payment-object fields → identical
     * timestamps → the strict `<` stale guard never drops a cross-channel twin, and
     * created_at (authorized) < closed_at (closed) keeps transitions ordered.
     *
     * @param  array<string, mixed>  $payment
     */
    private function occurredAt(array $payment): \DateTimeInterface
    {
        $timestamp = $this->str($payment['closed_at'] ?? null);
        if ($timestamp === '') {
            $timestamp = $this->str($payment['created_at'] ?? null);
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
     * Money::of a decimal MAJOR-unit string, guarding against a benign currency-
     * precision quirk (over-precise inbound → null rather than a webhook 500;
     * reconcile/retrieve then supplies truth). '' amount/currency → null.
     */
    private function money(string $amount, string $currency): ?Money
    {
        if ($amount === '' || $currency === '') {
            return null;
        }

        try {
            return Money::of($amount, $currency);
        } catch (\Throwable) {
            return null;
        }
    }

    private function moneyMinor(int $minor, string $currency): ?Money
    {
        if ($currency === '') {
            return null;
        }

        return Money::ofMinor($minor, $currency);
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
