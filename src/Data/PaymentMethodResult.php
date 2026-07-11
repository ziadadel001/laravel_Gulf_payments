<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * The RETURN DTO of the payment-method surface (Contracts\ManagesCustomers PM
 * ops: attach / detach / list / retrieve payment method).
 *
 * retrievePaymentMethod() is what CLOSES the v1 vault card-detail null
 * limitation (known-limitations.md caveat #2): the driver reads
 * obj->type + obj->card->{brand,last4,exp_month,exp_year,fingerprint} and
 * surfaces them here so VaultSync can populate the already-present-but-null
 * payment_methods columns.
 *
 * $reference is the gateway "pm_..." id. $type is the PM family ("card", ...).
 * $customerReference is the owning "cus_..." (null for a detached / unattached
 * PM). $isDefault mirrors the customer's invoice_settings.default_payment_method
 * — the only durable Stripe default. $raw is the lossless gateway envelope.
 *
 * @property array<string, mixed> $raw
 */
final readonly class PaymentMethodResult
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $reference,
        public string $type,
        public ?string $brand = null,
        public ?string $last4 = null,
        public ?int $expMonth = null,
        public ?int $expYear = null,
        public ?string $fingerprint = null,
        public ?string $customerReference = null,
        public bool $isDefault = false,
        public array $raw = [],
    ) {}
}
