<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tamara;

/**
 * Immutable, typed view over the config('payments.gateways.tamara') block
 * (design §8.1). Built via fromArray() so TamaraServiceProvider can bind it from
 * config() at RESOLVE time and a tenancy package can override credentials
 * per-request before the driver is built — mirroring TabbyConfig /
 * MyFatoorahConfig / PaymobConfig / StripeConfig.
 *
 * Credential + identity roles (design §1):
 *  - apiToken           — the ONE Bearer token on every REST call: `Authorization:
 *                         Bearer {apiToken}`. Single-scheme auth (like MyFatoorah /
 *                         Tabby, unlike Paymob's two-scheme token dance).
 *  - notificationToken  — the HS256 shared secret Tamara signs every webhook's
 *                         `tamaraToken` JWT with (issued beside the API Token in the
 *                         Partners Portal). This is the VERIFICATION key; an empty
 *                         value fails CLOSED in TamaraJwtVerifier (design §5) — a
 *                         hash over the empty string is attacker-computable.
 *  - baseUrl            — ENVIRONMENT IS THE HOST (the MyFatoorah DEFAULT_BASE_URL
 *                         ruling): sandbox https://api-sandbox.tamara.co (the shipped
 *                         DEFAULT) vs production https://api.tamara.co. There is
 *                         deliberately NO test_mode flag — production is chosen
 *                         CONSCIOUSLY by setting TAMARA_BASE_URL to the prod host.
 *                         Normalized without a trailing slash so callers append
 *                         "/checkout", "/orders/{id}/authorise", etc. consistently.
 *  - currencies         — a CONFIG-DRIVEN currency allow-list (design §8.1). Tamara's
 *                         live GCC footprint is 5 markets — SAR/AED/BHD/KWD/OMR — but
 *                         the list is CONFIG DATA (not code) so market expansion is a
 *                         config-default change only. The gateway's fast-fail guard in
 *                         createCheckoutSession() rejects a currency the merchant did
 *                         not enable BEFORE any HTTP (a MISCONFIGURATION, not a
 *                         customer decline). Stored UPPERCASE (the currencyCode()
 *                         casing) so the guard compares apples to apples.
 *  - autoAuthorise      — THE AUTHORISE SEAM flag (design §3, §8.1), read per-gateway
 *                         by AuthorizeApprovedOrder::shouldQueue(). Defaults TRUE: an
 *                         order left un-authorised wedges at `approved` and EXPIRES at
 *                         72h, so a default-false driver would fail the package's
 *                         zero-code promise on the exact axis this driver exists to
 *                         solve. Default-true is safe in both Tamara modes (with
 *                         Tamara-side auto-authorisation the reactor either never fires
 *                         or 409s benignly). Set false ONLY for deliberate manual
 *                         review or merchant-side auto-authorisation.
 *  - timeout            — HTTP request timeout in seconds (default 30).
 *  - defaults           — the one-time `tamara.defaults` sub-block (design §8.1):
 *                         consumer/shipping/item/locale placeholders the package's
 *                         FlowContext does not carry (phone_number, consumer_email,
 *                         shipping_address{...}, item_name, item_type, description,
 *                         locale, shipping_company, refund_comment, notification_url,
 *                         country_code). Kept as a RAW array — the gateway's
 *                         checkoutBody()/captureBody()/refundBody() read individual
 *                         keys with their own fallbacks (country_code null =>
 *                         derived from currency via the SAR→SA … map, design §8.1).
 */
