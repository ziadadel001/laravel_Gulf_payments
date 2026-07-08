<?php

declare(strict_types=1);

namespace Gulf\Payments\Exceptions;

/**
 * Thrown for a misconfigured gateway: undefined gateway key, missing 'driver',
 * a driver class that does not implement GatewayDriver, or an unknown flow.
 */
final class GatewayConfigurationException extends PaymentException
{
    public static function undefinedGateway(string $gateway): self
    {
        return new self(
            trans('payments::payments.gateway_undefined', ['gateway' => $gateway]),
            ['gateway' => $gateway],
        );
    }

    public static function missingDriver(string $gateway): self
    {
        return new self(
            trans('payments::payments.gateway_missing_driver', ['gateway' => $gateway]),
            ['gateway' => $gateway],
        );
    }

    public static function undefinedFlow(string $flow): self
    {
        return new self(
            trans('payments::payments.flow_undefined', ['flow' => $flow]),
            ['flow' => $flow],
        );
    }
}
