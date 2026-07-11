<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts;

use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;

/**
 * The model-agnostic view of a persisted payment that the state machine and
 * flows read and mutate. The default Eloquent Payment model implements this,
 * but a stateless or custom persistence layer may provide its own.
 *
 * Amounts are exchanged as Data\Money (currency-safe); the currency is fixed
 * for the life of a record.
 */
interface PaymentRecord
{
    public function id(): int|string|null;

    public function uuid(): string;

    public function status(): PaymentStatus;

    public function setStatus(PaymentStatus $status): void;

    public function currency(): string;

    // --- Amount ledger (minor-unit totals as Money) ---

    public function amountAuthorized(): Money;

    public function setAmountAuthorized(Money $amount): void;

    public function amountCaptured(): Money;

    public function setAmountCaptured(Money $amount): void;

    public function amountRefunded(): Money;

    public function setAmountRefunded(Money $amount): void;

    // --- Identity / routing ---

    /** The effective (tenant-namespaced) idempotency key; null only when idempotency is disabled. */
    public function idempotencyKey(): ?string;

    public function gatewayReference(): ?string;

    public function setGatewayReference(?string $reference): void;

    public function flow(): string;

    public function gateway(): string;

    public function strategy(): string;

    public function tenantId(): ?string;

    /**
     * The Stripe Connect "acct_..." identity a DIRECT charge was created against
     * (the module-optional payments.connected_account_id column), or null. Null on
     * every no-connect and DESTINATION-charge row, and null whenever the
     * connected_accounts module column has not been published. Direct-charge
     * follow-ups (capture/void/refund/retrieve/reconcile) read it to replay the
     * Stripe-Account header on the platform api_key. (v2.0.0 Wave 4.)
     */
    public function connectedAccountId(): ?string;

    // --- Monotonic webhook guard ---

    public function lastEventAt(): ?\DateTimeInterface;

    public function setLastEventAt(?\DateTimeInterface $at): void;

    // --- Metadata + ADDENDUM flow fields ---

    /**
     * @return array<string, mixed>
     */
    public function metadata(): array;

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function setMetadata(array $metadata): void;

    public function expiresAt(): ?\DateTimeInterface;

    public function setExpiresAt(?\DateTimeInterface $at): void;

    public function balanceDue(): ?Money;

    public function setBalanceDue(?Money $amount): void;

    public function balanceDueAt(): ?\DateTimeInterface;

    public function setBalanceDueAt(?\DateTimeInterface $at): void;

    public function savedPaymentMethod(): ?string;

    public function setSavedPaymentMethod(?string $paymentMethod): void;

    /** The off-session customer reference the saved payment method belongs to. */
    public function customerReference(): ?string;

    public function setCustomerReference(?string $customerReference): void;

    /** Self-reference: a deposit_balance balance-charge row links to its deposit row. */
    public function parentId(): int|string|null;

    public function setParentId(int|string|null $parentId): void;
}
