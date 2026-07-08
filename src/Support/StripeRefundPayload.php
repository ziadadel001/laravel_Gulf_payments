<?php

declare(strict_types=1);

namespace Gulf\Payments\Support;

/**
 * Stateless helpers for pulling refund identity/amount data out of a raw
 * Stripe `charge.refunded` / `charge.refund.updated` payload (the
 * `data.object` of the webhook event, or the retained
 * `payment_webhook_events.payload`).
 *
 * Stripe's own event shape is inconsistent between the two event types:
 *  - `charge.refund.updated` carries a bare Refund object as `data.object`
 *    (object === 'refund'), with its own "re_..." id directly on it.
 *  - `charge.refunded` carries the Charge object as `data.object`, which in
 *    turn lists EVERY refund attached to it under `refunds.data[]`.
 *
 * Both write sites that need this (the webhook ingress and
 * `payments:backfill-refunds`) parse the SAME two shapes identically via
 * entries(), so a Wave-2 refund row is upserted the same way regardless of
 * which event delivered it.
 */
final class StripeRefundPayload
{
    /**
     * Every refund entry findable in a charge.refunded / charge.refund.updated
     * `data.object` payload.
     *
     * @param  array<string, mixed>  $object
     * @return list<array{reference: string, amount: int, currency: string, status: ?string, reason: ?string}>
     */
    public static function entries(array $object): array
    {
        $type = $object['object'] ?? null;

        if ($type === 'refund') {
            $entry = self::entryFrom($object);

            return $entry === null ? [] : [$entry];
        }

        $refunds = $object['refunds']['data'] ?? null;

        if (! is_array($refunds)) {
            return [];
        }

        $entries = [];

        foreach ($refunds as $refund) {
            if (! is_array($refund)) {
                continue;
            }

            $entry = self::entryFrom($refund);

            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * Normalize an expandable `payment_intent` field (string id or nested
     * object) to its "pi_..." id, mirroring StripeWebhookParser's own rule —
     * used by the backfill command, which reads the retained payload directly
     * rather than via the parser.
     *
     * @param  array<string, mixed>  $object
     */
    public static function paymentIntentReference(array $object): ?string
    {
        $paymentIntent = $object['payment_intent'] ?? null;

        if (is_string($paymentIntent) && $paymentIntent !== '') {
            return $paymentIntent;
        }

        if (is_array($paymentIntent) && isset($paymentIntent['id']) && is_string($paymentIntent['id'])) {
            return $paymentIntent['id'];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $refund
     * @return array{reference: string, amount: int, currency: string, status: ?string, reason: ?string}|null
     */
    private static function entryFrom(array $refund): ?array
    {
        $id = $refund['id'] ?? null;
        $amount = $refund['amount'] ?? null;
        $currency = $refund['currency'] ?? null;

        if (! is_string($id) || $id === '' || ! is_numeric($amount) || ! is_string($currency)) {
            return null;
        }

        return [
            'reference' => $id,
            'amount' => (int) $amount,
            'currency' => strtoupper($currency),
            'status' => is_string($refund['status'] ?? null) ? $refund['status'] : null,
            'reason' => is_string($refund['reason'] ?? null) ? $refund['reason'] : null,
        ];
    }
}
