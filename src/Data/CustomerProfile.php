<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * The INPUT DTO for creating / updating a gateway customer
 * (Contracts\ManagesCustomers::createCustomer / updateCustomer).
 *
 * Deliberately DISTINCT from the BYTE-FROZEN Data\Customer: a CustomerProfile
 * carries NO required reference because you cannot pre-know a "cus_..." id on
 * create — the gateway mints it. That is precisely why Data\Customer was not
 * widened. Every field is optional so a caller may create a bare customer and
 * enrich it later.
 *
 * $address is the billing address; $shippingAddress / $shippingName /
 * $shippingPhone form the Stripe shipping{name,phone,address} sub-object.
 * $preferredLocales maps to Stripe preferred_locales. $defaultPaymentMethod
 * (a "pm_..." id) is forwarded as invoice_settings.default_payment_method.
 * $address / $shippingAddress / $preferredLocales / $metadata are persisted in
 * the raw/metadata JSON (business-specifics-in-json rule), never as columns.
 *
 * @property array<int, string> $preferredLocales
 * @property array<string, mixed> $metadata
 */
final readonly class CustomerProfile
{
    /**
     * @param  array<int, string>  $preferredLocales
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public ?string $email = null,
        public ?string $name = null,
        public ?string $phone = null,
        public ?Address $address = null,
        public ?Address $shippingAddress = null,
        public ?string $shippingName = null,
        public ?string $shippingPhone = null,
        public array $preferredLocales = [],
        public ?string $defaultPaymentMethod = null,
        public array $metadata = [],
    ) {}
}
