<?php

declare(strict_types=1);

namespace Gulf\Payments\Exceptions;

/**
 * A driver saw a native status it does not know how to map. The package fails
 * LOUD rather than defaulting to a guessed PaymentStatus — silently stranding a
 * payment in the wrong state is worse than a fast, visible failure.
 */
final class UnmappedGatewayStatus extends PaymentException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function for(string $gateway, string $nativeStatus, array $context = []): self
    {
        return new self(
            trans('payments::payments.unmapped_status', [
                'gateway' => $gateway,
                'status' => $nativeStatus,
            ]),
            $context + ['gateway' => $gateway, 'native_status' => $nativeStatus],
        );
    }
}
