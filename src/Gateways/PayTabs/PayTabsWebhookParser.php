<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\PayTabs;

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Support\EventDedup;

/**
 * Owns PayTabs webhook + return VERIFICATION (the TWO HMAC-SHA256 schemes, via
 * PayTabsSignature) and the SINGLE normalization of a transaction object into a
 * NormalizedEvent (design §3, §5). It occupies the PaymobWebhookParser /
 * TapWebhookParser slot — PayTabs is the direct Paymob analogue: ONE HMAC
 * discipline, TWO channel-specific pre-images, dual fromWebhook/fromReturn entry
 * points, the fail-closed empty-secret guard.
 *
 * ── TWO channels, ONE normalize owner (design §3.3, §5.4) ─────────────────────
 * The callback/IPN and the browser return use DIFFERENT casings for the SAME
 * concepts (snake_case JSON vs camelCase form fields) and must NEVER share a field
 * map. The design resolves this with a single normalize owner over the SNAKE_CASE
 * transaction object only (fromTransaction): the webhook feeds it the verified IPN
 * body; the return channel feeds it the POST /payment/query response (via the
 * gateway's parseReturn → fromInquiry). The camelCase map exists in exactly ONE
 * place — fromReturn's extraction of tranRef + the signature fields passed verbatim
 * to the pre-image builder — so the cross-channel eventId collapse is by
 * construction, not a parallel-maintenance discipline.
 *
 *  - fromWebhook(payload, headers): fail-closed on an empty server key FIRST, read
 *    the `Signature` header case-insensitively, verify HMAC-SHA256 over the ENTIRE
 *    RAW body string AS RECEIVED (never a decode/re-encode round-trip), decode, then
 *    ROUTE by tran_type + previous_tran_ref (the child-transaction split, §3.4) and
 *    normalize the mainline via fromTransaction. Any verify failure →
 *    WebhookSignatureException → ingress 400, state untouched.
 *  - fromReturn(query, headers): fail-closed on an empty server key FIRST, verify
 *    the SORTED-QUERYSTRING HMAC over the return field set (drop signature,
 *    array_filter, ksort, http_build_query), then normalize the camelCase fields into
 *    the transaction shape fromTransaction consumes. The gateway's parseReturn calls
 *    this to VERIFY, then does the authoritative POST /payment/query retrieve-confirm
 *    (the signed return carries no tran_type/amount) and re-normalizes via fromInquiry.
 *  - fromInquiry(tx): the /payment/query projection — the SAME owner as the webhook,
 *    so the return's retrieve-confirm and the webhook collapse onto ONE dedupe slot.
 *
 * ── Child-transaction routing (design §0.7/§0.8, §3.4) ────────────────────────
 * A capture/void/refund IPN is a CHILD transaction carrying previous_tran_ref → the
 * parent. The parser normalizes the gatewayReference to that PARENT so follow-ups key
 * the original row (the Paymob parent-transaction analogue), WITHOUT an alternate ref
 * (the parent tran_ref IS already the row key):
 *   - a capture child → NULL (200-ignore): its IPN cannot classify full-vs-partial,
 *     and mapping it to Succeeded would prematurely close a partially-captured hold
 *     (requires_capture → succeeded is legal, so nothing downstream would catch it) —
 *     the Tap pre-tag F1 defect class on the capture axis. The synchronous capture()
 *     API path (which DOES the disambiguating follow-up query) + reconcile own that.
 *   - a refund child → status-confirm with amountRefunded === null (the Tap F1 posture
 *     adopted verbatim): PaymentTransitioner::applyLedger OVERLAYS amountRefunded
 *     (absolute, never accumulates), so writing the per-refund figure would REGRESS the
 *     cumulative on the 2nd+ partial (the MyFatoorah-blocker class). The API refund()
 *     path returns the increment that PaymentManager accumulates; the child's own
 *     tran_ref is kept ONLY as the dedupe discriminator (§3.5).
 *   - a void/release child → Canceled.
 *   - a child with an EMPTY previous_tran_ref → falls through to fromTransaction on its
 *     OWN tran_ref → unknown to the ledger → ingest 202-unmatched, slot preserved
 *     (safe degradation, Open Decision 2).
 *
 * ── Dedupe / eventId (design §3.5) — fixed-sentinel (NativeEventDedup ❌) ──────
 * PayTabs sends no delivery/event id, and the two confirmation channels share NO
 * timestamp at all (the return POST carries none) — so the timestamp axis is EXCLUDED
 * from the key and the Tabby/Tamara/MyFatoorah/Tap fixed-sentinel epoch stands in.
 * Per-logical-event uniqueness rides the canonical tran_ref + a status component with a
 * cumulative-money (captured) / child-tran_ref (refund) discriminator. Both channels
 * compute the component off the SAME snake_case object shape → identical by construction,
 * so a webhook and its retrieve-based return twin claim the SAME (gateway, event_id) slot
 * and the payment is applied at most once. occurredAt stays REAL (the monotonic stale
 * guard only; the sentinel lives only inside the key derivation).
 */
