<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tabby;

/**
 * Immutable, typed view over the config('payments.gateways.tabby') block
 * (design §7). Built via fromArray() so TabbyServiceProvider can bind it from
 * config() at RESOLVE time and a tenancy package can override credentials
 * per-request before the driver is built — mirroring MyFatoorahConfig /
 * PaymobConfig / StripeConfig.
 *
 * Credential + identity roles (design §1):
 *  - secretKey           — the ONE Bearer token on every call: `Authorization:
 *                          Bearer {secretKey}`. Single-scheme auth (like
 *                          MyFatoorah, unlike Paymob's two-scheme token dance).
 *                          Environment is the KEY PREFIX, not a flag: `sk_test_`
 *                          selects test, `sk_live_`/`sk_` selects live — on the
 *                          SAME host either way. There is deliberately NO
 *                          test_mode flag (the Paymob "test vs live is the KEYS"
 *                          ruling, verbatim).
 *  - merchantCode        — a SECOND identity dimension (no MyFatoorah/Paymob
 *                          analogue): sent as a body field on POST /api/v2/checkout
 *                          and as the `X-Merchant-Code` header on /api/v1/webhooks*
 *                          registration calls. Issued by a Tabby account manager;
 *                          NOT sent on retrieve/capture/refund/close.
 *  - webhookSecret       — the webhook verification is a STATIC shared-secret
 *                          header, NOT HMAC (design §5). YOU choose both the header
 *                          name (title) and the random value at registration; Tabby
 *                          echoes them verbatim on every delivery. This is the
 *                          header VALUE. An empty value fails CLOSED in the verifier.
 *  - webhookSecretHeader — the header TITLE (default 'X-Tabby-Webhook-Secret').
 *                          MUST equal what was registered with Tabby.
 *  - baseUrl             — region IS the base URL (Paymob/MyFatoorah ruling):
 *                          api.tabby.ai (UAE/Kuwait — the shipped default) vs
 *                          api.tabby.sa (KSA). Paths/payloads are identical across
 *                          both. Normalized without a trailing slash so callers
 *                          append "/api/v2/checkout" etc. consistently.
 *  - currencies          — a CONFIG-DRIVEN currency allow-list (design §6,
 *                          Refinement A — a genuinely NEW config axis with no
 *                          MyFatoorah/Paymob precedent). Tabby's documented enum is
 *                          exactly AED/SAR/KWD, but its market footprint (Egypt,
 *                          Bahrain) suggests drift, so the list is CONFIG DATA, not
 *                          code. Stored UPPERCASE (the currencyCode() casing) so the
 *                          gateway's fast-fail guard compares apples to apples.
 *  - timeout             — HTTP request timeout in seconds (default 30).
 *  - defaults            — the one-time `tabby.defaults` sub-block (design §7a):
 *                          buyer/order/history/shipping placeholders the package's
 *                          FlowContext does not carry. Kept as a RAW array — the
 *                          gateway's checkoutBody() reads individual keys
 *                          (buyer_email, buyer_phone, shipping{city,address,zip},
 *                          registered_since, loyalty_level, item_title,
 *                          item_category, lang) with its own fallbacks.
 */
final readonly class TabbyConfig
{
    /**
     * Region default — UAE / Kuwait (design §1, §7). KSA merchants set
     * https://api.tabby.sa. Each region is a wholly separate host, so there is no
     * region enum — just this raw string, exactly like Paymob's
     * region-is-the-base-URL ruling.
     */
    public const DEFAULT_BASE_URL = 'https://api.tabby.ai';

    /**
     * The default webhook header TITLE. Tabby lets the merchant choose any header
     * name at registration; this is the package's shipped default — it MUST match
     * what was registered with Tabby.
     */
    public const DEFAULT_WEBHOOK_SECRET_HEADER = 'X-Tabby-Webhook-Secret';

    /**
     * The documented Tabby Checkout API currency enum (OpenAPI `Currency`), used
     * as the shipped allow-list default when config omits `currencies`. Hardcode
     * NOTHING about EGP/BHD here — expansion is a config-default change only
     * (design §6, Open Decision 5).
     *
     * @var list<string>
     */
    public const DEFAULT_CURRENCIES = ['AED', 'SAR', 'KWD'];

    /**
     * @param  list<string>  $currencies  UPPERCASE ISO-4217 allow-list.
     * @param  array<string, mixed>  $defaults  The raw tabby.defaults sub-block.
     */
    public function __construct(
        public string $secretKey,
        public string $merchantCode,
        public string $webhookSecret,
        public string $webhookSecretHeader,
        public string $baseUrl,
        public array $currencies,
        public int $timeout,
        public array $defaults,
    ) {}

    /**
     * @param  array<string, mixed>  $config  The config('payments.gateways.tabby') block.
     */
    public static function fromArray(array $config): self
    {
        return new self(
            secretKey: (string) ($config['secret_key'] ?? ''),
            merchantCode: (string) ($config['merchant_code'] ?? ''),
            webhookSecret: (string) ($config['webhook_secret'] ?? ''),
            webhookSecretHeader: self::normalizeHeader($config['webhook_secret_header'] ?? null),
            baseUrl: self::normalizeBaseUrl($config['base_url'] ?? null),
            currencies: self::normalizeCurrencies($config['currencies'] ?? null),
            timeout: (int) ($config['timeout'] ?? 30),
            defaults: is_array($config['defaults'] ?? null) ? $config['defaults'] : [],
        );
    }

    /**
     * Whether the currency (any casing) is in the configured allow-list. The
     * gateway's fast-fail guard in createCheckoutSession() calls this BEFORE any
     * HTTP — a currency the merchant did not enable is a MISCONFIGURATION
     * (GatewayConfigurationException), not a customer decline (design §6).
     */
    public function allowsCurrency(string $currency): bool
    {
        return in_array(strtoupper($currency), $this->currencies, true);
    }

    private static function normalizeHeader(mixed $value): string
    {
        return is_string($value) && $value !== ''
            ? $value
            : self::DEFAULT_WEBHOOK_SECRET_HEADER;
    }

    private static function normalizeBaseUrl(mixed $value): string
    {
        $url = is_string($value) && $value !== '' ? $value : self::DEFAULT_BASE_URL;

        return rtrim($url, '/');
    }

    /**
     * Coerce the configured allow-list to a clean UPPERCASE list<string>, falling
     * back to the documented AED/SAR/KWD enum when absent, non-array, or empty.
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
