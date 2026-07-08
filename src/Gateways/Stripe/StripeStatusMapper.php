<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Stripe;

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;

/**
 * Maps Stripe's native vocabulary onto the package's canonical PaymentStatus
 * (SPEC §6.2). Every mapping is an exhaustive `match`; an unknown native token
 * throws UnmappedGatewayStatus rather than defaulting — silently stranding a
 * payment in a guessed state is worse than a loud, visible failure.
 */
final class StripeStatusMapper
{
    /**
     * Map a Stripe PaymentIntent.status to a PaymentStatus.
     *
     * @param  array<string, mixed>  $context
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromPaymentIntentStatus(string $status, array $context = []): PaymentStatus
    {
        return match ($status) {
            'requires_payment_method', 'requires_confirmation' => PaymentStatus::Created,
            'requires_action' => PaymentStatus::RequiresAction,
            'processing' => PaymentStatus::Processing,
            'requires_capture' => PaymentStatus::RequiresCapture,
            'succeeded' => PaymentStatus::Succeeded,
            'canceled' => PaymentStatus::Canceled,
            default => throw UnmappedGatewayStatus::for('stripe', $status, $context),
        };
    }

    /**
     * Map a Stripe Checkout Session.status to a PaymentStatus. checkout.session
     * is deliberately non-terminal — the money-moved truth is the linked
     * payment_intent.succeeded, so 'complete' maps to Processing.
     *
     * @param  array<string, mixed>  $context
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromCheckoutSessionStatus(string $status, array $context = []): PaymentStatus
    {
        return match ($status) {
            'open' => PaymentStatus::Processing,
            'complete' => PaymentStatus::Processing,
            'expired' => PaymentStatus::Expired,
            default => throw UnmappedGatewayStatus::for('stripe', $status, $context),
        };
    }

    /**
     * Map a Stripe webhook event type to the resulting PaymentStatus. Returns
     * null for a well-formed but irrelevant event type (the parser then returns
     * null and the ingress 200-ignores it). Refund/dispute events are decided by
     * the amount ledger downstream, but carry a nominal status here.
     *
     * WAVE 2: `charge.dispute.updated`/`closed` and `payout.*` are recognized so
     * the parser surfaces a NormalizedEvent for them (rather than dropping them
     * as unrecognized) — WebhookController then routes them to DisputeSync /
     * PayoutSync INSTEAD of the transitioner, so the status below is a nominal
     * placeholder that is NEVER actually applied to a payment:
     *  - dispute.updated/closed reuse Disputed (harmless — payment status
     *    semantics are unchanged for these two; only dispute.created still
     *    flips a payment to Disputed, exactly as before this wave);
     *  - payout.* events have no payment to apply to at all, so Processing is
     *    used purely as an inert placeholder to satisfy NormalizedEvent's
     *    non-nullable $status.
     */
    public function fromEventType(string $eventType): ?PaymentStatus
    {
        return match ($eventType) {
            'payment_intent.succeeded' => PaymentStatus::Succeeded,
            'payment_intent.processing' => PaymentStatus::Processing,
            'payment_intent.payment_failed' => PaymentStatus::Failed,
            'payment_intent.requires_action' => PaymentStatus::RequiresAction,
            'payment_intent.amount_capturable_updated' => PaymentStatus::RequiresCapture,
            'payment_intent.canceled' => PaymentStatus::Canceled,
            'checkout.session.completed' => PaymentStatus::Processing,
            'checkout.session.expired' => PaymentStatus::Expired,
            'charge.refunded', 'charge.refund.updated' => PaymentStatus::Refunded,
            'charge.dispute.created', 'charge.dispute.updated', 'charge.dispute.closed' => PaymentStatus::Disputed,
            'payout.paid', 'payout.failed', 'payout.updated' => PaymentStatus::Processing,
            default => null,
        };
    }
}
