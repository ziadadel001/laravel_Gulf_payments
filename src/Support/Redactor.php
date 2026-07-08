<?php

declare(strict_types=1);

namespace Gulf\Payments\Support;

/**
 * Pure PII / PAN redactor for raw provider payloads and exception context
 * before they are logged. Recurses arbitrarily deep arrays and masks the value
 * of any key whose name matches a sensitive token. Email values are partially
 * masked (first char + domain preserved) rather than fully hidden so support
 * staff can still correlate a customer.
 *
 * Stateless and side-effect-free — safe to call anywhere.
 */
final class Redactor
{
    public const MASK = '[REDACTED]';

    /**
     * Key names (matched case-insensitively as a substring) whose values are
     * fully masked.
     *
     * @var list<string>
     */
    private const SENSITIVE_KEYS = [
        'card',
        'number',
        'cvc',
        'cvv',
        'secret',
        'client_secret',
        'authorization',
        'password',
        'api_key',
        'apikey',
        'token',
        'access_token',
        'refresh_token',
        'signature',
        'private_key',
        'account_number',
        'iban',
        'routing_number',
    ];

    /**
     * Key names (substring, case-insensitive) whose values are partially masked
     * rather than fully hidden.
     *
     * @var list<string>
     */
    private const PARTIAL_KEYS = [
        'email',
    ];

    /**
     * Redact a structured payload. Non-array scalars pass through untouched;
     * only values sitting under a sensitive key are masked.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function redact(array $data): array
    {
        $out = [];

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $out[$key] = $this->redact($value);

                continue;
            }

            if (is_string($key) && $this->isSensitive($key)) {
                $out[$key] = self::MASK;

                continue;
            }

            if (is_string($key) && is_string($value) && $this->isPartial($key)) {
                $out[$key] = $this->maskEmail($value);

                continue;
            }

            $out[$key] = $value;
        }

        return $out;
    }

    private function isSensitive(string $key): bool
    {
        $needle = strtolower($key);

        foreach (self::SENSITIVE_KEYS as $token) {
            if (str_contains($needle, $token)) {
                return true;
            }
        }

        return false;
    }

    private function isPartial(string $key): bool
    {
        $needle = strtolower($key);

        foreach (self::PARTIAL_KEYS as $token) {
            if (str_contains($needle, $token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * "jane.doe@example.com" => "j***@example.com". Falls back to the full mask
     * for anything that is not shaped like an email.
     */
    private function maskEmail(string $email): string
    {
        $at = strpos($email, '@');

        if ($at === false || $at === 0) {
            return self::MASK;
        }

        $local = substr($email, 0, $at);
        $domain = substr($email, $at);

        return $local[0].'***'.$domain;
    }
}