final class PayTabsWebhookParser
{
    /**
     * The synthesized event type, IDENTICAL on both channels so observers see ONE
     * logical event type per transition, and matching NO WebhookController side-branch
     * (payout/customer/connect/transfer/dispute/refund-lifecycle all start with a
     * different prefix) — PayTabs transitions are MAINLINE (the Tap/Tabby precedent).
     */
    private const TYPE = 'paytabs.payment_updated';

    /**
     * The FIXED sentinel fed to EventDedup::key() — NEVER the event time (design §3.5).
     * The two confirmation channels share no per-transition timestamp (the return POST
     * carries none at all), so the timestamp axis is excluded from the key and this
     * constant stands in its place.
     */
    private const DEDUPE_EPOCH = '2000-01-01T00:00:00+00:00';

    private readonly string $serverKey;

    private readonly PayTabsSignature $signature;

    private readonly EventDedup $dedup;

    /**
     * Mirrors the package's parser convention (Paymob/Tap (config, status[, dedup])):
     * the parser owns verification, building its own PayTabsSignature from
     * config->serverKey (the SAME key that RAW-authenticates every REST call — there is
     * deliberately NO separate webhook secret, design §1, §5). EventDedup is a pure
     * helper, injectable for tests but defaulted so the provider's (config, status)
     * binding stays a two-argument call.
     */
    public function __construct(
        PayTabsConfig $config,
        private readonly PayTabsStatusMapper $status,
        ?EventDedup $dedup = null,
    ) {
        $this->serverKey = $config->serverKey;
        $this->signature = new PayTabsSignature($config->serverKey);
        $this->dedup = $dedup ?? new EventDedup;
    }

    /**
     * Verify + normalize a callback/IPN delivery (POST, snake_case JSON body). Returns
     * null for a capture-child IPN (200-ignore, §0.7).
     *
     * @param  array<string, mixed>  $headers  Laravel's lower-cased header bag.
     *
     * @throws WebhookSignatureException
     */
    public function fromWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        // (1) Fail CLOSED on an empty configured server key — BEFORE touching the body.
        // hash_hmac(…, '') is attacker-computable, so an unset key would accept forged
        // callbacks on BOTH schemes (the Paymob requireHmacSecret precedent).
        if ($this->serverKey === '') {
            throw WebhookSignatureException::for('paytabs', 'missing_webhook_secret');
        }

        // (2) Read the custom `Signature` header case-insensitively over Laravel's
        // lower-cased, array-wrapped bag. Absent/empty → not verifiable.
        $received = $this->headerValue($headers, 'signature');
        if ($received === '') {
            throw WebhookSignatureException::for('paytabs', 'missing_signature');
        }

        // (3) HMAC-SHA256 (hex) over the ENTIRE RAW $payload string AS RECEIVED — never
        // a json_decode + re-encode before hashing (key order/whitespace change the
        // digest). The frozen parseWebhook signature hands exactly this raw string.
        if (! $this->signature->verifyRawBody($payload, $received)) {
            throw WebhookSignatureException::for('paytabs', 'signature_mismatch');
        }

        /** @var mixed $decoded */
        $decoded = json_decode($payload, true);
        if (! is_array($decoded)) {
            throw WebhookSignatureException::for('paytabs', 'invalid_payload');
        }

        /** @var array<string, mixed> $object */
        $object = $decoded;

        if ($this->scalar($object['tran_ref'] ?? null) === '') {
            throw WebhookSignatureException::for('paytabs', 'invalid_payload');
        }

