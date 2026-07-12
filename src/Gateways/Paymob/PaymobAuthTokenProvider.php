<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Paymob;

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Gateways\Concerns\SendsHttpRequests;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Mints + briefly caches the LEGACY api_key -> auth-token used ONLY by
 * retrieve()/transaction-inquiry (design §1a, §3). The rest of the Paymob driver
 * is pure secret-key auth; this is the one place that still touches the old flow.
 *
 * Lifecycle:
 *  - token() returns a cached token when present, else mints one via
 *    POST {base}/api/auth/tokens {api_key} and caches it for TOKEN_TTL_SECONDS —
 *    well under the token's undocumented (~60 min, community-reported) lifetime so
 *    a stale token is never handed out at the edge of its life.
 *  - token(forceRefresh: true) evicts the cache and re-mints: this is exactly what
 *    the gateway's retrieve() calls after a 401 from an inquiry endpoint (an
 *    expired/revoked token), so a single retry recovers transparently.
 *  - When api_key is unconfigured the provider throws a clear config error; the
 *    reconcile poll is the only consumer, so the rest of the driver is unaffected.
 *
 * Uses Concerns\SendsHttpRequests (transport + 5xx/429 -> GatewayUnavailable), so
 * a mint carries the SAME retryable semantics as every other Paymob call; a 4xx
 * (bad api_key) is returned untouched and surfaced here as a config error.
 */
final class PaymobAuthTokenProvider
{
    use SendsHttpRequests;

    /** Cache the auth-token for 50 minutes — safely inside its short lifetime. */
    public const TOKEN_TTL_SECONDS = 3000;

    public function __construct(
        private readonly PaymobConfig $config,
        private readonly CacheRepository $cache,
    ) {}

    /**
     * The driver machine name, for GatewayUnavailableException context
     * (SendsHttpRequests requirement).
     */
    public function name(): string
    {
        return 'paymob';
    }

    /**
     * A cached (or freshly minted) legacy auth-token. Pass forceRefresh after a
     * 401 to evict and re-mint.
     */
    public function token(bool $forceRefresh = false): string
    {
        $this->requireApiKey();

        if ($forceRefresh) {
            $this->cache->forget($this->cacheKey());
        }

        $cached = $this->cache->get($this->cacheKey());
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $token = $this->mint();
        $this->cache->put($this->cacheKey(), $token, self::TOKEN_TTL_SECONDS);

        return $token;
    }

    /**
     * Evict the cached token (e.g. on shutdown/credential rotation). The next
     * token() call re-mints.
     */
    public function forget(): void
    {
        $this->cache->forget($this->cacheKey());
    }

    /**
     * POST {base}/api/auth/tokens {api_key} -> { token }. A non-2xx (e.g. 401 on a
     * bad api_key) or a token-less body is a configuration problem, surfaced as a
     * clear config error rather than a decline. Transport/5xx/429 already became
     * GatewayUnavailableException inside SendsHttpRequests.
     */
    private function mint(): string
    {
        $response = $this->postJson('/api/auth/tokens', ['api_key' => $this->config->apiKey]);

        if (! $response->successful()) {
            throw new GatewayConfigurationException(
                'Paymob auth-token mint failed (HTTP '.$response->status().'); check PAYMOB_API_KEY.',
                ['gateway' => 'paymob', 'http_status' => $response->status()],
            );
        }

        $token = $response->json('token');

        if (! is_string($token) || $token === '') {
            throw new GatewayConfigurationException(
                'Paymob auth-token mint returned no token.',
                ['gateway' => 'paymob'],
            );
        }

        return $token;
    }

    private function requireApiKey(): void
    {
        if ($this->config->apiKey === null || $this->config->apiKey === '') {
            throw new GatewayConfigurationException(
                'Paymob retrieve()/reconcile needs PAYMOB_API_KEY (legacy) to mint an auth token, '.
                'but it is not configured.',
                ['gateway' => 'paymob'],
            );
        }
    }

    /**
     * Attach the region base URL + timeout. The auth endpoint needs no
     * Authorization header (api_key travels in the body).
     */
    protected function http(): PendingRequest
    {
        return Http::asJson()
            ->acceptJson()
            ->baseUrl($this->config->baseUrl)
            ->timeout($this->config->timeout);
    }

    /**
     * Namespaced, api_key-scoped cache key so distinct tenants/credentials never
     * share a token slot. The api_key itself is never stored — only a truncated
     * hash of it.
     */
    private function cacheKey(): string
    {
        return 'gulf_payments:paymob:auth_token:'.substr(hash('sha256', (string) $this->config->apiKey), 0, 16);
    }
}
