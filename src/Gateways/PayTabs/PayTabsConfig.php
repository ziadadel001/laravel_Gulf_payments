<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\PayTabs;

/**
 * Immutable, typed view over the config('payments.gateways.paytabs') block
 * (design §8.1). Built via fromArray() so PayTabsServiceProvider can bind it from
 * config() at RESOLVE time and a tenancy package can override credentials
 * per-request before the driver is built — mirroring TapConfig / TabbyConfig /
 * MyFatoorahConfig / PaymobConfig / StripeConfig.
 *
 * Credential + identity roles (design §1):
 *  - profileId    — a BODY field on EVERY /payment/request and /payment/query
 *                   call (never a header). Region-scoped: the profile_id + Server
 *                   Key pair belongs to ONE region host — a mismatch surfaces as
 *                   PayTabs' opaque "(E): Authentication failed. Check profile ID
 *                   and authentication header".
 *  - serverKey    — the TRIPLE-DUTY key: the RAW `authorization` header on every
 *                   REST call (NOT `Bearer` — the driver's http() attaches it via
 *                   withHeaders(), never withToken()) AND the HMAC secret for BOTH
 *                   signature schemes (design §5: raw-body `Signature` header on the
 *                   IPN, sorted-querystring `signature` field on the return). There
 *                   is deliberately NO separate webhook secret. An empty serverKey
 *                   fails the driver AND fails BOTH webhook schemes CLOSED (the guard
 *                   lives in the parser / parseReturn, not here — this VO is pure).
 *                   Test-vs-live is the PROFILE (a test profile_id + its Server Key)
 *                   on the SAME host — no sandbox subdomain, no test_mode flag.
 *  - clientKey    — client-side SDK / hosted-fields only (the Tap `pk_` / Stripe
 *                   publishable analogue). The server-to-server driver NEVER uses it;
 *                   carried for completeness and otherwise ignored.
 *  - baseUrl      — the REGION host, REQUIRED with NO default (a genuine wrinkle vs
 *                   Tap/Stripe's single global host): PayTabs has no single global
 *                   host — https://secure.paytabs.sa (KSA) | https://secure.paytabs.com
 *                   (UAE) | https://secure-egypt.paytabs.com (Egypt) |
 *                   https://secure-global.paytabs.com (Global) — and defaulting ANY
 *                   host would silently pair most merchants' keys with the wrong
 *                   region. This VO does NOT invent a host: it only normalizes
 *                   (rtrim('/')) and MAY be '' — the gateway fail-fasts pre-HTTP via
 *                   assertConfigured() → GatewayConfigurationException listing the four
 *                   documented region hosts (design §1).
 *  - currencies   — a CONFIG-DRIVEN currency allow-list (design §6): the Tabby
 *                   Refinement-A / Tap precedent. The gateway's fast-fail guard rejects
 *                   a non-enabled currency as a MISCONFIGURATION before any HTTP.
 *                   Method/currency locks (mada↔SAR, KNET↔KWD) are acquirer-enforced and
 *                   gated by this list, NEVER hardcoded in driver logic. Stored UPPERCASE.
 *  - timeout      — HTTP request timeout in seconds (default 30).
 *  - defaults     — the one-time `paytabs.defaults` sub-block (design §7): the
 *                   customer_email / cart_description / paypage_lang / callback_url /
 *                   hide_shipping / tran_class placeholders the package's FlowContext
 *                   does not carry. Kept as a RAW array — the gateway's requestBody()
 *                   reads individual keys with their own fallbacks.
 *
 * There is deliberately NO `webhookSecret` field: BOTH signature schemes sign with
 * `serverKey` (design §1, §5).
 */
final readonly class PayTabsConfig
{
    /**
     * The four documented PayTabs region hosts. NOT a default — carried so the
     * gateway's fail-fast message can list them when base_url is empty (design §1).
     * The profile_id + Server Key are scoped to exactly one of these.
     *
     * @var list<string>
     */
    public const REGION_HOSTS = [
        'https://secure.paytabs.sa',        // KSA (Saudi)
        'https://secure.paytabs.com',       // UAE
        'https://secure-egypt.paytabs.com', // Egypt
        'https://secure-global.paytabs.com', // Global
    ];

    /**
     * The shipped currency allow-list default (design §6) — deliberately modest;
     * the enabled set is a property of the merchant's REGION-scoped profile.
     * Expansion is a config-default change only — hardcode NOTHING currency-specific
     * in the driver.
     *
     * @var list<string>
     */
    public const DEFAULT_CURRENCIES = ['SAR', 'AED', 'EGP', 'USD'];

    /**
     * @param  list<string>  $currencies  UPPERCASE ISO-4217 allow-list.
     * @param  array<string, mixed>  $defaults  The raw paytabs.defaults sub-block.
     */
    public function __construct(
        public string $profileId,
        public string $serverKey,
        public string $clientKey,
        public string $baseUrl,
        public array $currencies,
        public int $timeout,
        public array $defaults,
    ) {}

    /**
     * @param  array<string, mixed>  $config  The config('payments.gateways.paytabs') block.
     */
    public static function fromArray(array $config): self
    {
        return new self(
            profileId: (string) ($config['profile_id'] ?? ''),
            serverKey: (string) ($config['server_key'] ?? ''),
            clientKey: (string) ($config['client_key'] ?? ''),
            baseUrl: self::normalizeBaseUrl($config['base_url'] ?? null),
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

    /**
     * Normalize the region host: trim a trailing slash so callers append
     * "/payment/request" consistently. There is NO default host — an absent/blank
     * base_url stays '' and the gateway fail-fasts pre-HTTP (design §1). This VO
     * NEVER invents a region.
     */
    private static function normalizeBaseUrl(mixed $value): string
    {
        return is_string($value) ? rtrim(trim($value), '/') : '';
    }

    /**
     * Coerce the configured allow-list to a clean UPPERCASE list<string>, falling
     * back to the shipped default set when absent, non-array, or empty.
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
