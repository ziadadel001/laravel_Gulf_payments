<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * The immutable input assembled by the manager/builder and handed to a flow's
 * initiate(). A flow reads from this and composes driver primitives; it never
 * mutates it.
 *
 * The SPEC §4.4 fields come first; the ADDENDUM adds optional nullable fields
 * at the END for the book_pay_later and deposit_balance flows. Those defaults
 * keep pay_now callers unaffected.
 */
final readonly class FlowContext
{
    /**
     * @param  array<string, mixed>  $params  Flow 'params' from config (capture mode, urls, sca, ...)
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>  $gatewayOptions  Bounded, documented-unportable escape hatch
     */
    public function __construct(
        public Money $amount,
        public string $idempotencyKey,
        public array $params = [],
        public ?Customer $customer = null,
        public ?string $paymentMethod = null,
        public ?string $returnUrl = null,
        public ?string $cancelUrl = null,
        public ?string $tenantId = null,
        public array $metadata = [],
        public array $gatewayOptions = [],
        // --- ADDENDUM additive fields (new flows) ---
        public ?\DateTimeInterface $expiresAt = null,
        public ?Money $balance = null,
        public ?\DateTimeInterface $balanceDueAt = null,
        public ?bool $offSession = null,
    ) {}
}
