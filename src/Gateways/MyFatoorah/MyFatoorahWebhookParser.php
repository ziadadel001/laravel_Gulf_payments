<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\MyFatoorah;

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Support\EventDedup;

/**
 * Verifies a MyFatoorah Webhook V2 delivery's HMAC and normalizes it into a
 * NormalizedEvent (DESIGN §3.4, §3.5, §5b). It also normalizes a server-side
 * GetPaymentStatus inquiry (the retrieve-based browser-return confirmation) so
 * the return channel and the webhook channel collapse onto ONE dedupe slot.
 *
 *  - fromWebhook(payload, headers): the server-to-server Webhook V2 callback
 *    (POST, JSON). Dispatches on Event.Code, verifies the event-specific HMAC via
 *    MyFatoorahHmac, then normalizes. Returns NULL for a well-formed but
 *    out-of-scope event (codes 3-7) — the ingress 200-ignores it. Those codes are
 *    ignored UNVERIFIED by necessity (no per-event signature field list is
 *    implemented for them) and can NEVER touch state (null never reaches ingest()).
 *  - fromInquiry(data, paymentId): the authoritative GetPaymentStatus `Data`
 *    projected into a NormalizedEvent — the browser return's integrity signal is a
 *    server-side retrieve (the unsigned `?paymentId` redirect carries no HMAC), so
 *    the gateway performs the HTTP call and hands the response `Data` here.
 *
 * ── Reference model (DESIGN §4) — single axis, no re-keying ───────────────────
 * The canonical $gatewayReference is ALWAYS the InvoiceId (payment: Data.Invoice.Id;
 * refund: Data.ReferencedInvoice.Id — the ORIGINAL invoice; return: the retrieve's
 * Data.InvoiceId). $alternateReferences is ALWAYS [] — the row is never re-keyed,
 * so WebhookController::ingest()'s alternate-reference loop never runs and the
 * ingress stays byte-identical.
 *
 * ── Dedupe / eventId (DESIGN §5b) — the deterministic collapse ────────────────
 * MyFatoorah shares NO timestamp between a webhook and a retrieve-based return, so
 * the timestamp axis is EXCLUDED from the dedupe key: a FIXED sentinel is passed
 * to EventDedup::key() and per-logical-event uniqueness rides on the reference +
 * an attempt/refund-scoped status component. Payment transitions (webhook Code 1
 * AND the return) key on "{status}:{PaymentId}" — Transaction.PaymentId is
 * HMAC-covered on the webhook and IS the return's own query input, so both
 * channels compose the identical string and collapse. Refund transitions key on
 * "refunded:{Refund.Id}" so two distinct partial refunds never collide.
 * $occurredAt stays REAL (drives the monotonic stale guard only).
 *
 * ── Money discipline (DESIGN §3.4, inverted from Paymob) ──────────────────────
 * A Code-1 payment event emits NO gateway-grade Money — no amount field is
 * HMAC-covered on that event (the signed set is Invoice.Id, Invoice.Status,
 * Transaction.Status, Transaction.PaymentId, Invoice.ExternalIdentifier), so
 * amounts stay null and reconcile/retrieve() supplies authoritative amounts. A
 * Code-2 refund ALSO emits NO gateway-grade amountRefunded: although its
 * Amount.ValueInBaseCurrency IS HMAC-covered, that value is a PER-REFUND delta while
 * the ledger slot (PaymentTransitioner::applyLedger → setAmountRefunded) is ABSOLUTE
 * / cumulative — built for Stripe's cumulative charge.refunded. Writing a per-refund
 * delta into an absolute slot would REGRESS the cumulative on the 2nd+ sequential
 * partial (e.g. 8.000 → 4.000) and demote Refunded → PartiallyRefunded. So the refund
 * webhook is a STATUS CONFIRMATION only: the MakeRefund API path owns the authoritative
 * cumulative ledger and reconcile/retrieve() backstops any portal-initiated refund; the
 * per-refund figure remains observable in `raw`. The retrieve-based fromInquiry() DOES
 * emit amountCaptured — that Data came over TLS from MyFatoorah, not from the browser.
 */
final class MyFatoorahWebhookParser
{
    private const TYPE_PAYMENT = 'myfatoorah.payment_status_changed';

