<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Concerns;

/**
 * Idempotency-key forwarding for a driver.
 *
 * The package mints a deterministic idempotency key upstream (tenant-namespaced,
 * per-attempt or per-period) and hands it to the driver on the FlowContext. A
 * driver's job is only to FORWARD it to the gateway when it is non-empty — an
 * empty key (idempotency disabled) must attach no header at all, so the gateway
 * treats the request as unkeyed rather than keyed on the literal empty string.
 * This mirrors StripeGateway::requestOptions() exactly, made reusable.
 */
trait ForwardsIdempotency
{
    /**
     * Return $options with the idempotency key attached under $header, but ONLY
     * when the key is non-empty; an empty key returns $options unchanged.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    protected function withIdempotencyKey(array $options, string $key, string $header = 'Idempotency-Key'): array
    {
        if ($key === '') {
            return $options;
        }

        $options[$header] = $key;

        return $options;
    }

    /**
     * The header pair on its own, for gateways that keep idempotency in an HTTP
     * header rather than the request body. Empty when the key is empty.
     *
     * @return array<string, string>
     */
    protected function idempotencyHeader(string $key, string $header = 'Idempotency-Key'): array
    {
        return $key !== '' ? [$header => $key] : [];
    }
}
