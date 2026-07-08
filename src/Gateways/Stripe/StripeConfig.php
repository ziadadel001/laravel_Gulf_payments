<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Stripe;

/**
 * Immutable, typed view over the config('payments.gateways.stripe') block.
 *
 * Built via fromArray() so StripeServiceProvider can bind it from config() and
 * a tenancy package can override credentials per-request before resolution. The
 * apiVersion falls back to StripeGateway::API_VERSION when the config omits it,
 * so the driver never talks to Stripe on an unpinned account-default version.
 */
final readonly class StripeConfig
{
    public function __construct(
        public string $secret,
        public ?string $publishable,
        public ?string $webhookSecret,
        public string $apiVersion,
        public int $timeout,
        public int $webhookTolerance = 300,
    ) {}

    /**
     * @param  array<string, mixed>  $config  The config('payments.gateways.stripe') block.
     */
    public static function fromArray(array $config): self
    {
        $apiVersion = $config['api_version'] ?? null;

        return new self(
            secret: (string) ($config['secret'] ?? ''),
            publishable: self::nullableString($config['publishable'] ?? null),
            webhookSecret: self::nullableString($config['webhook_secret'] ?? null),
            apiVersion: is_string($apiVersion) && $apiVersion !== ''
                ? $apiVersion
                : StripeGateway::API_VERSION,
            timeout: (int) ($config['timeout'] ?? 30),
            webhookTolerance: (int) ($config['tolerance'] ?? 300),
        );
    }

    private static function nullableString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }
}
