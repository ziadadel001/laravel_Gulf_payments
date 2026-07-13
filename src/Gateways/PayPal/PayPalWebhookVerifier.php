<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\PayPal;

use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\Concerns\SendsHttpRequests;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * THE ASYMMETRIC WEBHOOK VERIFY (design §3) — the package's FIRST non-HMAC verifier.
 * PayPal signs each webhook with an RSA private key whose certificate is served under a
 * per-delivery URL; there is NO shared secret, so a driver that reaches for hash_hmac
 * would never validate a single real PayPal webhook.
 *
 * Two documented paths, ordered:
 *  (b) PRIMARY — OFFLINE self-verify: CRC32 of the raw body → message
 *      "transmissionId|transmissionTime|webhookId|crc32" → openssl_verify of the base64
 *      PAYPAL-TRANSMISSION-SIG with SHA256withRSA against the cert fetched from
 *      PAYPAL-CERT-URL — host-pinned BEFORE any fetch (the SSRF gate) and aggressively
 *      cached per-URL. This keeps the hot path LOCAL once the cert cache warms and
 *      decouples the security boundary from OAuth health.
 *  (a) FALLBACK — the authenticated postback: POST /v1/notifications/verify-webhook-signature
 *      (Bearer via PayPalTokenProvider). Triggered ONLY when (b) cannot produce a confident
 *      verdict; PayPal itself adjudicates, so a fallback can only correctly ACCEPT a genuine
 *      webhook the local recipe wrongly rejected — a forged delivery fails BOTH paths. Every
 *      fallback logs a warning (a persistent stream = a recipe bug or an attack, never silent).
 *
 * verify() throws WebhookSignatureException on ANY verification failure (→ ingress 400) and
 * returns silently on success. A transport/5xx failure of the cert fetch or the postback
 * PROPAGATES as GatewayUnavailableException (→ ingress 500 → PayPal redelivers): fail-CLOSED,
 * NEVER fail-open. This component owns I/O (cert cache + the postback), so unlike the pure
 * HMAC helpers it is provider-bound and injected into the parser.
 *
 * Zero new Composer dependencies: ext-openssl (guaranteed in every Laravel host) + core crc32().
 */
final class PayPalWebhookVerifier
{
    use SendsHttpRequests;

    /** Aggressively cache a fetched signing cert; PayPal versions each cert under its OWN URL. */
    public const CERT_CACHE_TTL_SECONDS = 86400; // 24h

    /** The only algorithm this driver maps locally; any other defers to PayPal (path a). */
    private const EXPECTED_ALGO = 'SHA256WITHRSA';

    private const VERIFY_PATH = '/v1/notifications/verify-webhook-signature';

