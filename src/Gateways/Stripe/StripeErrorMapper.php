<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Stripe;

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\IdempotencyConflictException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Exceptions\PaymentException;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\CardException;
use Stripe\Exception\IdempotencyException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\PermissionException;
use Stripe\Exception\RateLimitException;

/**
 * Translates Stripe\Exception\* into the package's exception hierarchy, holding
 * the load-bearing decline-vs-transport split (SPEC §4.5):
 *
 *  - CardException / declines                 -> PaymentDeclinedException (MUST NOT retry)
 *  - ApiConnection / RateLimit / 5xx ApiError -> GatewayUnavailableException (RETRYABLE, same key)
 *  - IdempotencyException                     -> IdempotencyConflictException
 *  - Authentication / Permission / bad request-> GatewayConfigurationException
 *
 * Every mapped exception preserves the Stripe request-id and error code in its
 * context bag (redact before logging). The Stripe exception is chained as the
 * previous throwable so the original stack is never lost.
 *
 * Ordering note: RateLimitException extends InvalidRequestException, so it is
 * matched BEFORE the generic InvalidRequest branch.
 */
final class StripeErrorMapper
{
    public function map(ApiErrorException $e): PaymentException
    {
        $context = $this->context($e);

        if ($e instanceof CardException) {
            return new PaymentDeclinedException(
                message: $e->getMessage(),
                declineCode: $e->getDeclineCode(),
                providerCode: $e->getStripeCode(),
                context: $context,
                previous: $e,
            );
        }

        if ($e instanceof RateLimitException) {
            return GatewayUnavailableException::for('stripe', 'rate_limited', $context, $e);
        }

        if ($e instanceof ApiConnectionException) {
            return GatewayUnavailableException::for('stripe', 'connection_error', $context, $e);
        }

        if ($e instanceof IdempotencyException) {
            return IdempotencyConflictException::for(
                (string) ($context['idempotency_key'] ?? ''),
                $context,
                $e,
            );
        }

        if ($e instanceof AuthenticationException || $e instanceof PermissionException) {
            return new GatewayConfigurationException($e->getMessage(), $context, 0, $e);
        }

        if ($e instanceof InvalidRequestException) {
            // A 429 without the RateLimit subclass, or a genuine 5xx surfaced as
            // InvalidRequest, is transport; otherwise it is a config/usage error.
            if ($this->isRetryableHttpStatus($e->getHttpStatus())) {
                return GatewayUnavailableException::for('stripe', 'server_error', $context, $e);
            }

            return new GatewayConfigurationException($e->getMessage(), $context, 0, $e);
        }

        // Unknown / generic ApiErrorException: treat 5xx as retryable transport,
        // everything else as a configuration/usage error.
        if ($this->isRetryableHttpStatus($e->getHttpStatus())) {
            return GatewayUnavailableException::for('stripe', 'server_error', $context, $e);
        }

        return new GatewayConfigurationException($e->getMessage(), $context, 0, $e);
    }

    private function isRetryableHttpStatus(?int $status): bool
    {
        return $status !== null && ($status >= 500 || $status === 429);
    }

    /**
     * @return array<string, mixed>
     */
    private function context(ApiErrorException $e): array
    {
        $context = [
            'gateway' => 'stripe',
            'request_id' => $e->getRequestId(),
            'stripe_code' => $e->getStripeCode(),
            'http_status' => $e->getHttpStatus(),
        ];

        $idempotencyKey = $this->idempotencyKeyFromHeaders($e);
        if ($idempotencyKey !== null) {
            $context['idempotency_key'] = $idempotencyKey;
        }

        return $context;
    }

    private function idempotencyKeyFromHeaders(ApiErrorException $e): ?string
    {
        $headers = $e->getHttpHeaders();

        if ($headers === null) {
            return null;
        }

        $key = $headers['Idempotency-Key'] ?? $headers['idempotency-key'] ?? null;

        return is_string($key) && $key !== '' ? $key : null;
    }
}
