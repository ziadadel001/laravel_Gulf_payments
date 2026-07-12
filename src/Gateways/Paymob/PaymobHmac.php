<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Paymob;

/**
 * Pure, dependency-free HMAC-SHA512 calculator for Paymob transaction callbacks
 * (RESEARCH §4d, DESIGN §5). No framework, no HTTP, no config object — just the
 * dashboard `hmac_secret` and the documented field concatenation. This is the
 * single source of truth for Paymob signature integrity, and it also SIGNS
 * fixtures for the test suite (so a test can build a genuinely-valid callback).
 *
 * ── The ordered field list (HARDCODED, NEVER re-sorted at runtime) ────────────
 * Paymob pre-sorted these once and documents them verbatim; the #1 failure mode
 * is re-deriving the sort (alphabetical-by-full-path, etc.) instead of using the
 * documented literal order. It is a `const`, not a computed array. The two
 * VARIABLE fields are the transaction id (position 6) and the order id
 * (position 14); everything else is a fixed key.
 *
 *   amount_cents, created_at, currency, error_occured, has_parent_transaction,
 *   <txn id>, integration_id, is_3d_secure, is_auth, is_capture, is_refunded,
 *   is_standalone_payment, is_voided, <order id>, owner, pending,
 *   source_data.pan, source_data.sub_type, source_data.type, success
 *
 * (RESEARCH §4d documents 20 concatenated values — the worked example in that
 * file concatenates exactly these 20; the driver design's "19-field" shorthand
 * is an off-by-one label, the value list is authoritative and locked here by the
 * worked-example unit test.)
 *
 * ── Two key maps, ONE algorithm ───────────────────────────────────────────────
 *  - WEBHOOK (POST, nested JSON): txn id at obj.id, order id at obj.order.id,
 *    source_data.* at obj.source_data.*; booleans arrive as real JSON booleans
 *    (rendered lowercase true/false), numbers unquoted.
 *  - RETURN (GET, flat query): txn id at `id`, order id at `order_id` with a
 *    documented `order` fallback (RESEARCH §4c / DESIGN Open Decision 5), and the
 *    dotted keys arrive literally as "source_data.pan" etc. Values are the raw
 *    query strings.
 *
 * The concatenation renders each value with the SAME rule (bool → "true"/"false",
 * null → "", everything else cast to string) so a caller can sign either shape.
 * Comparison is ALWAYS hash_equals() (never ===) — a timing-safe check.
 */
final class PaymobHmac
{
    public function __construct(
        private readonly string $secret,
    ) {}

    /**
     * Build the ordered concatenation string from a WEBHOOK `obj` node (the
     * decoded value of the top-level "obj" key on the POST payload).
     *
     * @param  array<string, mixed>  $obj
     */
    public function concatenateWebhook(array $obj): string
    {
        $order = is_array($obj['order'] ?? null) ? $obj['order'] : [];
        $source = is_array($obj['source_data'] ?? null) ? $obj['source_data'] : [];

        return $this->concatenate([
            $obj['amount_cents'] ?? null,
            $obj['created_at'] ?? null,
            $obj['currency'] ?? null,
            $obj['error_occured'] ?? null,
            $obj['has_parent_transaction'] ?? null,
            $obj['id'] ?? null,
            $obj['integration_id'] ?? null,
            $obj['is_3d_secure'] ?? null,
            $obj['is_auth'] ?? null,
            $obj['is_capture'] ?? null,
            $obj['is_refunded'] ?? null,
            $obj['is_standalone_payment'] ?? null,
            $obj['is_voided'] ?? null,
            $order['id'] ?? null,
            $obj['owner'] ?? null,
            $obj['pending'] ?? null,
            $source['pan'] ?? null,
            $source['sub_type'] ?? null,
            $source['type'] ?? null,
            $obj['success'] ?? null,
        ]);
    }

    /**
     * Build the ordered concatenation string from a RETURN flat query. Order id
     * is read as `order_id` with an `order` fallback (RESEARCH §4c).
     *
     * On the browser RETURN (GET) channel PHP rewrites '.' in a query-param NAME
     * to '_', so a real Paymob return carrying `source_data.pan` arrives in
     * $request->query() as `source_data_pan`. Each dotted field is therefore read
     * dotted-or-underscore (dotted first, underscore fallback) so a real, mangled
     * return concatenates its true source_data values instead of ''. The WEBHOOK
     * (POST/JSON) path is unaffected — JSON keys are literal, never mangled.
     *
     * @param  array<string, mixed>  $query
     */
    public function concatenateReturn(array $query): string
    {
        $orderId = $query['order_id'] ?? $query['order'] ?? null;

        return $this->concatenate([
            $query['amount_cents'] ?? null,
            $query['created_at'] ?? null,
            $query['currency'] ?? null,
            $query['error_occured'] ?? null,
            $query['has_parent_transaction'] ?? null,
            $query['id'] ?? null,
            $query['integration_id'] ?? null,
            $query['is_3d_secure'] ?? null,
            $query['is_auth'] ?? null,
            $query['is_capture'] ?? null,
            $query['is_refunded'] ?? null,
            $query['is_standalone_payment'] ?? null,
            $query['is_voided'] ?? null,
            $orderId,
            $query['owner'] ?? null,
            $query['pending'] ?? null,
            $query['source_data.pan'] ?? $query['source_data_pan'] ?? null,
            $query['source_data.sub_type'] ?? $query['source_data_sub_type'] ?? null,
            $query['source_data.type'] ?? $query['source_data_type'] ?? null,
            $query['success'] ?? null,
        ]);
    }

    /**
     * HMAC-SHA512 hex digest of a prepared concatenation string.
     */
    public function compute(string $concatenation): string
    {
        return hash_hmac('sha512', $concatenation, $this->secret);
    }

    /**
     * Timing-safe comparison of a computed digest against a received `hmac`.
     */
    public function verify(string $concatenation, string $expected): bool
    {
        return hash_equals($this->compute($concatenation), $expected);
    }

    /**
     * Sign a WEBHOOK `obj` node → the hex digest Paymob would send. Used to build
     * valid fixtures in tests.
     *
     * @param  array<string, mixed>  $obj
     */
    public function signWebhook(array $obj): string
    {
        return $this->compute($this->concatenateWebhook($obj));
    }

    /**
     * Sign a RETURN flat query → the hex digest Paymob would append as `?hmac=`.
     *
     * @param  array<string, mixed>  $query
     */
    public function signReturn(array $query): string
    {
        return $this->compute($this->concatenateReturn($query));
    }

    /**
     * Verify a WEBHOOK `obj` against a received hmac (convenience for the parser).
     *
     * @param  array<string, mixed>  $obj
     */
    public function verifyWebhook(array $obj, string $expected): bool
    {
        return $this->verify($this->concatenateWebhook($obj), $expected);
    }

    /**
     * Verify a RETURN flat query against a received hmac.
     *
     * @param  array<string, mixed>  $query
     */
    public function verifyReturn(array $query, string $expected): bool
    {
        return $this->verify($this->concatenateReturn($query), $expected);
    }

    /**
     * Render the ordered values into the separator-less concatenation Paymob
     * signs: booleans become lowercase literals, null becomes empty, everything
     * else is cast to string exactly as received (numbers stay unquoted).
     *
     * @param  array<int, mixed>  $values
     */
    private function concatenate(array $values): string
    {
        return implode('', array_map($this->stringify(...), $values));
    }

    private function stringify(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null) {
            return '';
        }

        if (is_array($value)) {
            return '';
        }

        return (string) $value;
    }
}
