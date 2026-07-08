<?php

declare(strict_types=1);

namespace Gulf\Payments;

use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Data\FlowResult;
use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Enums\PaymentStatus;

/**
 * The immutable result of a builder ->execute(): a thin read model wrapping the
 * flow's FlowResult and the persisted PaymentRecord.
 *
 * Consumers branch on requiresAction() to hand a gateway-agnostic next-action
 * (3DS / hosted redirect) to the client, then rely on webhooks/polling for the
 * terminal state.
 */
final readonly class PendingPayment
{
    public function __construct(
        private FlowResult $result,
        private PaymentRecord $payment,
    ) {}

    /**
     * Does the customer need to complete a next action (redirect / SCA)?
     */
    public function requiresAction(): bool
    {
        return $this->result->requiresAction();
    }

    /**
     * The gateway-agnostic next-action VO, or null when none is required.
     */
    public function action(): ?RedirectAction
    {
        return $this->result->action;
    }

    /**
     * Convenience: the redirect URL of the next action, if any.
     */
    public function redirectUrl(): ?string
    {
        return $this->result->action?->url;
    }

    /**
     * Convenience: the client secret for a client-side SDK confirm, if any.
     */
    public function clientSecret(): ?string
    {
        return $this->result->action?->clientSecret;
    }

    /**
     * The current normalized status of the payment.
     */
    public function status(): PaymentStatus
    {
        return $this->payment->status();
    }

    /**
     * The gateway reference (e.g. Stripe "pi_..."), if assigned yet.
     */
    public function gatewayReference(): ?string
    {
        return $this->payment->gatewayReference();
    }

    /**
     * The persisted ledger record.
     */
    public function payment(): PaymentRecord
    {
        return $this->payment;
    }

    /**
     * The underlying flow result (advanced access).
     */
    public function result(): FlowResult
    {
        return $this->result;
    }
}
