<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\PayPal;

use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;

/**
 * Maps a PayPal ORDER OBJECT onto the package's canonical PaymentStatus (design §7).
 * Unlike the other nine drivers, the state key is COMPOSITE: `order.status` alone is
 * insufficient (an AUTHORIZE-intent order reads COMPLETED when merely AUTHORIZED), so
 * fromOrder() reads `intent`, `status`, and the nested
 * purchase_units[0].payments.captures[]/authorizations[]/refunds[] states together. Like
 * ApsStatusMapper / FawryStatusMapper / TapStatusMapper it fails LOUD
 * (UnmappedGatewayStatus) on any unrecognized value on ANY axis, routing the row to the
 * reconcile sweep rather than guessing a terminal state.
 *
 * ── The composite table (design §7) ───────────────────────────────────────────
 *   CREATED / SAVED / PAYER_ACTION_REQUIRED           → null (webhook/return null-ignore;
 *                                                        `Created` at initiation only)
 *   order VOIDED                                       → Canceled
 *   APPROVED, no capture/auth landed                   → Processing (hosted step done,
 *                                                        server step pending; funds NOT held)
 *   a capture PENDING (eCheck)                         → Processing
 *   AUTHORIZE: auth CREATED/PENDING/PARTIALLY_CAPTURED → RequiresCapture (hold active)
 *   AUTHORIZE: auth VOIDED / EXPIRED (29d)             → Canceled (§0.9 — a released hold;
 *                                                        requires_capture→expired is illegal)
 *   AUTHORIZE: auth DENIED                             → Failed
 *   capture(s) COMPLETED covering                      → Succeeded
 *   capture PARTIALLY_REFUNDED                         → PartiallyRefunded
 *   capture(s) REFUNDED (fully)                        → Refunded
 *   capture DECLINED / FAILED                          → Failed
 *
 * ── Precedence (design §7) ────────────────────────────────────────────────────
 * The AUTHORIZE authorization hold is the authoritative signal UNTIL the order is fully
 * captured; a PARTIALLY_CAPTURED auth stays RequiresCapture (the cumulative overlay climbs)
 * even though a COMPLETED capture exists. Once the auth is CAPTURED, the capture-derived
 * status takes over (Succeeded → refunds). For CAPTURE-intent orders the captures are the
 * primary signal from the start.
 *
 * The cumulative helpers (cumulativeCapturedMinor / cumulativeRefundedMinor) exist for the
 * parser/gateway's overlay bookkeeping; fromOrder() remains the authoritative status owner.
 */
final class PayPalStatusMapper
{
    /** Order-level statuses that carry no post-initiation information (null-ignore). */
    private const NULL_IGNORE_STATUSES = ['CREATED', 'SAVED', 'PAYER_ACTION_REQUIRED'];

    /** Every documented Orders v2 status; an unknown one is LOUD. */
    private const KNOWN_ORDER_STATUSES = ['CREATED', 'SAVED', 'PAYER_ACTION_REQUIRED', 'APPROVED', 'COMPLETED', 'VOIDED'];

    /** Every documented order intent; an unknown non-empty one is LOUD. */
    private const KNOWN_INTENTS = ['CAPTURE', 'AUTHORIZE'];

    /** Every documented capture status; an unknown one is LOUD. */
    private const KNOWN_CAPTURE_STATUSES = ['COMPLETED', 'PENDING', 'DECLINED', 'FAILED', 'REFUNDED', 'PARTIALLY_REFUNDED'];

    /** Every documented authorization status; an unknown one is LOUD. */
    private const KNOWN_AUTH_STATUSES = ['CREATED', 'PENDING', 'CAPTURED', 'PARTIALLY_CAPTURED', 'VOIDED', 'DENIED', 'EXPIRED'];