    private const TYPE_REFUND = 'myfatoorah.refund_status_changed';

    /**
     * The FIXED sentinel fed to EventDedup::key() — NEVER the event time (DESIGN
     * §5b). The webhook and the retrieve-based return share no timestamp, so the
     * timestamp axis is excluded from the key and this constant stands in its place.
     */
    private const DEDUPE_EPOCH = '2000-01-01T00:00:00+00:00';

    private readonly MyFatoorahHmac $hmac;

    private readonly string $webhookSecret;

    private readonly EventDedup $dedup;

    /**
     * Mirrors the package's parser convention (StripeWebhookParser(config,
     * status)): the parser owns HMAC verification, building its pure
     * MyFatoorahHmac from the config's webhook secret. EventDedup is a pure helper,
     * injectable for tests but defaulted so the provider's (config, status) binding
     * stays a two-argument call.
     */
    public function __construct(
        MyFatoorahConfig $config,
        private readonly MyFatoorahStatusMapper $status,
        ?EventDedup $dedup = null,
    ) {
        $this->webhookSecret = $config->webhookSecret;
        $this->hmac = new MyFatoorahHmac($this->webhookSecret);
        $this->dedup = $dedup ?? new EventDedup;
    }

    /**
     * Verify + normalize a Webhook V2 delivery (POST, JSON body). Returns null for
     * a well-formed out-of-scope event (Event.Code 3-7).
     *
     * @param  array<string, mixed>  $headers
     *
     * @throws WebhookSignatureException
     */
    public function fromWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        // Fail CLOSED on a misconfigured install: HMAC-SHA256 with an EMPTY secret
        // is computable by anyone (hash_hmac('sha256', $s, '') needs no secret), so a
        // Webhook V2 endpoint with no MYFATOORAH_WEBHOOK_SECRET set would accept
        // attacker-forged PAYMENT/REFUND events (fake Succeeded confirmations). Reject
        // every delivery before we even look at the body — the exact posture
        // StripeWebhookParser takes (no_webhook_secret_configured). The retrieve-based
        // return channel needs NO secret (it carries no HMAC and confirms via a TLS
        // GetPaymentStatus), so the guard lives here, not in fromInquiry().
        if ($this->webhookSecret === '') {
            throw WebhookSignatureException::for('myfatoorah', 'missing_webhook_secret');
        }

        /** @var mixed $decoded */
        $decoded = json_decode($payload, true);
        if (! is_array($decoded)) {
            throw WebhookSignatureException::for('myfatoorah', 'invalid_payload');
        }

        $event = $decoded['Event'] ?? null;
        if (! is_array($event)) {
            throw WebhookSignatureException::for('myfatoorah', 'invalid_payload');
        }

        $data = is_array($decoded['Data'] ?? null) ? $decoded['Data'] : [];

