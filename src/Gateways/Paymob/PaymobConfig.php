<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Paymob;

/**
 * Immutable, typed view over the config('payments.gateways.paymob') block
 * (design §6). Built via fromArray() so PaymobServiceProvider can bind it from
 * config() at RESOLVE time and a tenancy package can override credentials
 * per-request before the driver is built — mirroring StripeConfig.
 *
 * Credential roles (design §1):
 *  - secretKey     — sk_test_/sk_live_; the workhorse (intention + refund/void/
 *                    capture). `Authorization: Token {secretKey}`.
 *  - publicKey     — pk_; ONLY interpolated into the unifiedcheckout URL.
 *  - apiKey        — LEGACY; optional; ONLY mints the short-lived auth-token that
 *                    powers retrieve()/transaction-inquiry (PaymobAuthTokenProvider).
 *                    Null when unconfigured — retrieve() then throws a clear config
 *                    error while the rest of the driver keeps working.
 *  - hmacSecret    — local HMAC-SHA512 recompute only; never transmitted.
 *  - baseUrl       — region IS the base URL (accept.paymob.com EG | ksa.paymob.com
 *                    SA | uae.paymob.com AE | oman.paymob.com OM). Test vs live is
 *                    the KEYS, not the URL — so there is deliberately NO test_mode
 *                    flag (design §1, §8). Normalized without a trailing slash so
 *                    callers append "/v1/intention/" etc. consistently.
 *  - integrationIds — the card/wallet Integration IDs that seed the intention's
 *                    payment_methods; null entries are simply absent.
 */
final readonly class PaymobConfig
{
    /**
     * Region default (Egypt). The other ratified regions are documented in the
     * config block; each is a wholly separate merchant account, so there is no
     * region enum — just this raw string (design Open Decision 4).
     */
    public const DEFAULT_BASE_URL = 'https://accept.paymob.com';

    /**
     * @param  array{card: int|null, wallet: int|null}  $integrationIds
     */
    public function __construct(
        public string $secretKey,
        public ?string $publicKey,
        public ?string $apiKey,
        public string $hmacSecret,
        public string $baseUrl,
        public array $integrationIds,
        public int $timeout,
    ) {}

    /**
     * @param  array<string, mixed>  $config  The config('payments.gateways.paymob') block.
     */
    public static function fromArray(array $config): self
    {
        $rawIds = $config['integration_ids'] ?? [];
        if (! is_array($rawIds)) {
            $rawIds = [];
        }

        return new self(
            secretKey: (string) ($config['secret_key'] ?? ''),
            publicKey: self::nullableString($config['public_key'] ?? null),
            apiKey: self::nullableString($config['api_key'] ?? null),
            hmacSecret: (string) ($config['hmac_secret'] ?? ''),
            baseUrl: self::normalizeBaseUrl($config['base_url'] ?? null),
            integrationIds: [
                'card' => self::nullableInt($rawIds['card'] ?? null),
                'wallet' => self::nullableInt($rawIds['wallet'] ?? null),
            ],
            timeout: (int) ($config['timeout'] ?? 30),
        );
    }

    /**
     * The configured Integration IDs, non-null, card first then wallet — the
     * default `payment_methods` for a Create-Intention call (design §3). A
     * per-call `gatewayOptions['payment_methods']` override supersedes this.
     *
     * @return list<int>
     */
    public function enabledIntegrationIds(): array
    {
        $ids = [];
        foreach (['card', 'wallet'] as $method) {
            $id = $this->integrationIds[$method] ?? null;
            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private static function nullableString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }

    private static function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private static function normalizeBaseUrl(mixed $value): string
    {
        $url = is_string($value) && $value !== '' ? $value : self::DEFAULT_BASE_URL;

        return rtrim($url, '/');
    }
}
