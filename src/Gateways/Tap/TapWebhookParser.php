<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tap;

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Support\EventDedup;

/**
 * Owns Tap webhook VERIFICATION (the `hashstring` HMAC-SHA256, via TapHashstring)
 * and the SINGLE normalization of a charge / authorize / refund object into a
 * NormalizedEvent (design §5, §3). It occupies the PaymobWebhookParser /
 * TabbyWebhookParser slot. Unlike Tamara/MyFatoorah, the WEBHOOK body IS the
 * authoritative object (Tap's `hashstring` covers id / amount / currency /
 * gateway_reference / payment_reference / status / created), so — like Paymob's
 * whole-covered-field posture — money, currency and status are gateway-grade the
 * instant `hash_equals` passes and parseWebhook stays a PURE verify+normalize (no
 * inline retrieve, no HTTP inside the ingest transaction). Reconciliation-by-
 * retrieve is the RETURN channel's and the reconcile sweep's job (design §3.4).
 *
 * This parser therefore does two jobs, sharing ONE normalize owner:
 *
 *  - fromWebhook(payload, headers): VERIFY the `hashstring` (fail-closed on an
 *    empty configured secret FIRST, then a missing/absent header, then a mismatch)
 *    and normalize. Any verify failure → WebhookSignatureException → ingress 400,
 *    state untouched. Returns NULL for the ignorable INITIATED status (200-ignore,
 *    the Tabby `created→null` precedent).
 *  - fromRetrieve(object): the SAME normalization owner for the browser-return
 *    channel (and any shared projection), so a return collapses onto the webhook's
 *    dedupe slot by construction. No secret needed: the TLS retrieve IS the
 *    integrity signal (the fail-closed guard lives only on the webhook channel —
 *    the MyFatoorah/Paymob split).
 *
 * ── Reference model (design §3.1) — single axis, no re-keying ─────────────────
 * gatewayReference is the object's own id (chg_ for a charge, auth_ for an
 * authorize). A REFUND object (re_…) posted to the refund's post.url carries a
 * `charge_id` pointing at the parent charge, so its gatewayReference is normalized
 * to that parent charge_id (the PaymobWebhookParser parent-transaction analogue) —
 * WITHOUT an alternate ref, because the parent chg_ is already the row key. The
 * `hashstring` is still verified over the object AS RECEIVED (x_id = the object's
 * OWN top-level id). alternateReferences is ALWAYS [] → WebhookController::ingest()'s
 * alternate-reference loop never runs and the ingress stays byte-identical.
 *
 * ── Dedupe / eventId (design §3.5) — fixed-sentinel (NativeEventDedup ❌) ──────
 * Tap sends no delivery/event id, and `transaction.created` is the charge's
 * CREATION time — IDENTICAL on every transition of that charge (INITIATED /
 * CAPTURED / refund all carry the same value) — so it CANNOT distinguish a
 * capture from a refund and is EXCLUDED from the key (the MyFatoorah/Tabby/Tamara
 * fixed-sentinel epoch stands in its place). Per-logical-event uniqueness rides
 * the canonical reference + a status component with a cumulative money
 * discriminator (the Paymob cumulative-component lesson):
 *
 *   | logical transition                       | component                       |
 *   | CAPTURED (charge success / full capture) | succeeded:{capturedMinor}       |
 *   | AUTHORIZED (auth hold)                    | requires_capture                |
 *   | VOID / VOIDED / CANCELLED                 | canceled                        |
 *   | ABANDONED / TIMEDOUT                      | expired                         |
 *   | FAILED / DECLINED / RESTRICTED            | failed                          |
 *   | refund object, refunds cumulative        | refunded:{refundedMinor}        |
 *
 * Both channels compute the component from the SAME object shape → identical by
 * construction, so a webhook and its retrieve-based return twin claim the SAME
 * (gateway, event_id) slot and the payment is applied at most once. Two distinct
 * partial refunds carry different cumulative → distinct slots. $occurredAt stays
 * REAL (it drives the monotonic stale guard only; the sentinel lives only inside
 * the key derivation).
 */
final class TapWebhookParser
{
    /**
     * The synthesized event type, IDENTICAL on both channels so observers see ONE
     * logical event type per transition, and matching NO WebhookController
     * side-branch (payout/customer/connect/transfer/dispute/refund-lifecycle all
     * start with a different prefix) — Tap transitions are MAINLINE (the Tabby
     * `tabby.payment_updated` precedent).
     */
    private const TYPE = 'tap.payment_updated';

    /**
     * The FIXED sentinel fed to EventDedup::key() — NEVER the event time (design
     * §3.5). The webhook and the retrieve-based return share no per-transition
     * timestamp (`transaction.created` is constant across a charge's transitions),
     * so the timestamp axis is excluded from the key and this constant stands in
     * its place.
     */
    private const DEDUPE_EPOCH = '2000-01-01T00:00:00+00:00';

    private readonly TapHashstring $hashstring;

    private readonly EventDedup $dedup;

