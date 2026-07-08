<?php

declare(strict_types=1);

namespace Gulf\Payments\Exceptions;

use Gulf\Payments\Enums\Capability;

/**
 * Thrown when a primitive is invoked on a gateway whose supports() returns
 * false for the matching capability.
 */
final class UnsupportedCapability extends PaymentException
{
    public static function for(string $gateway, Capability $capability): self
    {
        return new self(
            trans('payments::payments.unsupported_capability', [
                'gateway' => $gateway,
                'capability' => $capability->name,
            ]),
            [
                'gateway' => $gateway,
                'capability' => $capability->name,
            ],
        );
    }
}
