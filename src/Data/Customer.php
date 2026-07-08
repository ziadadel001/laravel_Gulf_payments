<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * A gateway customer reference (e.g. a Stripe "cus_..." id), with optional
 * contact details a gateway may use for receipts / risk scoring.
 */
final readonly class Customer
{
    public function __construct(
        public string $reference,
        public ?string $email = null,
        public ?string $name = null,
    ) {}
}
