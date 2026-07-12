<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Paymob;

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Support\EventDedup;

/**
 * Verifies a Paymob transaction callback's HMAC and normalizes it into a
 * NormalizedEvent (DESIGN §4, §5). ONE algorithm, TWO entry points:
 *
 *  - fromWebhook(payload, headers): the server-to-server Transaction Processed
 *    callback (POST, nested JSON, `type: "transaction.processed"`) — the
 *    authoritative channel.
 *  - fromReturn(query, headers): the browser Transaction Response callback (GET,
 *    flat query, `type: "transaction.response"`) — UX, still HMAC-verified.
 *
 * Both verify via PaymobHmac (mismatch OR absent `hmac` → WebhookSignatureException,
 * which the ingress boundary turns into a 400) and then run the SAME normalization,
 * so a return and its later webhook for the same logical transition collapse onto
 * ONE EventDedup slot (identical canonical txn id + status component + covered
 * created_at → identical eventId).
 *
 * ── Reference model (DESIGN §4) ──────────────────────────────────────────────
 *  - canonical $gatewayReference = the TRANSACTION id (obj.id / flat id); for a
 *    refund/void/capture CHILD event (has_parent_transaction true + a
 *    parent_transaction present) it normalizes to the PARENT transaction id, so
 *    follow-up callbacks always resolve to the original payment row.
 *  - $alternateReferences = [order id, merchant_order_id] — the trailing-additive
 *    seam WebhookController consults when the primary (txn-id) lookup misses,
 *    which re-keys the ledger row order-id → txn-id on first confirmation.
 *
 * ── Money discipline (DESIGN §5) ─────────────────────────────────────────────
 *  - Money fields come EXCLUSIVELY from the HMAC-covered amount_cents/currency
 *    (gateway-grade integrity after hash_equals).
 *  - Uncovered advisory fields (refunded_amount_cents, captured_amount) are
 *    bounds-checked against the covered amount (a value > covered or < 0 is
 *    dropped to null — reconcile then supplies truth via retrieve()); they never
 *    gate a status transition.
 */
final class PaymobWebhookParser
{
    private const TYPE_WEBHOOK = 'transaction.processed';

    private const TYPE_RETURN = 'transaction.response';

    private readonly PaymobHmac $hmac;

    private readonly string $hmacSecret;

    private readonly EventDedup $dedup;

    /**
     * Mirrors the package's parser convention (StripeWebhookParser(config,
     * status)): the parser owns HMAC verification, building its pure PaymobHmac
     * from the config's hmac_secret. EventDedup is a pure helper, injectable for
     * tests but defaulted so the provider's (config, status) binding stays a
     * two-argument call.
     */
    public function __construct(
        PaymobConfig $config,
        private readonly PaymobStatusMapper $status,
        ?EventDedup $dedup = null,
    ) {
        $this->hmacSecret = $config->hmacSecret;
        $this->hmac = new PaymobHmac($this->hmacSecret);
        $this->dedup = $dedup ?? new EventDedup;
    }

    /**
     * Fail CLOSED on a misconfigured install: HMAC-SHA512 with an EMPTY secret is
     * computable by anyone (hash_hmac needs no secret when the key is ''), so a
     * callback endpoint with no `hmac_secret` set — on EITHER the webhook or the
     * browser-return channel, both of which verify against this secret — would
     * accept attacker-forged transaction callbacks. Reject before touching the
     * body, matching StripeWebhookParser's no_webhook_secret_configured and the
     * MyFatoorah missing_webhook_secret precedent.
     *
     * @throws WebhookSignatureException
     */
    private function requireHmacSecret(): void
    {
        if ($this->hmacSecret === '') {
            throw WebhookSignatureException::for('paymob', 'missing_hmac_secret');
        }
    }

    /**
     * Verify + normalize a Transaction Processed callback (POST, JSON body).
     *
     * @param  array<string, mixed>  $headers
     *
     * @throws WebhookSignatureException
     */
    public function fromWebhook(string $payload, array $headers): NormalizedEvent
    {
        $this->requireHmacSecret();

        /** @var mixed $decoded */
        $decoded = json_decode($payload, true);
        if (! is_array($decoded)) {
            throw WebhookSignatureException::for('paymob', 'invalid_payload');
        }

        $obj = $decoded['obj'] ?? null;
        if (! is_array($obj)) {
            throw WebhookSignatureException::for('paymob', 'missing_transaction_object');
        }

        $received = $this->receivedHmac(
            $decoded['hmac'] ?? ($obj['hmac'] ?? null),
        );

        if (! $this->hmac->verifyWebhook($obj, $received)) {
            throw WebhookSignatureException::for('paymob', 'hmac_mismatch');
        }

        return $this->normalize($this->fieldsFromWebhook($obj), self::TYPE_WEBHOOK);
    }

    /**
     * Verify + normalize a Transaction Response callback (GET, flat query).
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     *
     * @throws WebhookSignatureException
     */
    public function fromReturn(array $query, array $headers): NormalizedEvent
    {
        $this->requireHmacSecret();

        $received = $this->receivedHmac($query['hmac'] ?? null);

        if (! $this->hmac->verifyReturn($query, $received)) {
            throw WebhookSignatureException::for('paymob', 'hmac_mismatch');
        }

        return $this->normalize($this->fieldsFromReturn($query), self::TYPE_RETURN);
    }

