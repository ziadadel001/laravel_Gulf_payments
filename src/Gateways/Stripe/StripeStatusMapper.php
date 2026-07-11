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
     * Map a Stripe SetupIntent.status to a PaymentStatus (v2.0.0 Wave 2 — the
     * save_card flow). A SetupIntent moves NO money, so there is no
     * requires_capture in its vocabulary; every other token mirrors the
     * PaymentIntent map so a save_card row traverses ONLY pre-existing state-
     * machine edges (Created -> RequiresAction/Processing/Failed -> Succeeded).
     *
     * @param  array<string, mixed>  $context
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromSetupIntentStatus(string $status, array $context = []): PaymentStatus
    {
        return match ($status) {
            'requires_payment_method', 'requires_confirmation' => PaymentStatus::Created,
            'requires_action' => PaymentStatus::RequiresAction,
            'processing' => PaymentStatus::Processing,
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
     *
     * WAVE 1 (v2.0.0, refunds): the refund LIFECYCLE events refund.created/updated/
     * failed are recognized here (nominal placeholder Processing, exactly like
     * payout.*) so the parser surfaces a NormalizedEvent instead of dropping them.
     * charge.refund.updated keeps its historical Refunded mapping but is likewise
     * NEVER applied to a payment now: WebhookController routes all four
     * (refund.created/updated/failed + charge.refund.updated) through the
     * isRefundLifecycleEvent side branch to RefundSync::syncLifecycle, so these
     * statuses are inert placeholders. Only charge.refunded still moves the ledger
     * UP through the transitioner (its absolute amount_refunded authority).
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
            'refund.created', 'refund.updated', 'refund.failed' => PaymentStatus::Processing,
            'charge.dispute.created', 'charge.dispute.updated', 'charge.dispute.closed' => PaymentStatus::Disputed,
            'payout.paid', 'payout.failed', 'payout.updated' => PaymentStatus::Processing,
            // WAVE 5 (Money movement): transfer.created/reversed/updated are a SIDE
            // BRANCH (payout-class precedent) — WebhookController routes them to
            // TransferSync and they NEVER reach the transitioner, so the nominal
            // Processing here is an inert placeholder purely to satisfy
            // NormalizedEvent's non-nullable $status (like payout.*).
            'transfer.created', 'transfer.reversed', 'transfer.updated' => PaymentStatus::Processing,
            // WAVE 2 (customers/save_card): setup_intent.* are MAINLINE — they run
            // through the transitioner exactly like payment_intent.* (the save_card
            // row is keyed on the seti_, so findByReference(seti_) matches).
            //
            // Fable finding 2: setup_intent.created is DELIBERATELY OMITTED (falls to
            // null => ingress 200-Ignored), mirroring payment_intent.created. Mapping
            // it to Processing would advance the save_card row Created -> Processing
            // BEFORE confirmation, making the later setup_intent.requires_action an
            // ILLEGAL processing -> requires_action transition (a 3DS row would report
            // Processing instead of RequiresAction). Only the genuine async-confirm
            // setup_intent.processing carries Processing.
            'setup_intent.succeeded' => PaymentStatus::Succeeded,
            'setup_intent.setup_failed' => PaymentStatus::Failed,
            'setup_intent.requires_action' => PaymentStatus::RequiresAction,
            'setup_intent.canceled' => PaymentStatus::Canceled,
            'setup_intent.processing' => PaymentStatus::Processing,
            // WAVE 2 (customers/vault): customer.* and payment_method.* are a SIDE
            // BRANCH (payout-class precedent) — WebhookController routes them to
            // CustomerSync/VaultSync and they NEVER reach the transitioner, so the
            // nominal Processing here is an inert placeholder purely to satisfy
            // NormalizedEvent's non-nullable $status (like payout.*).
            'customer.created', 'customer.updated', 'customer.deleted' => PaymentStatus::Processing,
            'payment_method.attached', 'payment_method.detached', 'payment_method.automatically_updated' => PaymentStatus::Processing,
            default => null,
        };
    }
}
