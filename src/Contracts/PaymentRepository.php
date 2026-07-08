<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts;

/**
 * The persistence seam for the owned 'payments' ledger. The default
 * EloquentPaymentRepository backs it; a stateless or bespoke store may swap in
 * via config('payments.persistence.repository'). All methods are
 * model-agnostic, dealing only in PaymentRecord.
 */
interface PaymentRepository
{
    /**
     * Locate a payment by its gateway reference (the primary lookup used by
     * the webhook ingress). Null if none matches.
     */
    public function findByReference(string $gatewayReference): ?PaymentRecord;

    /**
     * Locate a payment by its idempotency key within the (optional) tenant
     * scope. Null if none matches.
     */
    public function findByIdempotencyKey(string $idempotencyKey, ?string $tenantId = null): ?PaymentRecord;

    /**
     * Locate a payment by its public UUID. Null if none matches.
     */
    public function findByUuid(string $uuid): ?PaymentRecord;

    /**
     * Create and persist a new 'created' ledger row from the given attributes,
     * returning the fresh record.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): PaymentRecord;

    /**
     * Persist mutations made to an existing record.
     */
    public function save(PaymentRecord $record): PaymentRecord;
}