    /**
     * Shared normalization over a channel-agnostic field map (already keyed
     * consistently and with booleans coerced to PHP bool).
     *
     * @param  array<string, mixed>  $fields
     */
    private function normalize(array $fields, string $type): NormalizedEvent
    {
        $txnId = $this->scalar($fields['id'] ?? null);
        $parent = $this->scalar($fields['parent_transaction'] ?? null);
        $hasParent = $this->bool($fields['has_parent_transaction'] ?? null);

        // Layer 1 of the child-callback hardening (DESIGN §10c), pure + always-on
        // (both channels). parent_transaction is NOT HMAC-covered, so on a SIGNED
        // child event (has_parent_transaction true) an empty pointer would silently
        // fall back to the child's own id and can only ever mis-key the row — and a
        // missing SIGNED order_id removes the corroboration anchor Layer 2 needs.
        // Both are hard rejects here (ingress 400, state untouched) rather than a
        // silent mis-key.
        if ($hasParent) {
            if ($parent === '') {
                throw WebhookSignatureException::for('paymob', 'child_missing_parent');
            }

            if ($this->scalar($fields['order_id'] ?? null) === '') {
                throw WebhookSignatureException::for('paymob', 'child_missing_order');
            }
        }

        // A refund/void/capture CHILD event carries the ORIGINAL txn id in
        // parent_transaction — normalize to it so follow-ups key the payment row.
        $canonical = ($hasParent && $parent !== '')
            ? $parent
            : $txnId;

        $status = $this->status->fromCallback(
            success: $this->bool($fields['success'] ?? null),
            pending: $this->bool($fields['pending'] ?? null),
            isAuth: $this->bool($fields['is_auth'] ?? null),
            isCapture: $this->bool($fields['is_capture'] ?? null),
            isRefunded: $this->bool($fields['is_refunded'] ?? null),
            isVoided: $this->bool($fields['is_voided'] ?? null),
            context: ['gateway_reference' => $canonical, 'type' => $type],
        );

        $occurredAt = $this->occurredAt($this->scalar($fields['created_at'] ?? null));

        $currency = strtoupper($this->scalar($fields['currency'] ?? null));
        $coveredMinor = $this->intOrNull($fields['amount_cents'] ?? null);

        return new NormalizedEvent(
            eventId: $this->dedup->key(
                'paymob',
                $canonical,
                $this->statusComponent($status, $fields),
                $occurredAt,
            ),
            type: $type,
            gatewayReference: $canonical,
            status: $status,
            occurredAt: $occurredAt,
            amountAuthorized: $this->amountAuthorized($status, $coveredMinor, $currency),
            amountCaptured: $this->amountCaptured($status, $fields, $coveredMinor, $currency),
            amountRefunded: $this->amountRefunded($status, $fields, $coveredMinor, $currency),
            raw: $fields,
            alternateReferences: $this->alternateReferences($fields),
        );
    }

    /**
     * Flatten a webhook `obj` node into the shared field map (PHP-typed values).
     *
     * @param  array<string, mixed>  $obj
     * @return array<string, mixed>
     */
    private function fieldsFromWebhook(array $obj): array
    {
        $order = is_array($obj['order'] ?? null) ? $obj['order'] : [];
        $source = is_array($obj['source_data'] ?? null) ? $obj['source_data'] : [];

        return [
            'amount_cents' => $obj['amount_cents'] ?? null,
            'created_at' => $obj['created_at'] ?? null,
            'currency' => $obj['currency'] ?? null,
            'error_occured' => $obj['error_occured'] ?? null,
            'has_parent_transaction' => $obj['has_parent_transaction'] ?? null,
            'id' => $obj['id'] ?? null,
            'integration_id' => $obj['integration_id'] ?? null,
            'is_3d_secure' => $obj['is_3d_secure'] ?? null,
            'is_auth' => $obj['is_auth'] ?? null,
            'is_capture' => $obj['is_capture'] ?? null,
            'is_refunded' => $obj['is_refunded'] ?? null,
            'is_standalone_payment' => $obj['is_standalone_payment'] ?? null,
            'is_voided' => $obj['is_voided'] ?? null,
            'order_id' => $order['id'] ?? null,
            'merchant_order_id' => $order['merchant_order_id'] ?? null,
            'owner' => $obj['owner'] ?? null,
            'pending' => $obj['pending'] ?? null,
            'parent_transaction' => $obj['parent_transaction'] ?? null,
            'refunded_amount_cents' => $obj['refunded_amount_cents'] ?? null,
            'captured_amount' => $obj['captured_amount'] ?? null,
            'success' => $obj['success'] ?? null,
        ];
    }

