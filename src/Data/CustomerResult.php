<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * The RETURN DTO of the customer surface (Contracts\ManagesCustomers customer
 * ops: create / retrieve / update / delete / setDefaultPaymentMethod, plus the
 * list/search element type).
 *
 * $reference is the gateway "cus_..." id. $deleted is the delete projection:
 * Stripe's delete returns {id, deleted:true}, so deleteCustomer() surfaces a
 * CustomerResult with $deleted=true and the other contact fields null. $raw is
 * the lossless gateway envelope the sync layer harvests for the JSON columns.
 *
 * @property array<string, mixed> $raw
 */
final readonly class CustomerResult
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $reference,
        public ?string $email = null,
        public ?string $name = null,
        public ?string $phone = null,
        public ?string $defaultPaymentMethod = null,
        public bool $deleted = false,
        public array $raw = [],
    ) {}
}
