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
 *
 * ADDENDUM (v2.0.0 Wave 4): a trailing-nullable ?ConnectContext $connect carries
 * the per-charge Connect input. Null → the byte-identical no-connect path; the
 * connect params are emitted ONLY inside the `$ctx->connect !== null` branch of
 * the FROZEN primitives. Trailing-additive, so every existing construction
 * (which omits the tail) still compiles and behaves identically.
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
        // --- v2.0.0 Wave 4 (connect charge models): trailing-nullable additive field ---
        public ?ConnectContext $connect = null,
    ) {}
}