final readonly class TamaraConfig
{
    /**
     * Environment default — SANDBOX (design §1, §8.1). Production merchants set
     * TAMARA_BASE_URL=https://api.tamara.co CONSCIOUSLY. Each environment is a
     * wholly separate host, so there is no environment enum and no test_mode flag
     * — just this raw string, exactly like the MyFatoorah host-is-the-environment
     * ruling.
     */
    public const DEFAULT_BASE_URL = 'https://api-sandbox.tamara.co';

    /**
     * The production host. NOT the default — documented here so the installer and
     * docs reference one canonical constant; a merchant opts into live by pointing
     * TAMARA_BASE_URL at it.
     */
    public const PRODUCTION_BASE_URL = 'https://api.tamara.co';

    /**
     * Tamara's live GCC footprint — Saudi Arabia / UAE / Bahrain / Kuwait / Oman —
     * used as the shipped allow-list default when config omits `currencies`.
     * Hardcode NOTHING permanent here: expansion is a config-default change only
     * (design §8.1).
     *
     * @var list<string>
     */
    public const DEFAULT_CURRENCIES = ['SAR', 'AED', 'BHD', 'KWD', 'OMR'];

    /**
     * @param  list<string>  $currencies  UPPERCASE ISO-4217 allow-list.
     * @param  array<string, mixed>  $defaults  The raw tamara.defaults sub-block.
     */
    public function __construct(
        public string $apiToken,
        public string $notificationToken,
        public string $baseUrl,
        public array $currencies,
        public bool $autoAuthorise,
        public int $timeout,
        public array $defaults,
    ) {}

    /**
     * @param  array<string, mixed>  $config  The config('payments.gateways.tamara') block.
     */
    public static function fromArray(array $config): self
    {
        return new self(
            apiToken: (string) ($config['api_token'] ?? ''),
            notificationToken: (string) ($config['notification_token'] ?? ''),
            baseUrl: self::normalizeBaseUrl($config['base_url'] ?? null),
            currencies: self::normalizeCurrencies($config['currencies'] ?? null),
            autoAuthorise: self::normalizeBool($config['auto_authorise'] ?? null, true),
            timeout: (int) ($config['timeout'] ?? 30),
            defaults: is_array($config['defaults'] ?? null) ? $config['defaults'] : [],
        );
    }

    /**
     * Whether the currency (any casing) is in the configured allow-list. The
     * gateway's fast-fail guard in createCheckoutSession() calls this BEFORE any
     * HTTP — a currency the merchant did not enable is a MISCONFIGURATION
     * (GatewayConfigurationException), not a customer decline (design §8.1).
     */
    public function allowsCurrency(string $currency): bool
    {
        return in_array(strtoupper($currency), $this->currencies, true);
    }

    /**
     * Resolve the auto_authorise seam flag (default-ON) from a RAW env() return value
     * — the single source of truth shared by the shipped config/payments.php block AND
     * its regression tests (no drift). Laravel's env() ALREADY coerces the .env literals
     * "true"/"false" to a PHP bool, and (string) false === '' — indistinguishable from a
     * genuine blank — so this must NOT do its own `(string) env()` comparison. Instead it
     * defers to normalizeBool: a real bool passes through (an explicit `false` opts out);
     * null (absent) OR '' (blank installer key) → the TRUE default; any other string is
     * coerced so "0"/"no"/"off" opt out (design §8.1).
     */
    public static function resolveAutoAuthorise(mixed $envValue): bool
    {
        return self::normalizeBool($envValue, true);
    }

    private static function normalizeBaseUrl(mixed $value): string
    {
        $url = is_string($value) && $value !== '' ? $value : self::DEFAULT_BASE_URL;

        return rtrim($url, '/');
    }

    /**
     * Coerce the configured allow-list to a clean UPPERCASE list<string>, falling
     * back to the GCC default enum when absent, non-array, or empty.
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

    /**
     * Resolve a tri-state config flag to a strict bool. Absent (null / missing key)
     * OR a BLANK string yields $default; a real bool passes through; a string/int is
     * coerced via the package-wide FILTER_VALIDATE_BOOLEAN idiom so that
     * env('TAMARA_AUTO_AUTHORISE') values like "false"/"0"/"true"/"1" (or a raw string
     * left in the config array) are honored rather than silently truthy-cast. An
     * un-coercible value falls back to $default.
     *
     * The blank-string case is LOAD-BEARING: env() returns '' (not null) for a
     * present-but-empty key like the installer's `TAMARA_AUTO_AUTHORISE=`, and
     * filter_var('', FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === false (an
     * empty string is RECOGNISED as false, not a parse failure) — so a blank must be
     * caught here and mapped to $default, never to false.
     */
    private static function normalizeBool(mixed $value, bool $default): bool
    {
        if ($value === null || $value === '') {
            return $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }
}