    /**
     * Flatten a return flat query into the shared field map (string values).
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function fieldsFromReturn(array $query): array
    {
        return [
            'amount_cents' => $query['amount_cents'] ?? null,
            'created_at' => $query['created_at'] ?? null,
            'currency' => $query['currency'] ?? null,
            'error_occured' => $query['error_occured'] ?? null,
            'has_parent_transaction' => $query['has_parent_transaction'] ?? null,
            'id' => $query['id'] ?? null,
            'integration_id' => $query['integration_id'] ?? null,
            'is_3d_secure' => $query['is_3d_secure'] ?? null,
            'is_auth' => $query['is_auth'] ?? null,
            'is_capture' => $query['is_capture'] ?? null,
            'is_refunded' => $query['is_refunded'] ?? null,
            'is_standalone_payment' => $query['is_standalone_payment'] ?? null,
            'is_voided' => $query['is_voided'] ?? null,
            'order_id' => $query['order_id'] ?? $query['order'] ?? null,
            'merchant_order_id' => $query['merchant_order_id'] ?? null,
            'owner' => $query['owner'] ?? null,
            'pending' => $query['pending'] ?? null,
            'parent_transaction' => $query['parent_transaction'] ?? null,
            'refunded_amount_cents' => $query['refunded_amount_cents'] ?? null,
            'captured_amount' => $query['captured_amount'] ?? null,
            'success' => $query['success'] ?? null,
        ];
    }

    /**
     * [order id, merchant_order_id] — the seam WebhookController consults on a
     * primary-lookup miss to re-key the row order-id → txn-id. Empties dropped.
     *
     * @param  array<string, mixed>  $fields
     * @return list<string>
     */
    private function alternateReferences(array $fields): array
    {
        $alternates = [];

        foreach (['order_id', 'merchant_order_id'] as $key) {
            $value = $this->scalar($fields[$key] ?? null);
            if ($value !== '') {
                $alternates[] = $value;
            }
        }

        return $alternates;
    }

    /**
     * The EventDedup status component (DESIGN §5): the mapped status value,
     * EXTENDED for cumulative states so two distinct partial refunds / captures
     * never collide even if reference + created_at repeat. Both channels carry
     * the same cumulative value, so the return+webhook collapse is preserved.
     *
     * @param  array<string, mixed>  $fields
     */
    private function statusComponent(PaymentStatus $status, array $fields): string
    {
        if ($status === PaymentStatus::Refunded) {
            return 'refunded:'.$this->scalar($fields['refunded_amount_cents'] ?? null);
        }

        if ($status === PaymentStatus::Succeeded && $this->bool($fields['is_capture'] ?? null)) {
            return 'succeeded:cap:'.$this->scalar($fields['captured_amount'] ?? null);
        }

        return $status->value;
    }

    private function amountAuthorized(PaymentStatus $status, ?int $coveredMinor, string $currency): ?Money
    {
        if ($status !== PaymentStatus::RequiresCapture || $coveredMinor === null || $currency === '') {
            return null;
        }

        return Money::ofMinor($coveredMinor, $currency);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function amountCaptured(PaymentStatus $status, array $fields, ?int $coveredMinor, string $currency): ?Money
    {
        if ($status !== PaymentStatus::Succeeded || $currency === '') {
            return null;
        }

        // A capture confirmation carries the advisory captured_amount; prefer it
        // (bounds-checked) and fall back to the covered amount for a standalone
        // payment where captured_amount is absent.
        if ($this->bool($fields['is_capture'] ?? null)) {
            $advisory = $this->advisoryMinor($fields['captured_amount'] ?? null, $coveredMinor);
            $minor = $advisory ?? $coveredMinor;
        } else {
            $minor = $coveredMinor;
        }

        return $minor === null ? null : Money::ofMinor($minor, $currency);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function amountRefunded(PaymentStatus $status, array $fields, ?int $coveredMinor, string $currency): ?Money
    {
        if ($status !== PaymentStatus::Refunded || $currency === '') {
            return null;
        }

        $minor = $this->advisoryMinor($fields['refunded_amount_cents'] ?? null, $coveredMinor);

        return $minor === null ? null : Money::ofMinor($minor, $currency);
    }

    /**
     * Bounds-check an uncovered advisory minor amount against the covered amount:
     * an integer in [0, coveredMinor] survives; anything else (non-numeric,
     * negative, or exceeding the covered amount) is dropped to null.
     */
    private function advisoryMinor(mixed $value, ?int $coveredMinor): ?int
    {
        $minor = $this->intOrNull($value);
        if ($minor === null || $minor < 0) {
            return null;
        }

        if ($coveredMinor !== null && $minor > $coveredMinor) {
            return null;
        }

        return $minor;
    }

    private function receivedHmac(mixed $value): string
    {
        $hmac = $this->scalar($value);
        if ($hmac === '') {
            throw WebhookSignatureException::for('paymob', 'missing_hmac');
        }

        return $hmac;
    }

    private function occurredAt(string $createdAt): \DateTimeInterface
    {
        if ($createdAt === '') {
            return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        }

        try {
            // Paymob's created_at has no timezone ("2024-06-13T11:33:44.592345");
            // pin UTC so both channels format an identical EventDedup key.
            return new \DateTimeImmutable($createdAt, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        }
    }

    private function bool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            return $value === 'true' || $value === '1';
        }

        return $value === 1;
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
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
