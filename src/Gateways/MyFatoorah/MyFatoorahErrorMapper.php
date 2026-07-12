<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\MyFatoorah;

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Exceptions\PaymentException;

/**
 * Translates a failed MyFatoorah API response into the package's exception
 * hierarchy, mirroring PaymobErrorMapper (DESIGN §3.6). MyFatoorah ships no SDK,
 * so the input is the HTTP status + decoded body — PLUS the envelope rule unique
 * to MyFatoorah: every v2 response wraps {IsSuccess, Message, ValidationErrors,
 * Data}, and the driver treats a 2xx with IsSuccess !== true as an ERROR and
 * routes it here (passing the HTTP status as-is). The transport seam
 * (Concerns\SendsHttpRequests) already maps transport failures / 5xx / 429 to a
 * RETRYABLE GatewayUnavailableException, so the 5xx/429 branch below is only
 * defensive.
 *
 * Split (mirrors the Stripe/Paymob decline-vs-config contract):
 *  - 5xx / 429 (should be pre-caught)                → GatewayUnavailableException
 *  - 401 / 403 (bad/country-mismatched token)        → GatewayConfigurationException
 *  - a recognized business-rule rejection            → PaymentDeclinedException
 *    (MUST NOT retry), notably OVER-REFUND: "totally/already refunded" or
 *    "exceed" → decline_code refund_exceeds_remaining (DESIGN §3.2 full-refund-
 *    after-partials rejection).
 *  - anything else                                   → GatewayConfigurationException
 *
 * The Message + validation-error names are preserved in the context bag (redact
 * before logging).
 */
final class MyFatoorahErrorMapper
{
    /**
     * @param  array<string, mixed>  $body  The decoded JSON response body.
     * @param  array<string, mixed>  $context  Extra caller context (e.g. key/keytype).
     */
    public function map(int $status, array $body, array $context = []): PaymentException
    {
        $message = $this->message($body);

        $ctx = $context + array_filter([
            'gateway' => 'myfatoorah',
            'http_status' => $status,
            'myfatoorah_message' => $message,
            'myfatoorah_validation' => $this->validationNames($body),
        ], static fn ($v): bool => $v !== '' && $v !== []);

        // Defensive: transport normally pre-catches these (SendsHttpRequests).
        if ($status >= 500 || $status === 429) {
            return GatewayUnavailableException::for(
                'myfatoorah',
                $status === 429 ? 'rate_limited' : 'server_error',
                $ctx,
            );
        }

        if ($status === 401 || $status === 403) {
            return new GatewayConfigurationException(
                $message !== ''
                    ? $message
                    : 'MyFatoorah rejected the token — tokens are country-scoped; check the base_url/token pairing.',
                $ctx,
            );
        }

        // OVER-REFUND: a full refund after prior partials, or a refund of an
        // already fully-refunded charge, is terminal for THIS call (DESIGN §3.2).
        if ($this->indicatesOverRefund($message)) {
            return new PaymentDeclinedException(
                message: $message !== '' ? $message : 'MyFatoorah rejected the refund: the charge is already fully refunded.',
                declineCode: 'refund_exceeds_remaining',
                providerCode: null,
                context: $ctx + ['business_rule' => 'refund_exceeds_remaining'],
            );
        }

        // Other recognized non-retryable business-rule rejections.
        if ($this->indicatesBusinessDecline($message)) {
            return new PaymentDeclinedException(
                message: $message !== '' ? $message : 'MyFatoorah declined the payment operation.',
                declineCode: 'business_rule_rejected',
                providerCode: null,
                context: $ctx,
            );
        }

        // Anything else (bad request, unknown key, currency mismatch, ...).
        return new GatewayConfigurationException(
            $message !== '' ? $message : 'MyFatoorah rejected the request.',
            $ctx,
        );
    }

    private function indicatesOverRefund(string $message): bool
    {
        if ($message === '') {
            return false;
        }

        $m = strtolower($message);

        foreach ([
            'totally refunded',
            'already refunded',
            'fully refunded',
            'exceed',
        ] as $needle) {
            if (str_contains($m, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function indicatesBusinessDecline(string $message): bool
    {
        if ($message === '') {
            return false;
        }

        $m = strtolower($message);

        foreach ([
            'declined',
            'insufficient',
            'expired',
        ] as $needle) {
            if (str_contains($m, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extraction order (DESIGN §3.6): `Message`, then the first
     * `ValidationErrors[].Error`, then the first non-empty string leaf.
     *
     * @param  array<string, mixed>  $body
     */
    private function message(array $body): string
    {
        $msg = $body['Message'] ?? null;
        if (is_string($msg) && $msg !== '') {
            return $msg;
        }

        foreach ($this->validationErrors($body) as $error) {
            $err = $error['Error'] ?? null;
            if (is_string($err) && $err !== '') {
                return $err;
            }
        }

        return $this->firstStringLeaf($body);
    }

    /**
     * The `Name` of each validation error, for the context bag.
     *
     * @param  array<string, mixed>  $body
     * @return list<string>
     */
    private function validationNames(array $body): array
    {
        $names = [];
        foreach ($this->validationErrors($body) as $error) {
            $name = $error['Name'] ?? null;
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * The `ValidationErrors[]` array as a list of associative entries.
     *
     * @param  array<string, mixed>  $body
     * @return list<array<string, mixed>>
     */
    private function validationErrors(array $body): array
    {
        $errors = $body['ValidationErrors'] ?? null;
        if (! is_array($errors)) {
            return [];
        }

        $out = [];
        foreach ($errors as $entry) {
            if (is_array($entry)) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * The first non-empty string anywhere in the body (one level deep), a last
     * resort so a malformed error still surfaces something human-readable.
     *
     * @param  array<string, mixed>  $body
     */
    private function firstStringLeaf(array $body): string
    {
        foreach ($body as $value) {
            if (is_string($value) && $value !== '') {
                return $value;
            }
            if (is_array($value)) {
                foreach ($value as $leaf) {
                    if (is_string($leaf) && $leaf !== '') {
                        return $leaf;
                    }
                }
            }
        }

        return '';
    }
}
