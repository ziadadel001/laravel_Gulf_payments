<?php

declare(strict_types=1);

namespace Gulf\Payments\Exceptions;

/**
 * The same idempotency key was reused with different request parameters (e.g. a
 * Stripe 409). The prior request's parameters are authoritative; the caller
 * must not silently proceed.
 */
final class IdempotencyConflictException extends PaymentException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function for(string $idempotencyKey, array $context = [], ?\Throwable $previous = null): self
    {
        return new self(
            trans('payments::payments.idempotency_conflict', ['key' => $idempotencyKey]),
            $context + ['idempotency_key' => $idempotencyKey],
            0,
            $previous,
        );
    }
}
