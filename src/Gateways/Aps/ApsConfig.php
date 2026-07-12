<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Aps;

use Gulf\Payments\Exceptions\GatewayConfigurationException;

/**
 * Immutable, typed view over the config('payments.gateways.aps') block
 * (design §10.1). Built via fromArray() so ApsServiceProvider can bind it from
 * config() at RESOLVE time and a tenancy package can override credentials
 * per-request before the driver is built — mirroring PayTabsConfig / TapConfig /
 * TabbyConfig / MyFatoorahConfig / PaymobConfig / StripeConfig.
 *
 * ── Credential + identity roles (design §1) ───────────────────────────────────
 * APS has NO bearer token / NO auth header. Authentication is PER-MESSAGE: the
 * account credentials ride in every body/field-set and the `signature` proves
 * possession of the phrase. The credentials live under dashboard → Merchant
 * Management → Security Settings:
 *  - accessCode          — per-channel API access token (a BODY field on every
 *                          message, ≤20 alnum). Never a header.
 *  - merchantIdentifier  — the merchant account id (a BODY field, ≤20 alnum).
 *  - shaRequestPhrase    — signs everything the driver SENDS (the Redirection
 *                          field set + every maintenance body). NEVER interchangeable
 *                          with the response phrase — crossing them is the classic
 *                          APS bug and surfaces as message code 008 (design §5.4).
 *  - shaResponsePhrase   — verifies everything APS sends BACK (the return feedback
 *                          + the server notification).
 *  - shaType             — the hash function selected in Security Settings. Validated
 *                          ∈ {sha256 (default), sha512} at resolve time — an unknown
 *                          value is a MISCONFIGURATION (GatewayConfigurationException),
 *                          NOT a silent fallback (design §0.11, §11 sha-type). Plain
 *                          SHA, not HMAC — the worked example is a plain SHA-256 of the
 *                          wrapped string (ApsSignature §5).
 *
 * ── Two hosts, derived from test_mode (design §1) ─────────────────────────────
 * Unlike PayTabs' region hosts, a DEFAULT is SAFE here — APS's sandbox/prod split is
 * fixed and documented. Both full URLs are derived from `test_mode` (default true):
 *  - checkoutBaseUrl — the browser form-POST target (…/FortAPI/paymentPage). The
 *                      driver NEVER calls it; it is the `RedirectAction.url`.
 *  - apiBaseUrl      — the maintenance + CHECK_STATUS JSON-POST host
 *                      (…/FortAPI/paymentApi). The driver's http() attaches ONLY this
 *                      + the timeout — never an Authorization header (APS has none).
 * Explicit `checkout_base_url` / `api_base_url` overrides (null default) cover exotic
 * setups; when set they are used verbatim (rtrim('/')).
 *
 * ── The rest ──────────────────────────────────────────────────────────────────
 *  - language    — `en` | `ar`, required on essentially every message and part of the
 *                  signed set (default 'en'), Tier-3 overridable per charge.
 *  - currencies  — a CONFIG-DRIVEN currency allow-list (design §7): the PayTabs / Tap /
 *                  Tabby Refinement-A precedent. The gateway's fast-fail guard rejects a
 *                  non-enabled currency as a MISCONFIGURATION before any build/HTTP.
 *                  mada↔SAR etc. are acquirer-enforced and belong in config, NEVER in
 *                  driver logic. Stored UPPERCASE.
 *  - timeout     — HTTP request timeout in seconds (default 30).
 *  - defaults    — the one-time `aps.defaults` sub-block (design §9 Tier 2):
 *                  customer_email / order_description / return_url / payment_option.
 *                  Kept as a RAW array — the gateway's redirectFields() reads individual
 *                  keys with their own fallbacks.
 *
 * There are deliberately TWO distinct phrase fields (request vs response); they are
 * NEVER interchangeable (design §5.4).
 */