    public function __construct(
        private readonly PayPalConfig $config,
        private readonly CacheRepository $cache,
        private readonly PayPalTokenProvider $tokens,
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
     * Verify a PayPal webhook delivery. Returns silently on success; throws
     * WebhookSignatureException on any verification failure (design §3.2).
     *
     * @param  array<string, mixed>  $headers  The request header bag (Laravel lower-cased,
     *                                         array-wrapped values); read case-insensitively.
     *
     * @throws WebhookSignatureException
     * @throws GatewayUnavailableException transport/5xx of the
     *                                     cert fetch or the postback (fail-closed).
     */
    public function verify(string $payload, array $headers): void
    {
        // 1. Fail CLOSED without the webhook subscription id — the anti-replay anchor of
        //    BOTH paths (it is INSIDE the signed message AND the postback body). Without it,
        //    an event PayPal signed for someone ELSE's subscription would verify.
        if ($this->config->webhookId === '') {
            throw WebhookSignatureException::for('paypal', 'missing_webhook_secret');
        }

        // 2. The five transmission headers. Any absent/empty → 400 with NO fallback: path
        //    (a) needs the same five, so a header-less POST is unverifiable, period.
        $transmissionId = $this->header($headers, 'PAYPAL-TRANSMISSION-ID');
        $transmissionTime = $this->header($headers, 'PAYPAL-TRANSMISSION-TIME');
        $transmissionSig = $this->header($headers, 'PAYPAL-TRANSMISSION-SIG');
        $certUrl = $this->header($headers, 'PAYPAL-CERT-URL');
        $authAlgo = $this->header($headers, 'PAYPAL-AUTH-ALGO');

        if (
            $transmissionId === '' || $transmissionTime === '' || $transmissionSig === ''
            || $certUrl === '' || $authAlgo === ''
        ) {
            throw WebhookSignatureException::for('paypal', 'missing_signature');
        }

        // 3-4. OFFLINE self-verify (PRIMARY). null === VERIFIED (the hot path, zero network
        //      once the cert is cached); a reason string falls to the postback.
        $reason = $this->offlineVerify($payload, $transmissionId, $transmissionTime, $certUrl, $authAlgo, $transmissionSig);
        if ($reason === null) {
            return;
        }

        // 5. FALLBACK — the authenticated postback (fail-CLOSED).
        $this->postbackVerify($payload, $transmissionId, $transmissionTime, $transmissionSig, $certUrl, $authAlgo, $reason);
    }

    /**
     * The offline CRC32 + RSA-SHA256 self-verify (design §3.2 step 4). Returns null when
     * the signature is confidently VERIFIED, else a short reason describing why the local
     * path could not produce an accept (the caller then defers to PayPal, path a).
     */
    private function offlineVerify(
        string $payload,
        string $transmissionId,
        string $transmissionTime,
        string $certUrl,
        string $authAlgo,
        string $transmissionSig,
    ): ?string {
        $decodedSig = base64_decode($transmissionSig, true);
        if ($decodedSig === false || $decodedSig === '') {
            return 'signature_not_base64';
        }

        // 4a. SSRF gate BEFORE any fetch — the verifier must never GET an attacker-chosen URL.
        if (! $this->isPinnedCertUrl($certUrl)) {
            return 'cert_url_not_pinned';
        }

        // 4d. Only the documented algorithm maps locally; never guess an unknown one.
        if (strtoupper($authAlgo) !== self::EXPECTED_ALGO) {
            return 'unsupported_algo';
        }

        // 4b. Cert fetch-with-cache; transport/5xx PROPAGATES as GatewayUnavailableException.
        $pem = $this->certPem($certUrl);
        if ($pem === null) {
            return 'cert_unavailable';
        }

        // 4c. Parse + validity window; a bad/expired cert evicts the cache entry then defers.
        $certificate = openssl_x509_read($pem);
        if ($certificate === false) {
            $this->cache->forget($this->certCacheKey($certUrl));

            return 'cert_unparseable';
        }

        $parsed = openssl_x509_parse($certificate);
        if (! is_array($parsed) || ! $this->certWithinValidity($parsed)) {
            $this->cache->forget($this->certCacheKey($certUrl));

            return 'cert_invalid_or_expired';
        }

        // 4e-4g. CRC32 of the RAW body (unsigned decimal), the pipe-joined message, verify.
        $crc = sprintf('%u', crc32($payload));
        $message = $transmissionId.'|'.$transmissionTime.'|'.$this->config->webhookId.'|'.$crc;

        $result = openssl_verify($message, $decodedSig, $certificate, OPENSSL_ALGO_SHA256);

        return $result === 1 ? null : 'signature_mismatch';
    }

    /**
     * The authenticated postback (design §3.2 step 5). PayPal validates the cert chain +
     * signature and returns verification_status: SUCCESS/FAILURE. Anything but SUCCESS
     * (incl. FAILURE, or a non-401 error status) → WebhookSignatureException. Transport/5xx
     * PROPAGATES (fail-closed, never fail-open).
     *
     * @throws WebhookSignatureException
     */
    private function postbackVerify(
        string $payload,
        string $transmissionId,
        string $transmissionTime,
        string $transmissionSig,
        string $certUrl,
        string $authAlgo,
        string $reason,
    ): void {
        Log::warning('payments.paypal.webhook.offline_verify_fallback', [
            'gateway' => 'paypal',
            'reason' => $reason,
            'transmission_id' => $transmissionId,
        ]);

        $body = [
            'auth_algo' => $authAlgo,
            'cert_url' => $certUrl,
            'transmission_id' => $transmissionId,
            'transmission_sig' => $transmissionSig,
            'transmission_time' => $transmissionTime,
            'webhook_id' => $this->config->webhookId,
            'webhook_event' => json_decode($payload, true),
        ];

        $response = $this->postbackRequest($body);

        $status = $response->json('verification_status');
        if (is_string($status) && strtoupper($status) === 'SUCCESS') {
            return;
        }

        throw WebhookSignatureException::for('paypal', 'signature_mismatch', [
            'offline_reason' => $reason,
            'verification_status' => is_string($status) ? $status : null,
        ]);
    }

    /**
     * POST the verify-webhook-signature body with a Bearer token, retrying ONCE on a 401
     * with a force-refreshed token (design §1.3). Transport/5xx already became
     * GatewayUnavailableException inside SendsHttpRequests (propagates).
     *
     * @param  array<string, mixed>  $body
     */
    private function postbackRequest(array $body): Response
    {
        $response = $this->send('POST', self::VERIFY_PATH, [
            'json' => $body,
            'headers' => ['Authorization' => 'Bearer '.$this->tokens->token()],
        ]);

        if ($response->status() === 401) {
            $response = $this->send('POST', self::VERIFY_PATH, [
                'json' => $body,
                'headers' => ['Authorization' => 'Bearer '.$this->tokens->token(forceRefresh: true)],
            ]);
        }

        return $response;
    }

    /**
     * Fetch the signing cert PEM, cached per-URL for 24h. Returns null when the fetch is a
     * non-2xx or empty body (→ defer to the postback); transport/5xx PROPAGATES as
     * GatewayUnavailableException. The absolute cert URL bypasses http()'s base URL.
     */
    private function certPem(string $certUrl): ?string
    {
        $key = $this->certCacheKey($certUrl);
        $cached = $this->cache->get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = $this->get($certUrl);
        if (! $response->successful()) {
            return null;
        }

        $pem = $response->body();
        if (trim($pem) === '') {
            return null;
        }

        $this->cache->put($key, $pem, self::CERT_CACHE_TTL_SECONDS);

        return $pem;
    }

    /**
     * The SSRF gate (design §3.2 step 4a): https + an EXACT parsed-host suffix match on
     * paypal.com. Blocks evil-paypal.com (no leading dot) AND paypal.com.evil.com (wrong
     * suffix) — never a naive substring check.
     */
    private function isPinnedCertUrl(string $certUrl): bool
    {
        $parts = parse_url($certUrl);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($scheme !== 'https' || $host === '') {
            return false;
        }

        return $host === 'paypal.com' || str_ends_with($host, '.paypal.com');
    }

    /**
     * Whether `now` is inside the cert's [validFrom, validTo] window (design §3.2 step 4c).
     *
     * @param  array<string, mixed>  $parsed  openssl_x509_parse() output.
     */
    private function certWithinValidity(array $parsed): bool
    {
        $now = time();

        $from = $parsed['validFrom_time_t'] ?? null;
        if (is_int($from) && $now < $from) {
            return false;
        }

        $to = $parsed['validTo_time_t'] ?? null;
        if (is_int($to) && $now > $to) {
            return false;
        }

        return true;
    }

    private function certCacheKey(string $certUrl): string
    {
        return 'gulf_payments:paypal:webhook_cert:'.substr(hash('sha256', $certUrl), 0, 16);
    }

    /**
     * Read one header case-insensitively from Laravel's lower-cased, array-wrapped bag
     * (also tolerating a plain string value). '' when absent/empty.
     *
     * @param  array<string, mixed>  $headers
     */
    private function header(array $headers, string $name): string
    {
        $target = strtolower($name);

        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) !== $target) {
                continue;
            }

            if (is_array($value)) {
                $first = $value[0] ?? '';

                return is_scalar($first) ? trim((string) $first) : '';
            }

            return is_scalar($value) ? trim((string) $value) : '';
        }

        return '';
    }

    /**
     * The verify transport: base URL + timeout, NO Authorization by default so the cert
     * fetch never mints a token (decoupling the security boundary from OAuth health). The
     * postback attaches its own Bearer per-call.
     */
    protected function http(): PendingRequest
    {
        return Http::acceptJson()
            ->baseUrl($this->config->baseUrl)
            ->timeout($this->config->timeout);
    }
}
