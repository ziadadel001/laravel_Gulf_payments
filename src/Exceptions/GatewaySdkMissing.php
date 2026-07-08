<?php

declare(strict_types=1);

namespace Gulf\Payments\Exceptions;

/**
 * Thrown at resolve time when a configured gateway's SDK is not installed. The
 * message carries the EXACT composer line to run — never a fatal
 * "class not found".
 */
final class GatewaySdkMissing extends PaymentException
{
    public static function for(string $gateway, string $package, string $version): self
    {
        return new self(
            trans('payments::payments.sdk_missing', [
                'gateway' => $gateway,
                'package' => $package,
                'command' => "composer require {$package}:{$version}",
            ]),
            [
                'gateway' => $gateway,
                'package' => $package,
                'version' => $version,
            ],
        );
    }
}
