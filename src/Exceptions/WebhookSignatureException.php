<?php

declare(strict_types=1);

namespace Gulf\Payments\Exceptions;

/**
 * A webhook payload failed signature or timestamp-tolerance verification. This
 * is a security boundary — the ingress returns 400 and NEVER touches payment
 * state.
 */
final class WebhookSignatureException extends PaymentException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function for(string $gateway, string $reason = '', array $context = [], ?\Throwable $previous = null): self
    {
        return new self(
            trans('payments::payments.webhook_signature', [
                'gateway' => $gateway,
                'reason' => $reason,
            ]),
            $context + ['gateway' => $gateway],
            0,
            $previous,
        );
    }
}