        return match ($this->eventCode($event)) {
            1 => $this->normalizePayment($event, $data, $headers),
            2 => $this->normalizeRefund($event, $data, $headers),
            default => null, // codes 3-7 (+ unknown): well-formed but out of scope → 200-ignore
        };
    }

    /**
     * Normalize an authoritative GetPaymentStatus `Data` node (the browser-return
     * confirmation, and the shared retrieve projection) into a NormalizedEvent.
     * The `type` is pinned to the SAME 'myfatoorah.payment_status_changed' as the
     * webhook so observers see ONE logical event type for one logical transition,
     * and the eventId is IDENTICAL to the webhook's for the same transition (the
     * §5b collapse).
     *
     * @param  array<string, mixed>  $data  The GetPaymentStatus response `Data` node.
     * @param  string  $paymentId  The queried PaymentId (the return's `?paymentId`).
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromInquiry(array $data, string $paymentId): NormalizedEvent
    {
        $invoiceId = $this->str($data['InvoiceId'] ?? null);
        $invoiceStatus = $this->str($data['InvoiceStatus'] ?? null);

        // One invoice can carry many attempts; the queried PaymentId identifies the
        // specific attempt (RESEARCH §3). Its per-attempt status feeds the mapper
        // only when the invoice rollup is still Pending.
        $matched = $this->matchTransaction($data, $paymentId);
        $status = $this->status->fromInquiry(
            $invoiceStatus,
            $this->nullableStr($matched['TransactionStatus'] ?? null),
            ['gateway_reference' => $invoiceId, 'payment_id' => $paymentId],
        );

        $occurredAt = $this->occurredAt($this->str($matched['TransactionDate'] ?? null));

        return new NormalizedEvent(
            eventId: $this->paymentEventId($invoiceId, $status, $paymentId),
            type: self::TYPE_PAYMENT,
            gatewayReference: $invoiceId,
            status: $status,
            occurredAt: $occurredAt,
            amountAuthorized: null,
            amountCaptured: $this->capturedAmount($status, $data, $matched),
            amountRefunded: null,
            raw: $data,
            alternateReferences: [],
        );
    }

    /**
     * Verify (payment field order) then normalize a PAYMENT_STATUS_CHANGED event.
     *
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $headers
     *
     * @throws WebhookSignatureException|UnmappedGatewayStatus
     */
    private function normalizePayment(array $event, array $data, array $headers): NormalizedEvent
    {
        $signature = $this->signature($headers);
        if (! $this->hmac->verifyPayment($data, $signature)) {
            throw WebhookSignatureException::for('myfatoorah', 'signature_mismatch');
        }

        $invoice = is_array($data['Invoice'] ?? null) ? $data['Invoice'] : [];
        $transaction = is_array($data['Transaction'] ?? null) ? $data['Transaction'] : [];

        $invoiceId = $this->str($invoice['Id'] ?? null);
        $paymentId = $this->str($transaction['PaymentId'] ?? null);

        $status = $this->status->fromWebhook(
            $this->nullableStr($invoice['Status'] ?? null),
            $this->nullableStr($transaction['Status'] ?? null),
            ['gateway_reference' => $invoiceId, 'type' => self::TYPE_PAYMENT],
        );

        return new NormalizedEvent(
            eventId: $this->paymentEventId($invoiceId, $status, $paymentId),
            type: self::TYPE_PAYMENT,
            gatewayReference: $invoiceId,
            status: $status,
            occurredAt: $this->occurredAt($this->str($event['CreationDate'] ?? null)),
            // No amount field is HMAC-covered on a payment event (DESIGN §3.4) —
            // emit NO gateway-grade Money; reconcile/retrieve() supplies amounts.
            amountAuthorized: null,
            amountCaptured: null,
            amountRefunded: null,
            raw: $data,
            alternateReferences: [],
        );
    }

    /**
     * Verify (refund field order) then normalize a REFUND_STATUS_CHANGED event.
     * REFUNDED advances to Refunded; CANCELED → null (200-ignore; refund-cancel
     * correction is reconcile's job in v2.3.0, Open Decision 6); any other status
     * → UnmappedGatewayStatus (loud).
     *
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $headers
     *
     * @throws WebhookSignatureException|UnmappedGatewayStatus
     */
    private function normalizeRefund(array $event, array $data, array $headers): ?NormalizedEvent
    {
        $signature = $this->signature($headers);
        if (! $this->hmac->verifyRefund($data, $signature)) {
            throw WebhookSignatureException::for('myfatoorah', 'signature_mismatch');
        }

        $refund = is_array($data['Refund'] ?? null) ? $data['Refund'] : [];
        $referenced = is_array($data['ReferencedInvoice'] ?? null) ? $data['ReferencedInvoice'] : [];

        // Refund.Status is HMAC-covered (REFUND_FIELDS), so this branch runs on
        // verified data.
        $refundStatus = $this->str($refund['Status'] ?? null);

        if ($refundStatus === 'CANCELED') {
            return null;
        }

        if ($refundStatus !== 'REFUNDED') {
            throw UnmappedGatewayStatus::for(
                'myfatoorah',
                'Refund.Status='.$refundStatus,
                ['type' => self::TYPE_REFUND],
            );
        }

        $invoiceId = $this->str($referenced['Id'] ?? null); // the ORIGINAL invoice — the row key
        $refundId = $this->str($refund['Id'] ?? null);

        return new NormalizedEvent(
            eventId: $this->dedup->key(
                'myfatoorah',
                $invoiceId,
                'refunded:'.$refundId,
                new \DateTimeImmutable(self::DEDUPE_EPOCH),
            ),
            type: self::TYPE_REFUND,
            gatewayReference: $invoiceId,
            status: PaymentStatus::Refunded,
            occurredAt: $this->occurredAt($this->str($event['CreationDate'] ?? null)),
            amountAuthorized: null,
            amountCaptured: null,
            // STATUS CONFIRMATION only — no gateway-grade amountRefunded. The signed
            // Amount.ValueInBaseCurrency is a PER-REFUND delta, but the ledger slot is
            // ABSOLUTE (setAmountRefunded); writing the delta would regress the
            // cumulative on the 2nd+ partial. The MakeRefund API path owns the
            // authoritative cumulative and reconcile/retrieve() backstops portal
            // refunds; the per-refund figure stays observable in `raw`.
            amountRefunded: null,
            raw: $data,
            alternateReferences: [],
        );
    }

    /**
     * The deterministic payment-transition dedupe key (DESIGN §5b): keyed on the
     * InvoiceId + "{status}:{PaymentId}" over the FIXED sentinel. The webhook and
     * the retrieve-based return compose the identical string for one transition and
     * collapse; two attempts on one invoice carry different PaymentIds → distinct
     * slots.
     */
    private function paymentEventId(string $invoiceId, PaymentStatus $status, string $paymentId): string
    {
        $component = $paymentId !== ''
            ? $status->value.':'.$paymentId
            : $status->value; // degraded but still deterministic when PaymentId absent

        return $this->dedup->key(
            'myfatoorah',
            $invoiceId,
            $component,
            new \DateTimeImmutable(self::DEDUPE_EPOCH),
        );
    }

    /**
     * The attempt whose PaymentId matches the queried id (RESEARCH §3), or [] when
     * none matches (→ the mapper reads "no attempt" as Processing for a Pending
     * invoice).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function matchTransaction(array $data, string $paymentId): array
    {
        $transactions = $data['InvoiceTransactions'] ?? null;
        if (! is_array($transactions) || $paymentId === '') {
            return [];
        }

        foreach ($transactions as $txn) {
            if (is_array($txn) && $this->str($txn['PaymentId'] ?? null) === $paymentId) {
                return $txn;
            }
        }

        return [];
    }

    /**
     * amountCaptured for a Succeeded inquiry: Money::of(InvoiceValue, currency),
     * currency from the matched transaction's Currency (fallback PaidCurrency). Null
     * when not Succeeded or the amount/currency is unresolvable.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $matched
     */
    private function capturedAmount(PaymentStatus $status, array $data, array $matched): ?Money
    {
        if ($status !== PaymentStatus::Succeeded) {
            return null;
        }

        $value = $data['InvoiceValue'] ?? null;
        if (! is_scalar($value)) {
            return null;
        }

        $currency = $this->nullableStr($matched['Currency'] ?? null)
            ?? $this->nullableStr($matched['PaidCurrency'] ?? null);
        if ($currency === null || $currency === '') {
            return null;
        }

        try {
            return Money::of((string) $value, $currency);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Dispatch key: Event.Code (int) with an Event.Name fallback (DESIGN §3.4).
     * Unknown → 0 (→ the match's default null-ignore).
     *
     * @param  array<string, mixed>  $event
     */
    private function eventCode(array $event): int
    {
        $code = $event['Code'] ?? null;
        if (is_int($code) || (is_string($code) && is_numeric($code))) {
            return (int) $code;
        }

        return match ($event['Name'] ?? null) {
            'PAYMENT_STATUS_CHANGED' => 1,
            'REFUND_STATUS_CHANGED' => 2,
            default => 0,
        };
    }

    /**
     * Read the `MyFatoorah-Signature` header CASE-INSENSITIVELY (Laravel's header
     * bag lower-cases keys and wraps each value in an array). Absent → 400.
     *
     * @param  array<string, mixed>  $headers
     *
     * @throws WebhookSignatureException
     */
    private function signature(array $headers): string
    {
        $value = $this->headerValue($headers, 'myfatoorah-signature');
        if ($value === '') {
            throw WebhookSignatureException::for('myfatoorah', 'missing_signature');
        }

        return $value;
    }

    /**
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

    private function occurredAt(string $timestamp): \DateTimeInterface
    {
        if ($timestamp === '') {
            return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        }

        try {
            return new \DateTimeImmutable($timestamp, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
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

    private function nullableStr(mixed $value): ?string
    {
        if ($value === null || is_array($value)) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }
}
