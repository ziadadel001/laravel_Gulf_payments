<?php

declare(strict_types=1);

namespace Gulf\Payments;

use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\RefundReason;

/**
 * The fluent create-a-refund surface behind Payments::refunds()->of($uuid).
 *
 *   Payments::refunds()->of($uuid)
 *       ->amount(Money::of('5.00', 'USD'))          // or ->fullAmount()
 *       ->reason(RefundReason::RequestedByCustomer)
 *       ->metadata(['ticket' => 42])
 *       ->execute();                                 // : PendingPayment
 *
 * A pure value collector: every verb mutates local state and returns $this; the
 * terminal ->execute() hands this builder to the RefundManager, which mints the
 * row-first uuid7 idempotency key, persists the payment_refunds row BEFORE the
 * gateway call, routes to Contracts\SupportsRefundManagement (or degrades to the
 * frozen refund() primitive), and moves the ledger through the transitioner.
 *
 * The Connect verbs (->refundApplicationFee(), ->reverseTransfer(),
 * ->onConnectedAccount()) are LIVE (v2.0.0 Wave 5): they select a row of the
 * refund-on-connect matrix (RefundManager::resolveRefundOnConnect) that derives the
 * exact Stripe params. ->refundApplicationFee() is TRI-STATE — unset lets the matrix
 * apply its default (true for direct/destination, false for separate), an explicit
 * value is respected. See docs/connect/refunds-on-connect.md for the full matrix.
 */
final class RefundBuilder
{
    private ?Money $amount = null;

    private ?RefundReason $reason = null;

    private ?string $chargeReference = null;

    /**
     * TRI-STATE (R-REFUND-SEMANTIC): null = UNSET (the refund-on-connect matrix
     * supplies its ratified default — true for direct/destination, false for
     * separate/platform); an EXPLICIT true/false set via refundApplicationFee() is
     * RESPECTED and never overridden by the matrix.
     */
    private ?bool $refundApplicationFee = null;

    private bool $reverseTransfer = false;

    private ?string $connectedAccountId = null;

    /** @var array<string, mixed> */
    private array $metadata = [];

    private ?string $idempotencyKey = null;

    public function __construct(
        private readonly RefundManager $manager,
        private readonly string $paymentUuid,
    ) {}

    /**
     * Refund a specific amount (partial). Mutually exclusive with fullAmount();
     * the last verb called wins.
     */
    public function amount(Money $amount): self
    {
        $this->amount = $amount;

        return $this;
    }

    /**
     * Refund the full remaining captured amount (the gateway computes it when
     * the request carries no amount — a null amount is the "full remaining" signal).
     */
    public function fullAmount(): self
    {
        $this->amount = null;

        return $this;
    }

    public function reason(RefundReason $reason): self
    {
        $this->reason = $reason;

        return $this;
    }

    /**
     * Refund a SPECIFIC charge (ch_) rather than the payment's default charge —
     * sets the charge reference on the request (the pi_ XOR charge invariant is
     * enforced by RefundRequest's constructor).
     */
    public function byCharge(string $chargeReference): self
    {
        $this->chargeReference = $chargeReference;

        return $this;
    }

    /**
     * Connect (LIVE — refund-on-connect matrix): also refund the platform
     * application fee (fr_) alongside this refund.
     *
     * TRI-STATE: leaving this UNSET lets the matrix apply its ratified DEFAULT —
     * TRUE for a DIRECT charge (->onConnectedAccount() / a persisted
     * connected_account_id) and for a DESTINATION charge (->reverseTransfer()), and
     * FALSE for a SEPARATE / plain platform charge. Calling this with an EXPLICIT
     * value is RESPECTED and never overridden — ->refundApplicationFee(false) on a
     * direct/destination refund KEEPS the platform fee (a legitimate policy for a
     * customer-fault refund; this is also Stripe's own API default). A no-op on a
     * plain platform charge that has no application fee.
     */
    public function refundApplicationFee(bool $refund = true): self
    {
        $this->refundApplicationFee = $refund;

        return $this;
    }

    /**
     * Connect (LIVE — refund-on-connect matrix): also reverse the destination
     * transfer (trr_) for a DESTINATION charge, clawing the transferred funds back
     * from the connected account. Setting this selects the DESTINATION row of the
     * matrix (reverse_transfer=true on the PLATFORM, NO Stripe-Account header) and,
     * by default, ALSO refunds the application fee (see refundApplicationFee()).
     * NEVER set for a direct charge (the funds are the seller's — there is no
     * platform transfer to reverse); use it ONLY when the pi_ is on the platform.
     */
    public function reverseTransfer(bool $reverse = true): self
    {
        $this->reverseTransfer = $reverse;

        return $this;
    }

    /**
     * Connect (LIVE — refund-on-connect matrix): create the refund UNDER a
     * connected account (the Stripe-Account header) for a DIRECT charge whose pi_
     * lives on that account. Selects the DIRECT row of the matrix
     * (stripe_account=acct_ + refund_application_fee default true, no
     * reverse_transfer). Use this when the persisted payments.connected_account_id
     * is absent or you are refunding a charge the package did not create the row
     * for; when the column IS set, the matrix resolves DIRECT automatically.
     */
    public function onConnectedAccount(string $accountReference): self
    {
        $this->connectedAccountId = $accountReference;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function metadata(array $metadata): self
    {
        $this->metadata = $metadata;

        return $this;
    }

    /**
     * Supply the idempotency key explicitly. A RETRY of the same intended refund
     * passes the SAME key here (the manager reuses the existing row and Stripe
     * dedupes); a genuinely new second refund omits it (a fresh uuid7 is minted →
     * a new row → never dedupes). This is what fixes the v1 same-amount-partial
     * limitation for the sub-manager path.
     */
    public function idempotencyKey(string $key): self
    {
        $this->idempotencyKey = $key;

        return $this;
    }

    /**
     * Terminal: execute the refund and return the resulting PendingPayment.
     */
    public function execute(): PendingPayment
    {
        return $this->manager->executeBuilder($this);
    }

    // --- Read accessors consumed by RefundManager ---------------------------

    public function paymentUuid(): string
    {
        return $this->paymentUuid;
    }

    /** null = full remaining amount (either fullAmount() or nothing set). */
    public function amountValue(): ?Money
    {
        return $this->amount;
    }

    public function reasonValue(): ?RefundReason
    {
        return $this->reason;
    }

    public function chargeReferenceValue(): ?string
    {
        return $this->chargeReference;
    }

    /** null = UNSET (matrix supplies the default); true/false = explicit override. */
    public function refundApplicationFeeValue(): ?bool
    {
        return $this->refundApplicationFee;
    }

    public function reverseTransferValue(): bool
    {
        return $this->reverseTransfer;
    }

    public function connectedAccountValue(): ?string
    {
        return $this->connectedAccountId;
    }

    /**
     * @return array<string, mixed>
     */
    public function metadataValue(): array
    {
        return $this->metadata;
    }

    public function idempotencyKeyValue(): ?string
    {
        return $this->idempotencyKey;
    }
}
