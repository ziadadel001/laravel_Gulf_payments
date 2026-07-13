<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\PayPal;

/**
 * Immutable, typed view over the config('payments.gateways.paypal') block
 * (design §9.2). Built via fromArray() so PayPalServiceProvider can bind it from
 * config() at RESOLVE time and a tenancy package can override credentials per-request
 * before the driver is built — mirroring ApsConfig / FawryConfig / TabbyConfig /
 * TapConfig / PayTabsConfig / MyFatoorahConfig / PaymobConfig / StripeConfig.
 *
 * ── Credential model — the package's FIRST OAuth token credential (design §1) ──
 * PayPal authenticates with an OAuth2 client_credentials pair exchanged for a
 * short-lived Bearer token (PayPalTokenProvider). The id/secret are NEVER sent on a
 * business call; only on POST /v1/oauth2/token:
 *  - clientId / clientSecret — the Developer-Dashboard app credentials. Distinct apps
 *                              for sandbox vs live (there is no test_mode flag).
 *  - webhookId               — the webhook SUBSCRIPTION id. The anti-replay anchor of
 *                              BOTH verification paths (it is INSIDE the signed message
 *                              AND the verify-webhook-signature body): the webhook
 *                              ingress fails CLOSED when it is blank (PayPalWebhookVerifier).
 *
 * ── Base URL — SANDBOX default, production set consciously (design §1) ─────────
 * Environment IS the host: sandbox api-m.sandbox.paypal.com (the money-safe DEFAULT)
 * vs production api-m.paypal.com. Going live requires an explicit PAYPAL_BASE_URL —
 * a missing prod config can never charge production money. Normalized rtrim('/') (the
 * TabbyConfig::normalizeBaseUrl template).
 *
 * ── The rest ──────────────────────────────────────────────────────────────────
 *  - currencies    — a CONFIG-DRIVEN currency allow-list (design §6.5). HUF and TWD are
 *                    deliberately EXCLUDED from the default set: PayPal treats them as
 *                    zero-decimal while ISO-4217 says 2dp, so brick would emit "100.00"
 *                    HUF and PayPal rejects it (§0.10). The enabled set is config DATA;
 *                    the gateway's fast-fail guard rejects a non-enabled currency as a
 *                    MISCONFIGURATION before any HTTP. Stored UPPERCASE.
 *  - autoAuthorise — THE APPROVE→CAPTURE SEAM (design §0.3): when true (the DEFAULT) the
 *                    package reacts to the order-approved confirmation by capturing (or
 *                    authorizing, per the order's intent) from the queued reactor. An
 *                    approved PayPal order is NEVER captured by PayPal on its own; a
 *                    default-false would wedge every zero-code hosted payment at APPROVED.
 *  - timeout       — HTTP request timeout in seconds (default 30).
 *  - defaults      — the one-time `paypal.defaults` sub-block (design §9.1 Tier 2):
 *                    brand_name / locale / user_action / shipping_preference /
 *                    description / note_to_payer. Kept as a RAW array — the gateway's
 *                    body builders read individual keys with their own fallbacks.
 */
final readonly class PayPalConfig
{
    /**
     * The PayPal sandbox API host — the money-safe DEFAULT (design §1). Sandbox
     * credentials only work against this host.
     */
    public const SANDBOX_BASE_URL = 'https://api-m.sandbox.paypal.com';

    /**
     * The PayPal production API host — set PAYPAL_BASE_URL to this consciously to go live.
     */
    public const PRODUCTION_BASE_URL = 'https://api-m.paypal.com';

    /**
     * The default base URL — SANDBOX (design §1). Production is opt-in.
     */
    public const DEFAULT_BASE_URL = self::SANDBOX_BASE_URL;

    /**
     * The shipped currency allow-list default (design §6.5). HUF/TWD are deliberately
     * omitted (the zero-decimal trap, §0.10); PayPal supports ~25 currencies — expansion
     * is a config-default change only, never driver logic.
     *
     * @var list<string>
     */
    public const DEFAULT_CURRENCIES = ['USD', 'EUR', 'GBP', 'CAD', 'AUD', 'JPY'];

    /**
     * @param  list<string>  $currencies  UPPERCASE ISO-4217 allow-list.
     * @param  array<string, mixed>  $defaults  The raw paypal.defaults sub-block.
     */
    public function __construct(
        public string $clientId,
        public string $clientSecret,
        public string $webhookId,
        public string $baseUrl,
        public array $currencies,
        public bool $autoAuthorise,
        public int $timeout,
        public array $defaults,
    ) {}

    /**
     * @param  array<string, mixed>  $config  The config('payments.gateways.paypal') block.
     */
    public static function fromArray(array $config): self
    {
        return new self(
            clientId: (string) ($config['client_id'] ?? ''),
            clientSecret: (string) ($config['client_secret'] ?? ''),
            webhookId: (string) ($config['webhook_id'] ?? ''),
            baseUrl: self::normalizeBaseUrl($config['base_url'] ?? null),
            currencies: self::normalizeCurrencies($config['currencies'] ?? null),
            autoAuthorise: (bool) ($config['auto_authorise'] ?? true),
            timeout: (int) ($config['timeout'] ?? 30),
            defaults: is_array($config['defaults'] ?? null) ? $config['defaults'] : [],
        );
    }

    /**
     * Whether the currency (any casing) is in the configured allow-list. The gateway's
     * fast-fail guard in createCheckoutSession()/authorize() calls this BEFORE any HTTP
     * — a currency the merchant did not enable is a MISCONFIGURATION
     * (GatewayConfigurationException), not a customer decline (design §6.5).
     */
    public function allowsCurrency(string $currency): bool
    {
        return in_array(strtoupper($currency), $this->currencies, true);
    }

    /**
     * Use an explicit base URL verbatim (rtrim a trailing slash) when a non-blank string
     * is given; otherwise fall back to the SANDBOX host — the money-safe default (design
     * §1). The TabbyConfig::normalizeBaseUrl template.
     */
    private static function normalizeBaseUrl(mixed $value): string
    {
        $url = is_string($value) && trim($value) !== '' ? trim($value) : self::DEFAULT_BASE_URL;

        return rtrim($url, '/');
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