    /**
     * Map a PayPal order object to a PaymentStatus, or null for the initiation states the
     * webhook/return channels 200-ignore (design §7). The single normalize owner
     * (PayPalWebhookParser) calls this on BOTH channels and the retrieve() projection.
     *
     * @param  array<string, mixed>  $order  A PayPal Orders v2 order object.
     * @param  array<string, mixed>  $ctx  Extra context for a loud failure.
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromOrder(array $order, array $ctx = []): ?PaymentStatus
    {
        $orderStatus = $this->normalize($order['status'] ?? '');
        $intent = $this->normalize($order['intent'] ?? '');

        $this->assertKnownOrderStatus($orderStatus, $ctx);
        $this->assertKnownIntent($intent, $ctx);

        // The initiation states carry no post-initiation information on the webhook/return
        // channels — the Tabby created→null precedent.
        if (in_array($orderStatus, self::NULL_IGNORE_STATUSES, true)) {
            return null;
        }

        // A voided order (no capture) is a released/cancelled order.
        if ($orderStatus === 'VOIDED') {
            return PaymentStatus::Canceled;
        }

        $captures = $this->captures($order);
        $authorizations = $this->authorizations($order);

        // AUTHORIZE flow: the authorization hold is the authoritative signal UNTIL the
        // order is fully captured (then the capture-derived status takes over).
        if ($intent === 'AUTHORIZE') {
            $mapped = match ($this->dominantAuthStatus($authorizations, $ctx)) {
                'VOIDED', 'EXPIRED' => PaymentStatus::Canceled, // §0.9: an expired hold ≡ released
                'DENIED' => PaymentStatus::Failed,
                'CREATED', 'PENDING', 'PARTIALLY_CAPTURED' => PaymentStatus::RequiresCapture,
                default => null, // CAPTURED / NONE → defer to the capture-derived status
            };

            if ($mapped !== null) {
                return $mapped;
            }
        }

        // Capture-derived status (CAPTURE intent, or an AUTHORIZE order fully captured).
        $fromCaptures = $this->statusFromCaptures($captures, $ctx);
        if ($fromCaptures !== null) {
            return $fromCaptures;
        }

        // Approved, but no server-side capture/authorization has landed yet.
        if ($orderStatus === 'APPROVED') {
            return PaymentStatus::Processing;
        }

        throw UnmappedGatewayStatus::for(
            'paypal',
            'order_status='.($orderStatus !== '' ? $orderStatus : '(none)').' intent='.($intent !== '' ? $intent : '(none)'),
            $ctx,
        );
    }

    /**
     * The CUMULATIVE captured minor units over the order's captures (design §4.2): Σ of the
     * captures in {COMPLETED, REFUNDED, PARTIALLY_REFUNDED} — the ever-captured total (a
     * capture's `amount` stays the original captured amount even after a refund). The
     * transitioner OVERLAYS amountCaptured, so the driver returns this cumulative sum.
     *
     * @param  array<string, mixed>  $order
     */
    public function cumulativeCapturedMinor(array $order): int
    {
        $sum = 0;
        foreach ($this->captures($order) as $capture) {
            if (! is_array($capture)) {
                continue;
            }
            $status = $this->normalize($capture['status'] ?? '');
            if (in_array($status, ['COMPLETED', 'REFUNDED', 'PARTIALLY_REFUNDED'], true)) {
                $sum += $this->amountMinor($capture['amount'] ?? null);
            }
        }

        return $sum;
    }

    /**
     * The CUMULATIVE refunded minor units (design §4.2/§4.3): Σ of the COMPLETED refunds
     * when the order GET exposes purchase_units[].payments.refunds[], else NULL
     * (status-confirm only — the Tap F1 posture; never a per-refund increment under the
     * transitioner's ABSOLUTE overlay). A PENDING refund does not move the ledger.
     *
     * @param  array<string, mixed>  $order
     */
    public function cumulativeRefundedMinor(array $order): ?int
    {
        $refunds = $this->refundsOrNull($order);
        if ($refunds === null) {
            return null;
        }

        $sum = 0;
        foreach ($refunds as $refund) {
            if (! is_array($refund)) {
                continue;
            }
            if ($this->normalize($refund['status'] ?? '') === 'COMPLETED') {
                $sum += $this->amountMinor($refund['amount'] ?? null);
            }
        }

        return $sum;
    }

    /**
     * The capture-derived status (design §7): refund states dominate a mere COMPLETED, a
     * COMPLETED capture is Succeeded, a lone DECLINED/FAILED is Failed, a lone PENDING
     * (eCheck) is Processing. null when there is no capture signal at all.
     *
     * @param  list<mixed>  $captures
     * @param  array<string, mixed>  $ctx
     *
     * @throws UnmappedGatewayStatus
     */
    private function statusFromCaptures(array $captures, array $ctx): ?PaymentStatus
    {
        $seen = [];
        foreach ($captures as $capture) {
            if (! is_array($capture)) {
                continue;
            }
            $status = $this->normalize($capture['status'] ?? '');
            if ($status === '') {
                continue;
            }
            if (! in_array($status, self::KNOWN_CAPTURE_STATUSES, true)) {
                throw UnmappedGatewayStatus::for('paypal', 'capture_status='.$status, $ctx);
            }
            $seen[$status] = true;
        }

        if ($seen === []) {
            return null;
        }

        if (isset($seen['PARTIALLY_REFUNDED'])) {
            return PaymentStatus::PartiallyRefunded;
        }
        if (isset($seen['REFUNDED'])) {
            // A lone REFUNDED capture is fully refunded; mixed with a still-whole COMPLETED
            // capture (multi-capture orders) is a partial refund at the order level.
            return isset($seen['COMPLETED']) ? PaymentStatus::PartiallyRefunded : PaymentStatus::Refunded;
        }
        if (isset($seen['COMPLETED'])) {
            return PaymentStatus::Succeeded;
        }
        if (isset($seen['DECLINED']) || isset($seen['FAILED'])) {
            return PaymentStatus::Failed;
        }
        if (isset($seen['PENDING'])) {
            return PaymentStatus::Processing;
        }

        return null;
    }

