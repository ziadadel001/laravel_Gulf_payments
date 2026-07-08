<?php

declare(strict_types=1);

namespace Gulf\Payments\Exceptions;

/**
 * A transport-level failure (timeout, connection error, 5xx). RETRYABLE — the
 * caller SHOULD retry with the SAME idempotency key (this is the entire point
 * of idempotency). Contrast PaymentDeclinedException, which must not be retried.
 */
final class GatewayUnavailableException extends PaymentException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function for(string $gateway, string $reason, array $context = [], ?\Throwable $previous = null): self
    {
        return new self(
            trans('payments::payments.gateway_unavailable', [
                'gateway' => $gateway,
                'reason' => $reason,
            ]),
            $context + ['gateway' => $gateway],
            0,
            $previous,
        );
    }
}
