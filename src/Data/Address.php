<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * A postal address for a gateway customer (billing) or a shipping destination.
 *
 * All fields are nullable: a gateway accepts a partial address and the package
 * never asserts completeness. On the Stripe wire this maps 1:1 to the
 * address{line1,line2,city,state,postal_code,country} sub-object (and the
 * identically-shaped shipping.address). Because payment_customers carries NO
 * per-field address columns (business-specifics-in-json rule), an Address is
 * persisted inside the raw/metadata JSON, never as first-class columns.
 */
final readonly class Address
{
    public function __construct(
        public ?string $line1 = null,
        public ?string $line2 = null,
        public ?string $city = null,
        public ?string $state = null,
        public ?string $postalCode = null,
        public ?string $country = null,
    ) {}
}