    /**
     * Mirrors the package's parser convention (Paymob/Tabby/Tamara (config,
     * status[, dedup])): the parser owns verification, building its own
     * TapHashstring from `config->secretKey` (the SAME key that Bearer-authenticates
     * every REST call — there is deliberately NO separate webhook secret, design §1,
     * §5). EventDedup is a pure helper, injectable for tests but defaulted so the
     * provider's (config, status) binding stays a two-argument call.
     */
    public function __construct(
        private readonly TapConfig $config,
        private readonly TapStatusMapper $status,
        ?EventDedup $dedup = null,
    ) {
        $this->hashstring = new TapHashstring($config->secretKey);
        $this->dedup = $dedup ?? new EventDedup;
    }

    /**
     * Verify + normalize a webhook delivery (POST, JSON body). Returns null for the
     * ignorable INITIATED status.
     *
     * @param  array<string, mixed>  $headers  Laravel's lower-cased header bag.
     *
     * @throws WebhookSignatureException
     */
    public function fromWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        // (1) Fail CLOSED on an empty configured secret — BEFORE touching the body.
        // hash_hmac(…, '') is attacker-computable, so an unset secret would accept
        // forged callbacks (the Paymob requireHmacSecret / MyFatoorah / Tabby
        // fail-closed precedent).
        if ($this->config->secretKey === '') {
            throw WebhookSignatureException::for('tap', 'missing_webhook_secret');
        }

        // (2) Read the `hashstring` header case-insensitively over Laravel's
        // lower-cased, array-wrapped bag. Absent/empty → not verifiable.
        $received = $this->headerValue($headers, 'hashstring');
        if ($received === '') {
            throw WebhookSignatureException::for('tap', 'missing_signature');
        }

        /** @var mixed $decoded */
        $decoded = json_decode($payload, true);
        if (! is_array($decoded)) {
            throw WebhookSignatureException::for('tap', 'invalid_payload');
        }

        /** @var array<string, mixed> $object */
        $object = $decoded;

        // (3) The body IS the charge/authorize/refund object (top-level fields — no
        // `obj` wrapper, unlike Paymob). A missing non-empty `id` is not a real Tap
        // object.
        if ($this->str($object['id'] ?? null) === '') {
            throw WebhookSignatureException::for('tap', 'invalid_payload');
        }

        // (4) Build the concatenation over the object AS RECEIVED and hash_equals vs
        // the received `hashstring`. A mismatch → security boundary failure.
        if (! $this->hashstring->verifyObject($object, $received)) {
            throw WebhookSignatureException::for('tap', 'signature_mismatch');
        }

        // (5) An INITIATED re-announcement carries nothing the initiation row does
        // not already hold → 200-ignore (the mapper throws on INITIATED by design).
        if ($this->status->isIgnorableStatus($object)) {
            return null;
        }

