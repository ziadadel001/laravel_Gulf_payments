<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Fawry;

/**
 * Immutable, typed view over the config('payments.gateways.fawry') block
 * (design §1, §8.1). Built via fromArray() so FawryServiceProvider can bind it from
 * config() at RESOLVE time and a tenancy package can override credentials per-request
 * before the driver is built — mirroring ApsConfig / TabbyConfig / TapConfig /
 * PayTabsConfig / MyFatoorahConfig / PaymobConfig / StripeConfig.
 *
 * ── Credential + identity roles (design §1) ───────────────────────────────────
 * THE SIGNATURE IS THE AUTH — Fawry has NO bearer token, NO OAuth, NO API-key header.
 * Every request carries a per-endpoint plain SHA-256 signature (§5); the two
 * credentials are:
 *  - merchantCode — the account id, sent IN THE CLEAR in every body (also spelled
 *                   `merchantAccount` on the cancel-unpaid endpoint). Not a secret.
 *  - secureKey    — the "merchant secure hash key": SERVER-SIDE ONLY, NEVER sent over
 *                   the wire. It is SUFFIXED into every request/webhook signature
 *                   pre-image (FawrySignature) — the sole integrity secret. An empty
 *                   secureKey fails every primitive CLOSED (FawrySignature::sign throws;
 *                   the webhook parser fails closed) — a plain SHA over a known-empty
 *                   suffix is attacker-computable.
 *
 * ── Base URL — CONFIG-DRIVEN host, STAGING default (money-safe, design §1) ─────
 * Unlike APS's fixed sandbox/prod split, Fawry's production host is only cross-checked
 * (the portal says "use the production endpoint" without printing it), so the shipped
 * DEFAULT is the STAGING host and going live REQUIRES an explicit FAWRY_BASE_URL — a
 * missing prod config can never charge production money. Normalized rtrim('/') (the
 * TabbyConfig::normalizeBaseUrl template); callers append the §1 path map.
 *
 * ── The rest ──────────────────────────────────────────────────────────────────
 *  - currencies — a CONFIG-DRIVEN currency allow-list (design §1, §6). Fawry is
 *                 Egypt-domestic, so the shipped default is EGP-only; the enabled set
 *                 is config DATA, never driver logic. Stored UPPERCASE. The gateway's
 *                 fast-fail guard rejects a non-enabled currency as a MISCONFIGURATION
 *                 before any build/HTTP.
 *  - timeout    — HTTP request timeout in seconds (default 30).
 *  - defaults   — the one-time `fawry.defaults` sub-block (design §7 Tier 2):
 *                 payment_method / customer_mobile / customer_email / customer_name /
 *                 language / description / payment_expiry_hours / checkout_init_path /
 *                 order_webhook_url. Kept as a RAW array — the gateway's body builders
 *                 read individual keys with their own fallbacks.
 *
 * Unlike ApsConfig (which validates sha_type at resolve time), Fawry has no equivalent
 * validated enum — the config stays as simple as TabbyConfig.
 */
final readonly class FawryConfig
{
    /**
     * The Fawry STAGING host — the money-safe DEFAULT (design §1). Staging credentials
     * only work against this host.
     */
    public const STAGING_BASE_URL = 'https://atfawry.fawrystaging.com';

    /**
     * The Fawry PRODUCTION host — cross-checked, NOT the default. Going live requires an
     * explicit FAWRY_BASE_URL (confirm against the onboarding pack — design §1, Open
     * Decision 4).
     */
    public const PRODUCTION_BASE_URL = 'https://www.atfawry.com';

    /**
     * The shipped currency allow-list default (design §1). Fawry is Egypt-domestic;
     * expansion is a config-default change only — hardcode NOTHING currency-specific in
     * the driver.
     *
     * @var list<string>
     */
    public const DEFAULT_CURRENCIES = ['EGP'];

    /**
     * @param  list<string>  $currencies  UPPERCASE ISO-4217 allow-list.
     * @param  array<string, mixed>  $defaults  The raw fawry.defaults sub-block.
     */
    public function __construct(
        public string $merchantCode,
        public string $secureKey,
        public string $baseUrl,
        public array $currencies,
        public int $timeout,
        public array $defaults,
    ) {}

    /**
     * @param  array<string, mixed>  $config  The config('payments.gateways.fawry') block.
     */
    public static function fromArray(array $config): self
    {
        return new self(
            merchantCode: (string) ($config['merchant_code'] ?? ''),
            secureKey: (string) ($config['secure_key'] ?? ''),
            baseUrl: self::normalizeBaseUrl($config['base_url'] ?? null),
            currencies: self::normalizeCurrencies($config['currencies'] ?? null),
            timeout: (int) ($config['timeout'] ?? 30),
            defaults: is_array($config['defaults'] ?? null) ? $config['defaults'] : [],
        );
    }

    /**
     * Whether the currency (any casing) is in the configured allow-list. The gateway's
     * fast-fail guard in createCheckoutSession()/authorize() calls this BEFORE any HTTP
     * — a currency the merchant did not enable is a MISCONFIGURATION
     * (GatewayConfigurationException), not a customer decline (design §1).
     */
    public function allowsCurrency(string $currency): bool
    {
        return in_array(strtoupper($currency), $this->currencies, true);
    }

    /**
     * Use an explicit base URL verbatim (rtrim a trailing slash) when a non-blank string
     * is given; otherwise fall back to the STAGING host — the money-safe default (design
     * §1). The TabbyConfig::normalizeBaseUrl template.
     */
    private static function normalizeBaseUrl(mixed $value): string
    {
        $url = is_string($value) && trim($value) !== '' ? trim($value) : self::STAGING_BASE_URL;

        return rtrim($url, '/');
    }

    /**
     * Coerce the configured allow-list to a clean UPPERCASE list<string>, falling back
     * to the shipped EGP-only default when absent, non-array, or empty.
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
