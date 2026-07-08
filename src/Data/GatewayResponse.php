<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

use Gulf\Payments\Enums\PaymentStatus;

/**
 * A thin, lossless envelope over a single gateway API response.
 *
 * It carries a NORMALIZED projection (getters below) PLUS the untouched raw
 * payload, so nothing a gateway returned is ever discarded. It deliberately
 * does NOT implement ArrayAccess — raw data is reached explicitly via raw()
 * (and must pass through Support\Redactor before it is ever logged).
 */
final readonly class GatewayResponse
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        private ?string $gatewayReference = null,
        private ?PaymentStatus $status = null,
        private ?Money $amountAuthorized = null,
        private ?Money $amountCaptured = null,
        private ?Money $amountRefunded = null,
        private ?RedirectAction $action = null,
        private array $raw = [],
    ) {}

    public function gatewayReference(): ?string
    {
        return $this->gatewayReference;
    }

    public function status(): ?PaymentStatus
    {
        return $this->status;
    }

    public function amountAuthorized(): ?Money
    {
        return $this->amountAuthorized;
    }

    public function amountCaptured(): ?Money
    {
        return $this->amountCaptured;
    }

    public function amountRefunded(): ?Money
    {
        return $this->amountRefunded;
    }

    public function action(): ?RedirectAction
    {
        return $this->action;
    }

    /**
     * The untouched provider payload. NEVER log this without redaction.
     *
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->raw;
    }

    /**
     * Convenience accessor for a single top-level raw key.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->raw[$key] ?? $default;
    }
}