    /**
     * The dominant authorization status across the order's authorizations (design §7):
     * terminal states (VOIDED/EXPIRED/DENIED) dominate an active hold, an active hold
     * (PARTIALLY_CAPTURED/CREATED/PENDING) dominates a CAPTURED one. 'NONE' when there are
     * no authorizations.
     *
     * @param  list<mixed>  $authorizations
     * @param  array<string, mixed>  $ctx
     *
     * @throws UnmappedGatewayStatus
     */
    private function dominantAuthStatus(array $authorizations, array $ctx): string
    {
        $seen = [];
        foreach ($authorizations as $authorization) {
            if (! is_array($authorization)) {
                continue;
            }
            $status = $this->normalize($authorization['status'] ?? '');
            if ($status === '') {
                continue;
            }
            if (! in_array($status, self::KNOWN_AUTH_STATUSES, true)) {
                throw UnmappedGatewayStatus::for('paypal', 'authorization_status='.$status, $ctx);
            }
            $seen[$status] = true;
        }

        foreach (['VOIDED', 'EXPIRED', 'DENIED', 'PARTIALLY_CAPTURED', 'CREATED', 'PENDING', 'CAPTURED'] as $priority) {
            if (isset($seen[$priority])) {
                return $priority;
            }
        }

        return 'NONE';
    }

    /**
     * @param  array<string, mixed>  $ctx
     *
     * @throws UnmappedGatewayStatus
     */
    private function assertKnownOrderStatus(string $orderStatus, array $ctx): void
    {
        if ($orderStatus !== '' && ! in_array($orderStatus, self::KNOWN_ORDER_STATUSES, true)) {
            throw UnmappedGatewayStatus::for('paypal', 'order_status='.$orderStatus, $ctx);
        }
    }

    /**
     * @param  array<string, mixed>  $ctx
     *
     * @throws UnmappedGatewayStatus
     */
    private function assertKnownIntent(string $intent, array $ctx): void
    {
        if ($intent !== '' && ! in_array($intent, self::KNOWN_INTENTS, true)) {
            throw UnmappedGatewayStatus::for('paypal', 'intent='.$intent, $ctx);
        }
    }

    /**
     * The order's captures list (purchase_units[0].payments.captures[]), or [] when absent.
     *
     * @param  array<string, mixed>  $order
     * @return list<mixed>
     */
    private function captures(array $order): array
    {
        $captures = $this->payments($order)['captures'] ?? null;

        return is_array($captures) ? array_values($captures) : [];
    }

    /**
     * The order's authorizations list, or [] when absent.
     *
     * @param  array<string, mixed>  $order
     * @return list<mixed>
     */
    private function authorizations(array $order): array
    {
        $authorizations = $this->payments($order)['authorizations'] ?? null;

        return is_array($authorizations) ? array_values($authorizations) : [];
    }

    /**
     * The order's refunds list when the GET EXPOSES the refunds key, else NULL (the
     * "not exposed" signal §4.3 keys the amountRefunded=null fallback off).
     *
     * @param  array<string, mixed>  $order
     * @return list<mixed>|null
     */
    private function refundsOrNull(array $order): ?array
    {
        $payments = $this->payments($order);
        if (! array_key_exists('refunds', $payments)) {
            return null;
        }

        return is_array($payments['refunds']) ? array_values($payments['refunds']) : [];
    }

    /**
     * The first purchase unit's `payments` sub-object, or [] when absent.
     *
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private function payments(array $order): array
    {
        $units = $order['purchase_units'] ?? null;
        if (! is_array($units) || $units === []) {
            return [];
        }

        $first = $units[0] ?? null;
        if (! is_array($first)) {
            return [];
        }

        $payments = $first['payments'] ?? null;

        return is_array($payments) ? $payments : [];
    }

    /**
     * A PayPal amount object ({currency_code, value}) as integer minor units, via brick's
     * ISO-4217 precision (over-precision throws inside Money::of → 0 here, never a silent
     * mis-round). 0 for a missing/unshaped amount.
     */
    private function amountMinor(mixed $amount): int
    {
        if (! is_array($amount)) {
            return 0;
        }

        $value = $amount['value'] ?? null;
        $currency = $amount['currency_code'] ?? null;
        if (! is_scalar($value) || ! is_string($currency) || $currency === '') {
            return 0;
        }

        try {
            return Money::of((string) $value, $currency)->minorUnits();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * The UPPERCASE, trimmed string form of a native value — the single case-fold point.
     */
    private function normalize(mixed $value): string
    {
        return strtoupper(trim(is_scalar($value) ? (string) $value : ''));
    }
}
