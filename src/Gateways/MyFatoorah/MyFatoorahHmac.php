<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\MyFatoorah;

/**
 * Pure, dependency-free HMAC-SHA256 (base64) calculator/verifier for MyFatoorah
 * Webhook V2 signatures (DESIGN §5, RESEARCH §5.5). No framework, no HTTP, no
 * config object — just the portal webhook secret and the documented per-event
 * field concatenation. This is the single source of truth for MyFatoorah
 * signature integrity, and it also SIGNS fixtures for the test suite (so a test
 * can build a genuinely-valid callback via signPayment()/signRefund()).
 *
 * ── The algorithm (RESEARCH §5.5) ────────────────────────────────────────────
 * Unlike Stripe/Paymob ("HMAC over the whole raw body" / "value-only concat"),
 * MyFatoorah signs an EVENT-TYPE-SPECIFIC ordered list of `Key=Value` pairs:
 *   1. dispatch on the event type → that event's HARDCODED ordered field list;
 *   2. resolve each dot-path against the decoded `Data` node — null/missing
 *      contributes `Key=` (empty value, the KEY is KEPT, never dropped, never the
 *      literal "null");
 *   3. join as `Key1=Value1,Key2=Value2,...` (comma separator, no spaces);
 *   4. base64_encode(hash_hmac('sha256', $string, $secret, binary: true)) — RAW
 *      digest, UTF-8;
 *   5. compare to the `MyFatoorah-Signature` header via hash_equals (ALWAYS,
 *      never ===).
 *
 * ── ⚠ OPEN DECISION 1 — MUST SANDBOX-VERIFY BEFORE PRODUCTION ─────────────────
 * MyFatoorah's docs publish TWO CONFLICTING payment-event field lists: the
 * compact 5-field per-event list below (the Payment Status Data Model page — the
 * WORKING ASSUMPTION here, being the more specific/recent source) vs a 20-field
 * alphabetical list on the general Webhook Signature page (likely the legacy v1
 * `TransactionStatusChanged` shape). Neither is trusted blindly. Before shipping
 * to production, capture a REAL sandbox webhook delivery (portal test/resend
 * trigger), diff the actual signed field set — and the numeric value rendering
 * ("30" vs "30.0") — against both lists, then PIN. The isolation guarantee: the
 * ordered field lists live ONLY in ::PAYMENT_FIELDS / ::REFUND_FIELDS below, so
 * the pin is a ONE-CONST CHANGE plus a worked-example unit-test update (the exact
 * PaymobHmac ratification procedure). The field lists are NEVER re-derived or
 * re-sorted at runtime — that is the Paymob #1-failure-mode lesson.
 */
final class MyFatoorahHmac
{
    /**
     * PAYMENT_STATUS_CHANGED (Event.Code 1) ordered field list — resolved against
     * the payload's `Data` node. WORKING ASSUMPTION (Open Decision 1) — pin here.
     *
     * @var list<string>
     */
    private const PAYMENT_FIELDS = [
        'Invoice.Id',
        'Invoice.Status',
        'Transaction.Status',
        'Transaction.PaymentId',
        'Invoice.ExternalIdentifier',
    ];

    /**
     * REFUND_STATUS_CHANGED (Event.Code 2) ordered field list — resolved against
     * the payload's `Data` node. WORKING ASSUMPTION (Open Decision 1) — pin here.
     *
     * @var list<string>
     */
    private const REFUND_FIELDS = [
        'Refund.Id',
        'Refund.Status',
        'Amount.ValueInBaseCurrency',
        'ReferencedInvoice.Id',
    ];

    public function __construct(
        private readonly string $secret,
    ) {}

    /**
     * Build the ordered `Key=Value,...` concatenation for a PAYMENT event from its
     * decoded `Data` node (e.g. "Invoice.Id=6409988,Invoice.Status=PAID,...").
     *
     * @param  array<string, mixed>  $data
     */
    public function concatenatePayment(array $data): string
    {
        return $this->concatenate(self::PAYMENT_FIELDS, $data);
    }

    /**
     * Build the ordered `Key=Value,...` concatenation for a REFUND event from its
     * decoded `Data` node (e.g. "Refund.Id=111147,Refund.Status=REFUNDED,...").
     *
     * @param  array<string, mixed>  $data
     */
    public function concatenateRefund(array $data): string
    {
        return $this->concatenate(self::REFUND_FIELDS, $data);
    }

    /**
     * base64(HMAC-SHA256 raw binary digest) of a prepared concatenation string —
     * the exact value MyFatoorah puts in the `MyFatoorah-Signature` header.
     */
    public function compute(string $concatenation): string
    {
        return base64_encode(hash_hmac('sha256', $concatenation, $this->secret, true));
    }

    /**
     * Timing-safe comparison of a computed signature against a received one.
     */
    public function verify(string $concatenation, string $expected): bool
    {
        return hash_equals($this->compute($concatenation), $expected);
    }

    /**
     * Sign a PAYMENT event's `Data` node → the base64 signature MyFatoorah sends.
     * Used to build genuinely-valid fixtures in tests.
     *
     * @param  array<string, mixed>  $data
     */
    public function signPayment(array $data): string
    {
        return $this->compute($this->concatenatePayment($data));
    }

    /**
     * Sign a REFUND event's `Data` node → the base64 signature MyFatoorah sends.
     *
     * @param  array<string, mixed>  $data
     */
    public function signRefund(array $data): string
    {
        return $this->compute($this->concatenateRefund($data));
    }

    /**
     * Verify a PAYMENT event's `Data` node against a received signature.
     *
     * @param  array<string, mixed>  $data
     */
    public function verifyPayment(array $data, string $expected): bool
    {
        return $this->verify($this->concatenatePayment($data), $expected);
    }

    /**
     * Verify a REFUND event's `Data` node against a received signature.
     *
     * @param  array<string, mixed>  $data
     */
    public function verifyRefund(array $data, string $expected): bool
    {
        return $this->verify($this->concatenateRefund($data), $expected);
    }

    /**
     * Resolve each field's dot-path against $data and join `Key=Value` with commas.
     * A null/missing value keeps its key with an empty value ("Key=").
     *
     * @param  list<string>  $fields
     * @param  array<string, mixed>  $data
     */
    private function concatenate(array $fields, array $data): string
    {
        $pairs = [];
        foreach ($fields as $field) {
            $pairs[] = $field.'='.$this->stringify($this->resolve($data, $field));
        }

        return implode(',', $pairs);
    }

    /**
     * Walk a dot-path (e.g. "Invoice.Id") against a nested decoded payload node.
     * Any missing segment yields null (→ rendered as an empty value, key kept).
     *
     * @param  array<string, mixed>  $data
     */
    private function resolve(array $data, string $path): mixed
    {
        $node = $data;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return null;
            }
            /** @var mixed $node */
            $node = $node[$segment];
        }

        return $node;
    }

    /**
     * Render one value: booleans → lowercase true/false, null/missing/array → ''
     * (key kept), everything else cast to string exactly as received (numbers stay
     * as-received — verify "30" vs "30.0" against the sandbox capture, Open
     * Decision 1). Mirrors PaymobHmac::stringify so signing a fixture and verifying
     * a real delivery render identically.
     */
    private function stringify(mixed $value): string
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
