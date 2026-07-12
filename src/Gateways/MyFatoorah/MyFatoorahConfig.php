<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\MyFatoorah;

/**
 * Immutable, typed view over the config('payments.gateways.myfatoorah') block
 * (design §7). Built via fromArray() so MyFatoorahServiceProvider can bind it
 * from config() at RESOLVE time and a tenancy package can override credentials
 * per-request before the driver is built — mirroring PaymobConfig / StripeConfig.
 *
 * Credential roles (design §1):
 *  - apiToken      — the ONE Bearer token on every call: `Authorization: Bearer
 *                    {apiToken}`. Single-scheme auth (unlike Paymob's two schemes).
 *                    Tokens are COUNTRY-SCOPED — one per enabled country per
 *                    merchant — so a multi-country merchant runs one configured
 *                    gateway block per country (the config schema needs no new
 *                    axis, exactly like Paymob's region-is-the-base-URL ruling).
 *  - webhookSecret — portal Webhook Settings (V2) secret; the single source of
 *                    truth for MyFatoorah-Signature verification. Mandatory for
 *                    V2; never transmitted (local HMAC-SHA256 recompute only).
 *  - baseUrl       — base URL IS a config axis, one raw string. Sandbox is a
 *                    DIFFERENT HOST (apitest) so test vs live is the token AND the
 *                    URL together — there is deliberately NO test_mode flag. The
 *                    shipped default is the SANDBOX host; a merchant must
 *                    consciously set a live per-country host:
 *                      KWT/BHR/JOR/OMN  https://api.myfatoorah.com
 *                      UAE              https://api-ae.myfatoorah.com
 *                      KSA              https://api-sa.myfatoorah.com
 *                      QAT              https://api-qa.myfatoorah.com
 *                      EGY              https://api-eg.myfatoorah.com
 *                    Endpoint paths (/v2/SendPayment etc.) are host-invariant.
 *                    Normalized without a trailing slash so callers append
 *                    "/v2/SendPayment" etc. consistently.
 *  - timeout       — HTTP request timeout in seconds (default 30).
 */
final readonly class MyFatoorahConfig
{
    /**
     * The SANDBOX host (apitest), shared across all countries — the shipped
     * default (design §1, §7). A merchant must consciously set a live
     * per-country host; the six live hosts are documented in the config block
     * and the installer notes, so there is no country enum — just this raw
     * string, exactly like Paymob's region-is-the-base-URL ruling.
     */
    public const DEFAULT_BASE_URL = 'https://apitest.myfatoorah.com';

    public function __construct(
        public string $apiToken,
        public string $webhookSecret,
        public string $baseUrl,
        public int $timeout,
    ) {}

    /**
     * @param  array<string, mixed>  $config  The config('payments.gateways.myfatoorah') block.
     */
    public static function fromArray(array $config): self
    {
        return new self(
            apiToken: (string) ($config['api_token'] ?? ''),
            webhookSecret: (string) ($config['webhook_secret'] ?? ''),
            baseUrl: self::normalizeBaseUrl($config['base_url'] ?? null),
            timeout: (int) ($config['timeout'] ?? 30),
        );
    }

    private static function normalizeBaseUrl(mixed $value): string
    {
        $url = is_string($value) && $value !== '' ? $value : self::DEFAULT_BASE_URL;

        return rtrim($url, '/');
    }
}
