<?php

declare(strict_types=1);

namespace Gulf\Payments\Exceptions;

/**
 * The provider declined the charge — terminal for THIS attempt. It MUST NOT be
 * retried with the same idempotency key (contrast GatewayUnavailableException).
 * Carries the normalized decline code plus the provider's own code.
 */
final class PaymentDeclinedException extends PaymentException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message,
        public readonly ?string $declineCode = null,
        public readonly ?string $providerCode = null,
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $context, 0, $previous);
    }

    public function declineCode(): ?string
    {
        return $this->declineCode;
    }

    public function providerCode(): ?string
    {
        return $this->providerCode;
    }
}
