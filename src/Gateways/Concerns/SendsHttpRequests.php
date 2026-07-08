<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Concerns;

use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * A thin Laravel HTTP-client seam for a driver, holding the load-bearing
 * retryable-vs-fatal split that StripeErrorMapper encodes for stripe-php:
 *
 *  - a transport failure (timeout / DNS / connection reset)  -> GatewayUnavailableException
 *  - an HTTP 5xx or 429                                       -> GatewayUnavailableException
 *
 * Both map to GatewayUnavailableException, which the package documents as
 * RETRYABLE with the SAME idempotency key. A 4xx (other than 429) is a
 * client/usage error the DRIVER must interpret (a decline vs a config error), so
 * this seam returns the Response untouched for the driver to map — it never
 * guesses a decline. Callers use send()/get()/postJson() and then read the
 * Response; a regional-PSP driver never re-implements this plumbing.
 */
trait SendsHttpRequests
{
    /**
     * The driver machine name, used in GatewayUnavailableException context. Every
     * consumer of this seam is a GatewayDriver, which already requires name().
     */
    abstract public function name(): string;

    /**
     * A fresh PendingRequest a driver can decorate (headers, auth, base URL).
     * Override in the driver to attach credentials once.
     */
    protected function http(): PendingRequest
    {
        return Http::asJson()->acceptJson();
    }

    /**
     * Issue a JSON POST, mapping transport failures and 5xx/429 to
     * GatewayUnavailableException. Non-retryable 4xx responses are returned for
     * the driver to interpret.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    protected function postJson(string $url, array $data = [], array $headers = []): Response
    {
        return $this->send('POST', $url, ['json' => $data, 'headers' => $headers]);
    }

    /**
     * Issue a GET, with the same retryable mapping as postJson().
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, string>  $headers
     */
    protected function get(string $url, array $query = [], array $headers = []): Response
    {
        return $this->send('GET', $url, ['query' => $query, 'headers' => $headers]);
    }

    /**
     * The shared send + error-mapping core. $options is the Laravel HTTP client
     * option bag (json/query/headers/form_params/...).
     *
     * @param  array<string, mixed>  $options
     */
    protected function send(string $method, string $url, array $options = []): Response
    {
        $request = $this->http();

        if (isset($options['headers']) && is_array($options['headers']) && $options['headers'] !== []) {
            /** @var array<string, string> $headers */
            $headers = $options['headers'];
            $request = $request->withHeaders($headers);
        }

        try {
            $response = $request->send($method, $url, array_diff_key($options, ['headers' => true]));
        } catch (ConnectionException $e) {
            // Transport failure (timeout / connection reset): RETRYABLE.
            throw GatewayUnavailableException::for($this->name(), 'connection_error', [], $e);
        }

        if ($response->status() === 429 || $response->serverError()) {
            // 429 rate-limit or 5xx: RETRYABLE with the same idempotency key.
            throw GatewayUnavailableException::for(
                $this->name(),
                $response->status() === 429 ? 'rate_limited' : 'server_error',
                ['http_status' => $response->status()],
            );
        }

        return $response;
    }
}