        return $this->routeIpn($object);
    }

    /**
     * Verify a browser return (camelCase form fields, forwarded as a query) and
     * normalize the extractable fields into the transaction shape fromTransaction
     * consumes (design §3.6, §5.2). The gateway's parseReturn calls this to VERIFY (and
     * to gate the null cases), then performs the authoritative POST /payment/query
     * retrieve-confirm and re-normalizes via fromInquiry — because the signed return
     * carries NO tran_type/amount and PayTabs marks the channel non-authoritative.
     *
     * Returns null for a non-PayTabs return (no tranRef + no signature) or a signed but
     * unconfirmable return (no tranRef) → the ingress 200-ignores.
     *
     * @param  array<string, mixed>  $query  The return's key/value pairs (forwarded query).
     * @param  array<string, mixed>  $headers
     *
     * @throws WebhookSignatureException
     */
    public function fromReturn(array $query, array $headers): ?NormalizedEvent
    {
        // Fail CLOSED on an empty configured server key FIRST — the return IS signed
        // (unlike MyFatoorah/Tap), so the Paymob dual-channel guard protects it too.
        if ($this->serverKey === '') {
            throw WebhookSignatureException::for('paytabs', 'missing_webhook_secret');
        }

        $tranRef = $this->fieldValue($query, 'tranRef');
        $received = $this->fieldValue($query, 'signature');

        // Not a PayTabs return at all → 200-ignore.
        if ($tranRef === '' && $received === '') {
            return null;
        }

        // A PayTabs return MUST be signed.
        if ($received === '') {
            throw WebhookSignatureException::for('paytabs', 'missing_signature');
        }

        // Sorted-querystring HMAC over the field pairs (concatenateReturn drops the
        // `signature` field itself) — lossless for the POST→GET forwarding stub because
        // the pre-image is built from the KEY/VALUE PAIRS, not the transport bytes.
        if (! $this->signature->verifyReturnFields($query, $received)) {
            throw WebhookSignatureException::for('paytabs', 'signature_mismatch');
        }

        // Signed but no confirmable id → 200-ignore.
        if ($tranRef === '') {
            return null;
        }

        // Normalize the camelCase return into the SNAKE_CASE transaction shape the
        // single owner consumes — its status is preliminary (the return carries no
        // tran_type/amount); the gateway's retrieve-confirm supplies the authoritative
        // object. Only the gatewayReference (tranRef) is load-bearing here.
        return $this->fromTransaction([
            'tran_ref' => $tranRef,
            'tran_type' => '',
            'payment_result' => ['response_status' => $this->fieldValue($query, 'respStatus')],
        ]);
    }

    /**
     * The /payment/query projection (design §3.6): normalize the retrieve response for
     * the return channel's retrieve-confirm through the SAME single owner as the webhook,
     * so the return collapses onto the webhook's dedupe slot by construction.
     *
     * @param  array<string, mixed>  $tx  The PayTabs /payment/query transaction object.
     */
    public function fromInquiry(array $tx): NormalizedEvent
    {
        return $this->fromTransaction($tx);
    }

    /**
     * The single normalization owner (design §3.4, §5.4) — consumes a MAINLINE
     * transaction object (the verified IPN body, the camelCase-mapped return shape, or
     * the /payment/query response — all the same snake_case shape) and emits the
     * canonical NormalizedEvent. Child routing lives in fromWebhook (routeIpn) BEFORE
     * this is reached, so this never sees a capture/refund/void child.
     *
     * @param  array<string, mixed>  $tx
     * @param  array<string, mixed>  $context
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromTransaction(array $tx, array $context = []): NormalizedEvent
    {
        $reference = $this->scalar($tx['tran_ref'] ?? null);
        $status = $this->status->fromTransaction(
            $tx,
            ['gateway_reference' => $reference, 'type' => self::TYPE] + $context,
        );

        $currency = strtoupper($this->scalar($tx['cart_currency'] ?? null));
        // The raw-body / retrieve envelope authenticates the WHOLE delivery, so
        // cart_amount is gateway-grade after verification (the Paymob/Tap posture).
        $amountMinor = $this->minorUnits($tx['cart_amount'] ?? null, $currency);

        return new NormalizedEvent(
            eventId: $this->dedup->key(
                'paytabs',
                $reference,
                $this->statusComponent($status, $amountMinor),
                $this->sentinel(),
            ),
            type: self::TYPE,
            gatewayReference: $reference,
            status: $status,
            occurredAt: $this->occurredAt($tx),
            // A+Auth → the held amount rides the same integrity envelope as the status.
            amountAuthorized: $status === PaymentStatus::RequiresCapture
                ? $this->moneyMinor($amountMinor, $currency)
                : null,
            // A+Sale/Capture-mainline → the captured total (applyEventResult overlays it).
            amountCaptured: $status === PaymentStatus::Succeeded
                ? $this->moneyMinor($amountMinor, $currency)
                : null,
            raw: $tx,
            // Single-axis reference model (§3.1): tran_ref round-trips every channel, so
            // the row is never re-keyed → the ingress alternate-ref loop stays dormant.
            alternateReferences: [],
        );
    }

    /**
     * Route a verified IPN by tran_type + previous_tran_ref (design §3.4 step 5). A
     * capture child → null (200-ignore); a refund child → status-confirm (amountRefunded
     * null); a void/release child → Canceled; a mainline (or a parentless child) →
     * fromTransaction.
     *
     * @param  array<string, mixed>  $object
     */
    private function routeIpn(array $object): ?NormalizedEvent
    {
        $tranType = strtolower(trim($this->scalar($object['tran_type'] ?? null)));
        $parent = $this->scalar($object['previous_tran_ref'] ?? null);

        if ($parent !== '') {
            if ($tranType === 'capture') {
                // §0.7 — cannot classify full-vs-partial from the IPN; the API capture()
                // path + reconcile own capture truth. Premature-Succeeded hazard averted.
                return null;
            }

            if ($tranType === 'refund') {
                return $this->refundChildEvent($object, $parent);
            }

            if ($tranType === 'void' || $tranType === 'release') {
                return $this->canceledChildEvent($object, $parent);
            }
        }

        return $this->fromTransaction($object);
    }

    /**
     * A refund child normalized to its PARENT (design §0.8) — STATUS CONFIRMATION only,
     * amountRefunded === null. A per-refund figure written to the ABSOLUTE overlay slot
     * would regress the cumulative on the 2nd+ partial (the MyFatoorah-blocker class);
     * the API refund() path returns the increment PaymentManager accumulates. The child's
     * own tran_ref is retained ONLY as the dedupe discriminator so two distinct
     * partial-refund IPNs never collide; the per-refund amount stays observable in `raw`.
     *
     * @param  array<string, mixed>  $object
     */
    private function refundChildEvent(array $object, string $parent): NormalizedEvent
    {
        $childRef = $this->scalar($object['tran_ref'] ?? null);

        return new NormalizedEvent(
            eventId: $this->dedup->key('paytabs', $parent, 'refunded:'.$childRef, $this->sentinel()),
            type: self::TYPE,
            gatewayReference: $parent,
            status: PaymentStatus::Refunded,
            occurredAt: $this->occurredAt($object),
            amountRefunded: null,
            raw: $object,
            alternateReferences: [],
        );
    }

    /**
     * A void/release child normalized to its PARENT → Canceled.
     *
     * @param  array<string, mixed>  $object
     */
    private function canceledChildEvent(array $object, string $parent): NormalizedEvent
    {
        return new NormalizedEvent(
            eventId: $this->dedup->key('paytabs', $parent, 'canceled', $this->sentinel()),
            type: self::TYPE,
            gatewayReference: $parent,
            status: PaymentStatus::Canceled,
            occurredAt: $this->occurredAt($object),
            raw: $object,
            alternateReferences: [],
        );
    }

    /**
     * The EventDedup status component (design §3.5): the mapped status EXTENDED with a
     * cumulative-money discriminator for the captured state so two distinct partials
     * never collide even under one reference. Both channels compute the identical value
     * off the same object shape → the cross-channel collapse holds.
     */
    private function statusComponent(PaymentStatus $status, int $amountMinor): string
    {
        return match ($status) {
            PaymentStatus::Succeeded => 'succeeded:'.$amountMinor,
            PaymentStatus::RequiresCapture => 'requires_capture',
            PaymentStatus::Processing => 'processing',
            PaymentStatus::Canceled => 'canceled',
            PaymentStatus::Failed => 'failed',
            PaymentStatus::Expired => 'expired',
            PaymentStatus::Refunded => 'refunded:'.$amountMinor,
            default => $status->value,
        };
    }

    /**
     * occurredAt = payment_result.transaction_time (parsed UTC) ?? now-UTC (design §3.4,
     * the Paymob occurredAt rule). It drives only the monotonic stale guard; a wrong/absent
     * value never breaks the collapse (the dedupe uses the fixed sentinel).
     *
     * @param  array<string, mixed>  $tx
     */
    private function occurredAt(array $tx): \DateTimeInterface
    {
        $result = is_array($tx['payment_result'] ?? null) ? $tx['payment_result'] : [];
        $time = $this->scalar($result['transaction_time'] ?? null);

        if ($time !== '') {
            try {
                // A tz in the string wins; a naive value is pinned UTC so both channels
                // format an identical (unused-for-dedupe) timestamp.
                return new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
            } catch (\Exception) {
                // fall through to now-UTC
            }
        }

        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private function sentinel(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::DEDUPE_EPOCH);
    }

    /**
     * The integer minor units of a PayTabs amount (major-unit decimal string) via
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
     * array-wrapped header bag. '' when absent or non-scalar (the Tap/MyFatoorah helper).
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

    /**
     * Case-insensitively read a single return field value from the forwarded query.
     * '' when absent or non-scalar.
     *
     * @param  array<string, mixed>  $query
     */
    private function fieldValue(array $query, string $name): string
    {
        $name = strtolower($name);
        foreach ($query as $key => $value) {
            if (strtolower((string) $key) === $name) {
                return is_scalar($value) ? (string) $value : '';
            }
        }

        return '';
    }

    private function scalar(mixed $value): string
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