        return $this->normalize($object);
    }

    /**
     * Normalize an authoritative REST object (GET /v2/charges/{id} or
     * /v2/authorize/{id}) — the browser-return confirmation and the shared
     * projection — into a NormalizedEvent, via the SAME owner as the webhook so a
     * return collapses onto the webhook's dedupe slot by construction. No secret is
     * needed here (the TLS retrieve is the integrity signal). Returns null for the
     * ignorable INITIATED state (a customer who returned before completing the
     * hosted page) — consistent with the webhook channel.
     *
     * @param  array<string, mixed>  $object  The retrieved Tap charge/authorize object.
     */
    public function fromRetrieve(array $object): ?NormalizedEvent
    {
        if ($this->status->isIgnorableStatus($object)) {
            return null;
        }

        return $this->normalize($object);
    }

    /**
     * The single normalization owner for both channels (design §3.4, §5.4). Consumes
     * a charge / authorize / refund object (webhook payload OR retrieve response —
     * same shape) and emits the canonical NormalizedEvent.
     *
     * @param  array<string, mixed>  $object
     */
    private function normalize(array $object): NormalizedEvent
    {
        $currency = strtoupper($this->str($object['currency'] ?? null));

        // A refund object carries a `charge_id` pointing at the parent charge —
        // normalize the reference to it so the follow-up keys the payment row (the
        // Paymob parent-transaction analogue), while the `hashstring` was still
        // verified over the object's OWN id (x_id, above).
        $chargeId = $this->str($object['charge_id'] ?? null);
        $isRefund = $chargeId !== '';

        if ($isRefund) {
            $reference = $chargeId;
            $status = PaymentStatus::Refunded;
            // STATUS CONFIRMATION only — the refund webhook emits NO gateway-grade
            // amountRefunded. A refund object carries a PER-REFUND amount, but the ledger
            // slot is ABSOLUTE (PaymentTransitioner::applyLedger OVERLAYS amountRefunded);
            // writing the per-refund figure there would REGRESS the cumulative on the 2nd+
            // partial (e.g. 12.500 -> 7.500) and demote Refunded -> PartiallyRefunded — the
            // MyFatoorah-blocker class. The API refund() path returns the increment that
            // PaymentManager accumulates, and reconcile/retrieve() backstops; the per-refund
            // figure stays observable in `raw`.
            //
            // Dedupe discriminator = the refund object's OWN id (re_..., x_id — SIGNED and
            // validated non-empty at step 3), so two DISTINCT partial refunds never collide
            // even when they are the SAME amount (mirrors MyFatoorah's Refund.Id and PayTabs'
            // refund-child tran_ref). The per-refund amount is only a last-resort fallback if
            // an id is ever absent. (Keying on the amount collapsed equal-amount partials.)
            $refundId = $this->str($object['id'] ?? null);
            $discriminator = $refundId !== ''
                ? $refundId
                : (string) $this->minorUnits($object['amount'] ?? null, $currency);

            return new NormalizedEvent(
                eventId: $this->dedup->key(
                    'tap',
                    $reference,
                    'refunded:'.$discriminator,
                    new \DateTimeImmutable(self::DEDUPE_EPOCH),
                ),
                type: self::TYPE,
                gatewayReference: $reference,
                status: $status,
                occurredAt: $this->occurredAt($object),
                amountRefunded: null,
                raw: $object,
                alternateReferences: [],
            );
        }

        $reference = $this->str($object['id'] ?? null);
        $status = $this->status->fromObject($object, [
            'gateway_reference' => $reference,
            'type' => self::TYPE,
        ]);

        // The charge/authorize `amount` is gateway-grade (HMAC-covered). For a
        // CAPTURED charge it is the full captured amount; for an AUTHORIZED hold it
        // is the authorized amount.
        $amountMinor = $this->minorUnits($object['amount'] ?? null, $currency);

        return new NormalizedEvent(
            eventId: $this->dedup->key(
                'tap',
                $reference,
                $this->statusComponent($status, $amountMinor),
                new \DateTimeImmutable(self::DEDUPE_EPOCH),
            ),
            type: self::TYPE,
            gatewayReference: $reference,
            status: $status,
            occurredAt: $this->occurredAt($object),
            // AUTHORIZED → the held amount rides the same integrity envelope as the
            // status (Paymob's whole-covered-field posture).
            amountAuthorized: $status === PaymentStatus::RequiresCapture
                ? $this->moneyMinor($amountMinor, $currency)
                : null,
            // CAPTURED → the captured total (a charge's `amount` IS the captured
            // amount; applyEventResult overlays it, exactly right).
            amountCaptured: $status === PaymentStatus::Succeeded
                ? $this->moneyMinor($amountMinor, $currency)
                : null,
            raw: $object,
            // Single-axis reference model (design §3.1): the object id round-trips
            // through every channel, so the row is never re-keyed.
            alternateReferences: [],
        );
    }

    /**
     * The EventDedup status component (design §3.5): the mapped status EXTENDED with
     * a cumulative money discriminator for the captured state so two distinct
     * partials never collide even under one reference. Both channels compute the
     * identical value → collapse.
     */
    private function statusComponent(PaymentStatus $status, int $amountMinor): string
    {
        return match ($status) {
            PaymentStatus::Succeeded => 'succeeded:'.$amountMinor,
            PaymentStatus::RequiresCapture => 'requires_capture',
            PaymentStatus::Canceled => 'canceled',
            PaymentStatus::Expired => 'expired',
            PaymentStatus::Failed => 'failed',
            PaymentStatus::Refunded => 'refunded:'.$amountMinor,
            default => $status->value,
        };
    }

    /**
     * occurredAt = transaction.created (Unix-MILLISECONDS string → UTC) ?? now-UTC
     * (design §3.5, Open Decision 5). Both channels read the same field → identical
     * timestamps → the strict `<` stale guard never drops a cross-channel twin. A
     * wrong epoch never breaks the collapse (the dedupe uses the fixed sentinel).
     *
     * @param  array<string, mixed>  $object
     */
    private function occurredAt(array $object): \DateTimeInterface
    {
        $transaction = is_array($object['transaction'] ?? null) ? $object['transaction'] : [];
        $created = $this->str($transaction['created'] ?? null);

        if ($created !== '' && ctype_digit($created)) {
            $seconds = intdiv((int) $created, 1000);

            try {
                return new \DateTimeImmutable('@'.$seconds);
            } catch (\Exception) {
                // fall through to now-UTC
            }
        }

        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * The integer minor units of a Tap amount (major-unit decimal / number) via
     * brick/money — deterministic scale, never a binary float. '' currency /
     * over-precise / non-scalar → 0 (reconcile then supplies truth).
     */
    private function minorUnits(mixed $amount, string $currency): int
    {
        if ($currency === '' || ! is_scalar($amount)) {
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
     * Case-insensitively read a single header value from Laravel's lower-cased,
     * array-wrapped header bag (Request::headers->all()). Returns '' when absent or
     * non-scalar (the TabbyWebhookVerifier / MyFatoorahWebhookParser helper).
     *
     * @param  array<string, mixed>  $headers
     */
    private function headerValue(array $headers, string $name): string
    {
        $name = strtolower($name);
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) !== $name) {
                continue;
            }

            if (is_array($value)) {
                $value = $value[0] ?? null;
            }

            return is_scalar($value) ? (string) $value : '';
        }

        return '';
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
