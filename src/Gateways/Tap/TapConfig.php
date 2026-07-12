<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tap;

/**
 * Immutable, typed view over the config('payments.gateways.tap') block
 * (design §8.1). Built via fromArray() so TapServiceProvider can bind it from
 * config() at RESOLVE time and a tenancy package can override credentials
 * per-request before the driver is built — mirroring TabbyConfig /
 * MyFatoorahConfig / PaymobConfig / StripeConfig.
 *
 * Credential + identity roles (design §1):
 *  - secretKey    — the ONE `sk_...` key. It plays TWO roles: the Bearer token on
 *                   every REST call (`Authorization: Bearer {secretKey}`,
 *                   single-scheme like Tabby/MyFatoorah, unlike Paymob's two-scheme
 *                   dance) AND the signing secret for the webhook `hashstring`
 *                   (design §5). There is deliberately NO separate webhook secret.
 *                   Environment is the KEY PREFIX, not a flag: `sk_test_` selects
 *                   sandbox, `sk_live_` selects production — on the SAME host either
 *                   way (the Paymob/Tabby "test vs live is the KEYS" ruling). An
 *                   empty secretKey fails the driver AND fails the webhook CLOSED.
 *  - baseUrl      — a SINGLE host for BOTH environments: https://api.tap.company
 *                   (Tap has no separate sandbox host — unlike Tabby, where region
 *                   IS the URL). Overridable only for a proxy/mock, never for region
 *                   selection. Normalized without a trailing slash so callers append
 *                   "/v2/charges" etc. consistently.
 *  - merchantId   — an OPTIONAL account identifier (`merchant.id` on charges /
 *                   authorize), needed only for marketplace/sub-merchant setups. Sent
 *                   only when non-empty. NOT a reference axis.
 *  - langCode     — the hosted-page language (`lang_code: en|ar`), config-defaulted
 *                   to 'en'. A header/body hint, not a credential.
 *  - currencies   — a CONFIG-DRIVEN currency allow-list (design §6): the Tabby
 *                   Refinement-A precedent. The gateway's fast-fail guard rejects a
 *                   non-enabled currency as a MISCONFIGURATION before any HTTP.
 *                   Method/currency locks (KNET↔KWD, mada↔SAR) are gated by this
 *                   list + the `src_all` default, never hardcoded in driver logic.
 *                   Stored UPPERCASE (the currencyCode() casing).
 *  - timeout      — HTTP request timeout in seconds (default 30).
 *  - defaults     — the one-time `tap.defaults` sub-block (design §7): the
 *                   customer phone / source / 3DS / description / lang / post_url /
 *                   auto-hold placeholders the package's FlowContext does not carry.
 *                   Kept as a RAW array — the gateway's chargeBody()/authorizeBody()
 *                   read individual keys with their own fallbacks.
 *
 * There is deliberately NO `webhookSecret` field: the `hashstring` is signed with
 * `secretKey` (design §1, §5).
 */
final readonly class TapConfig
{
    /**
     * The single Tap API host, used for BOTH sandbox (`sk_test_`) and live
     * (`sk_live_`) — Tap has no separate sandbox host (design §1). Overridable only
     * for a proxy/mock via `base_url`.
     */
    public const DEFAULT_BASE_URL = 'https://api.tap.company';

    /**
     * The default hosted-page language when `lang_code` is blank/absent.
     */
    public const DEFAULT_LANG_CODE = 'en';

    /**
     * The shipped currency allow-list default (Tap's GCC + common set, design §6).
     * Expansion is a config-default change only — hardcode NOTHING currency-specific
     * in the driver.
     *
     * @var list<string>
     */
    public const DEFAULT_CURRENCIES = ['KWD', 'SAR', 'AED', 'BHD', 'OMR', 'QAR', 'EGP', 'USD'];

    /**
     * @param  list<string>  $currencies  UPPERCASE ISO-4217 allow-list.
     * @param  array<string, mixed>  $defaults  The raw tap.defaults sub-block.
     */
    public function __construct(
        public string $secretKey,
        public string $baseUrl,
        public string $merchantId,
        public string $langCode,
        public array $currencies,
        public int $timeout,
        public array $defaults,
    ) {}

    /**
     * @param  array<string, mixed>  $config  The config('payments.gateways.tap') block.
     */
    public static function fromArray(array $config): self
    {
        return new self(
            secretKey: (string) ($config['secret_key'] ?? ''),
            baseUrl: self::normalizeBaseUrl($config['base_url'] ?? null),
            merchantId: (string) ($config['merchant_id'] ?? ''),
            langCode: self::normalizeLangCode($config['lang_code'] ?? null),
            currencies: self::normalizeCurrencies($config['currencies'] ?? null),
            timeout: (int) ($config['timeout'] ?? 30),
            defaults: is_array($config['defaults'] ?? null) ? $config['defaults'] : [],
        );
    }

    /**
     * Whether the currency (any casing) is in the configured allow-list. The
     * gateway's fast-fail guard in createCheckoutSession()/authorize() calls this
     * BEFORE any HTTP — a currency the merchant did not enable is a MISCONFIGURATION
     * (GatewayConfigurationException), not a customer decline (design §6).
     */
    public function allowsCurrency(string $currency): bool
    {
        return in_array(strtoupper($currency), $this->currencies, true);
    }

    private static function normalizeBaseUrl(mixed $value): string
    {
        $url = is_string($value) && $value !== '' ? $value : self::DEFAULT_BASE_URL;

        return rtrim($url, '/');
    }

    private static function normalizeLangCode(mixed $value): string
    {
        return is_string($value) && trim($value) !== ''
            ? strtolower(trim($value))
            : self::DEFAULT_LANG_CODE;
    }

    /**
     * Coerce the configured allow-list to a clean UPPERCASE list<string>, falling
     * back to the shipped GCC+majors set when absent, non-array, or empty.
     *
     * @return list<string>
     */
    private static function normalizeCurrencies(mixed $value): array
    {
        if (! is_array($value)) {
            return self::DEFAULT_CURRENCIES;
        }

        $currencies = [];
        foreach ($value as $currency) {
            if (is_string($currency) && trim($currency) !== '') {
                $currencies[] = strtoupper(trim($currency));
            }
        }

        return $currencies === []
            ? self::DEFAULT_CURRENCIES
            : array_values(array_unique($currencies));
    }
}
