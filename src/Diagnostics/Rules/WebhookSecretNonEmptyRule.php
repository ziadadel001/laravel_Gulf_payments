<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics\Rules;

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorResult;
use Gulf\Payments\Diagnostics\DoctorRule;

/**
 * When webhooks are enabled, every configured gateway that exposes a
 * 'webhook_secret' config key must have it set — an empty secret means
 * signature verification is either bypassed or hard-fails at first callback.
 */
final class WebhookSecretNonEmptyRule implements DoctorRule
{
    public function key(): string
    {
        return 'webhook_secret';
    }

    public function run(DoctorContext $context): DoctorResult
    {
        if (! (bool) $context->config->get('payments.webhooks.enabled', true)) {
            return DoctorResult::ok($this->key(), 'Webhooks are disabled; no signing secret is required.');
        }

        /** @var array<string, mixed> $gateways */
        $gateways = (array) $context->config->get('payments.gateways', []);

        $missing = [];

        foreach ($gateways as $name => $cfg) {
            if (! is_array($cfg) || ! array_key_exists('webhook_secret', $cfg)) {
                // Not every gateway config declares a webhook_secret key.
                continue;
            }

            $secret = $cfg['webhook_secret'];

            if (! is_string($secret) || $secret === '') {
                $missing[] = (string) $name;
            }
        }

        if ($missing !== []) {
            return DoctorResult::error(
                $this->key(),
                'Webhooks are enabled but these gateways have an empty webhook_secret: '.implode(', ', $missing).'.',
                ['gateways' => $missing],
            );
        }

        return DoctorResult::ok($this->key(), 'All configured gateway webhook secrets are set.');
    }
}
