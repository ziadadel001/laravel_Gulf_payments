<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\PayPal;

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Gateways\Concerns\SendsHttpRequests;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Mints + caches the OAuth2 Bearer access token that authenticates EVERY PayPal
 * business call (design §1.2). PayPal is the package's FIRST gateway whose credential is
 * a short-lived token (not a static key), so this mirrors PaymobAuthTokenProvider verbatim
 * in shape — with two PayPal-specific deltas: a DYNAMIC TTL derived from the response's
 * own `expires_in`, and a form-encoded Basic-auth mint.
 *
 * Lifecycle:
 *  - token() returns a cached token when present, else exchanges the client_id/secret for
 *    a fresh one via POST /v1/oauth2/token (HTTP Basic, grant_type=client_credentials) and
 *    caches it for max(MIN_TTL_SECONDS, expires_in − TTL_SAFETY_MARGIN_SECONDS) — a token
 *    handed out at the edge of the cache window still has minutes of PayPal-side life.
 *  - token(forceRefresh: true) evicts and re-mints: this is exactly what the gateway's
 *    401-refresh-retry (design §1.3) calls after a mid-TTL 401, so a single retry recovers.
 *  - When the credentials are unconfigured the provider throws a clear config error naming
 *    PAYPAL_CLIENT_ID / PAYPAL_CLIENT_SECRET, never mints, and never caches.
 *
 * Uses Concerns\SendsHttpRequests (transport + 5xx/429 → GatewayUnavailableException), so
 * a mint carries the SAME retryable semantics as every other PayPal call; a 4xx (bad
 * credentials) is returned untouched and surfaced here as a configuration error.
 */
final class PayPalTokenProvider
{
    use SendsHttpRequests;

    /** Refresh this many seconds BEFORE PayPal's own expiry. */
    public const TTL_SAFETY_MARGIN_SECONDS = 300;

    /** Floor so a pathological tiny expires_in still caches briefly. */
    public const MIN_TTL_SECONDS = 60;

    public function __construct(
        private readonly PayPalConfig $config,
        private readonly CacheRepository $cache,
    ) {}

    /**
     * The driver machine name, for GatewayUnavailableException context
     * (SendsHttpRequests requirement).
     */
    public function name(): string
    {
        return 'paypal';
    }

    /**
     * A cached (or freshly minted) OAuth2 Bearer access token. Pass forceRefresh after a
     * 401 to evict and re-mint (design §1.3).
     */
    public function token(bool $forceRefresh = false): string
    {
        $this->requireCredentials();

        if ($forceRefresh) {
            $this->cache->forget($this->cacheKey());
        }

        $cached = $this->cache->get($this->cacheKey());
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        [$token, $ttl] = $this->mint();
        $this->cache->put($this->cacheKey(), $token, $ttl);

        return $token;
    }

    /**
     * Evict the cached token (e.g. on shutdown/credential rotation). The next token()
     * call re-mints.
     */
    public function forget(): void
    {
        $this->cache->forget($this->cacheKey());
    }

    /**
     * POST /v1/oauth2/token (HTTP Basic client_id:client_secret, form
     * grant_type=client_credentials) → { access_token, expires_in, ... }. A non-2xx
     * (e.g. 401 on bad credentials) or a token-less / TTL-less body is a configuration
     * problem, surfaced as a clear config error rather than a decline. Transport/5xx/429
     * already became GatewayUnavailableException inside SendsHttpRequests.
     *
     * @return array{0: string, 1: int} [access_token, cache TTL seconds]
     */
    private function mint(): array
    {
        $response = $this->send('POST', '/v1/oauth2/token', [
            'form_params' => ['grant_type' => 'client_credentials'],
        ]);

        if (! $response->successful()) {
            throw new GatewayConfigurationException(
                'PayPal OAuth token mint failed (HTTP '.$response->status().'); '
                .'check PAYPAL_CLIENT_ID / PAYPAL_CLIENT_SECRET and that they belong to the '
                .'same environment as PAYPAL_BASE_URL (sandbox credentials only work on the '
                .'sandbox host).',
                ['gateway' => 'paypal', 'http_status' => $response->status()],
            );
        }

        $token = $response->json('access_token');
        if (! is_string($token) || $token === '') {
            throw new GatewayConfigurationException(
                'PayPal OAuth token mint returned no access_token.',
                ['gateway' => 'paypal'],
            );
        }

        $expiresIn = $response->json('expires_in');
        if (! is_numeric($expiresIn)) {
            throw new GatewayConfigurationException(
                'PayPal OAuth token mint returned a missing/non-numeric expires_in.',
                ['gateway' => 'paypal'],
            );
        }

        $ttl = max(self::MIN_TTL_SECONDS, (int) $expiresIn - self::TTL_SAFETY_MARGIN_SECONDS);

        return [$token, $ttl];
    }

    /**
     * The credentials must both be present. A blank id/secret is a misconfiguration
     * surfaced BEFORE any HTTP, never a mint attempt.
     */
    private function requireCredentials(): void
    {
        if ($this->config->clientId === '' || $this->config->clientSecret === '') {
            throw new GatewayConfigurationException(
                'PayPal needs PAYPAL_CLIENT_ID and PAYPAL_CLIENT_SECRET to mint an OAuth token, '
                .'but one or both are not configured.',
                ['gateway' => 'paypal'],
            );
        }
    }

    /**
     * The mint transport: form-encoded body + HTTP Basic client_id:client_secret against
     * the region base URL (design §1.2). Business calls attach the resulting Bearer token
     * themselves — this endpoint is the ONE place the id/secret travel.
     */
    protected function http(): PendingRequest
    {
        return Http::asForm()
            ->acceptJson()
            ->withBasicAuth($this->config->clientId, $this->config->clientSecret)
            ->baseUrl($this->config->baseUrl)
            ->timeout($this->config->timeout);
    }

    /**
     * Namespaced, credential-AND-host-scoped cache key so sandbox and live (or two
     * tenants) NEVER share a token slot. The secret itself is never stored — only a
     * truncated hash of client_id|client_secret|base_url (the Paymob cacheKey discipline).
     */
    private function cacheKey(): string
    {
        return 'gulf_payments:paypal:oauth_token:'.substr(
            hash('sha256', $this->config->clientId.'|'.$this->config->clientSecret.'|'.$this->config->baseUrl),
            0,
            16,
        );
    }
}