final readonly class ApsConfig
{
    /**
     * The fixed APS checkout (browser form-POST) hosts, selected by test_mode.
     * The FULL …/FortAPI/paymentPage URL — this becomes the RedirectAction.url.
     */
    public const SANDBOX_CHECKOUT_URL = 'https://sbcheckout.payfort.com/FortAPI/paymentPage';

    public const PRODUCTION_CHECKOUT_URL = 'https://checkout.payfort.com/FortAPI/paymentPage';

    /**
     * The fixed APS maintenance/CHECK_STATUS (JSON-POST) hosts, selected by test_mode.
     * The FULL …/FortAPI/paymentApi URL — this becomes the http() base URL.
     */
    public const SANDBOX_API_URL = 'https://sbpaymentservices.payfort.com/FortAPI/paymentApi';

    public const PRODUCTION_API_URL = 'https://paymentservices.payfort.com/FortAPI/paymentApi';

    /**
     * The shipped currency allow-list default (design §7) — deliberately modest; the
     * enabled set is a property of the merchant's APS account/channel. Expansion is a
     * config-default change only — hardcode NOTHING currency-specific in the driver.
     *
     * @var list<string>
     */
    public const DEFAULT_CURRENCIES = ['AED', 'SAR', 'EGP', 'USD'];

    /**
     * The SHA types this driver supports (design §0.11). Plain SHA only — the HMAC
     * flavor is deferred (Open Decision 4). An unknown value fails loud at resolve time.
     *
     * @var list<string>
     */
    public const SUPPORTED_SHA_TYPES = ['sha256', 'sha512'];

    /**
     * @param  list<string>  $currencies  UPPERCASE ISO-4217 allow-list.
     * @param  array<string, mixed>  $defaults  The raw aps.defaults sub-block.
     */
    public function __construct(
        public string $accessCode,
        public string $merchantIdentifier,
        public string $shaRequestPhrase,
        public string $shaResponsePhrase,
        public string $shaType,
        public bool $testMode,
        public string $checkoutBaseUrl,
        public string $apiBaseUrl,
        public string $language,
        public array $currencies,
        public int $timeout,
        public array $defaults,
    ) {}

    /**
     * @param  array<string, mixed>  $config  The config('payments.gateways.aps') block.
     *
     * @throws GatewayConfigurationException When sha_type is not a supported value.
     */
    public static function fromArray(array $config): self
    {
        $testMode = (bool) ($config['test_mode'] ?? true);

        return new self(
            accessCode: (string) ($config['access_code'] ?? ''),
            merchantIdentifier: (string) ($config['merchant_identifier'] ?? ''),
            shaRequestPhrase: (string) ($config['sha_request_phrase'] ?? ''),
            shaResponsePhrase: (string) ($config['sha_response_phrase'] ?? ''),
            shaType: self::normalizeShaType($config['sha_type'] ?? 'sha256'),
            testMode: $testMode,
            checkoutBaseUrl: self::resolveHost(
                $config['checkout_base_url'] ?? null,
                $testMode ? self::SANDBOX_CHECKOUT_URL : self::PRODUCTION_CHECKOUT_URL,
            ),
            apiBaseUrl: self::resolveHost(
                $config['api_base_url'] ?? null,
                $testMode ? self::SANDBOX_API_URL : self::PRODUCTION_API_URL,
            ),
            language: self::normalizeLanguage($config['language'] ?? null),
            currencies: self::normalizeCurrencies($config['currencies'] ?? null),
            timeout: (int) ($config['timeout'] ?? 30),
            defaults: is_array($config['defaults'] ?? null) ? $config['defaults'] : [],
        );
    }

    /**
     * Whether the currency (any casing) is in the configured allow-list. The gateway's
     * fast-fail guard in createCheckoutSession()/authorize() calls this BEFORE any build
     * — a currency the merchant did not enable is a MISCONFIGURATION
     * (GatewayConfigurationException), not a customer decline (design §7).
     */
    public function allowsCurrency(string $currency): bool
    {
        return in_array(strtoupper($currency), $this->currencies, true);
    }

    /**
     * Validate + lower-case the configured SHA type. Unlike the other config axes, an
     * unknown sha_type FAILS LOUD at resolve time (design §0.11): a plain SHA over the
     * wrong function silently rejects every real message, so it is a misconfiguration to
     * surface immediately, never a silent fallback.
     *
     * @throws GatewayConfigurationException
     */
    private static function normalizeShaType(mixed $value): string
    {
        $shaType = strtolower(trim(is_string($value) ? $value : ''));

        if ($shaType === '') {
            return 'sha256';
        }

        if (! in_array($shaType, self::SUPPORTED_SHA_TYPES, true)) {
            throw new GatewayConfigurationException(
                sprintf(
                    'Unsupported APS sha_type "%s". APS_SHA_TYPE must be one of: %s (it must match the '
                    .'dashboard Security Settings selection). The documented worked example is plain SHA — '
                    .'the HMAC flavor is not supported in this driver version.',
                    $shaType,
                    implode(', ', self::SUPPORTED_SHA_TYPES),
                ),
                ['gateway' => 'aps', 'sha_type' => $shaType],
            );
        }

        return $shaType;
    }

    /**
     * Normalize the interface language: `en` | `ar` (default 'en'), lower-cased. An
     * unrecognized value is left as given (lower-cased) rather than rejected — APS
     * validates it, and it is a signed field, not a routing decision.
     */
    private static function normalizeLanguage(mixed $value): string
    {
        $language = strtolower(trim(is_string($value) ? $value : ''));

        return $language === '' ? 'en' : $language;
    }

    /**
     * Use an explicit host override verbatim (rtrim a trailing slash) when a non-blank
     * string is given; otherwise fall back to the test_mode-derived default. APS's
     * sandbox/prod hosts are fixed, so — unlike PayTabs' region hosts — a default is safe.
     */
    private static function resolveHost(mixed $override, string $default): string
    {
        if (is_string($override) && trim($override) !== '') {
            return rtrim(trim($override), '/');
        }

        return $default;
    }

    /**
     * Coerce the configured allow-list to a clean UPPERCASE list<string>, falling back
     * to the shipped default set when absent, non-array, or empty.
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
