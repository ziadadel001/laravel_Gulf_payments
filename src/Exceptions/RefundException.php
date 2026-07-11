<?php

declare(strict_types=1);

namespace Gulf\Payments\Exceptions;

/**
 * A refund-management operation could not proceed — e.g. cancel() was called on
 * a refund that is not in the cancelable `requires_action` state, or a refund
 * op was requested for a payment/refund that cannot be resolved.
 *
 * Concrete PaymentException so callers keep their single catch (the base is
 * abstract); the message is actionable and the context bag carries the offending
 * reference. The manager throws this instead of forwarding a call the gateway
 * would reject anyway.
 */
final class RefundException extends PaymentException
{
    public static function notCancelable(string $refundReference, string $status): self
    {
        return new self(
            "Refund [{$refundReference}] is [{$status}]; only a requires_action refund can be canceled.",
            ['refund' => $refundReference, 'status' => $status],
        );
    }

    public static function paymentNotFound(string $uuid): self
    {
        return new self(
            "No payment found for uuid [{$uuid}] to refund.",
            ['uuid' => $uuid],
        );
    }

    public static function refundNotFound(string $refundReference): self
    {
        return new self(
            "No refund found for reference [{$refundReference}].",
            ['refund' => $refundReference],
        );
    }

    public static function noReference(string $uuid): self
    {
        return new self(
            "Payment [{$uuid}] has no gateway reference to refund against.",
            ['uuid' => $uuid],
        );
    }
}
