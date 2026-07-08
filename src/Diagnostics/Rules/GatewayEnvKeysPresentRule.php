<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics\Rules;

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorResult;
use Gulf\Payments\Diagnostics\DoctorRule;
use Gulf\Payments\Installer\GatewayInstallerRegistry;

/**
 * Every configured gateway's registered installer declares the env keys it
 * needs (Installable::envKeys()) — this rule checks each is actually set in
 * the environment. A gateway with no registered installer is skipped (there
 * is nothing to check it against); this is a dev-time hint, not a hard error,
 * since e.g. a tenant resolver may supply credentials per-request instead.
 */
final class GatewayEnvKeysPresentRule implements DoctorRule
{
    public function key(): string
    {
        return 'gateway_env_keys';
    }

    public function run(DoctorContext $context): DoctorResult
    {
        /** @var array<string, mixed> $gateways */
        $gateways = (array) $context->config->get('payments.gateways', []);

        if ($gateways === []) {
            return DoctorResult::ok($this->key(), 'No gateways configured.');
        }

        if (! $context->container->bound(GatewayInstallerRegistry::class)) {
            return DoctorResult::ok(
                $this->key(),
                'GatewayInstallerRegistry is not bound; skipping env key presence check.',
            );
        }

        /** @var GatewayInstallerRegistry $registry */
        $registry = $context->container->make(GatewayInstallerRegistry::class);

        $missing = [];

        foreach (array_keys($gateways) as $gateway) {
            $installer = $registry->get((string) $gateway);

            if ($installer === null) {
                continue;
            }

            foreach (array_keys($installer->envKeys()) as $envKey) {
                // Read the real environment directly (not the env() helper, which
                // returns null under a cached config) — the doctor checks whether
                // the operator actually set the key.
                $value = $_ENV[$envKey] ?? $_SERVER[$envKey] ?? getenv((string) $envKey);

                if ($value === false || $value === '') {
                    $missing[] = "{$gateway}:{$envKey}";
                }
            }
        }

        if ($missing !== []) {
            return DoctorResult::warning(
                $this->key(),
                'Missing env keys for configured gateways: '.implode(', ', $missing).'.',
                ['missing' => $missing],
            );
        }

        return DoctorResult::ok($this->key(), 'All configured gateways have their env keys set.');
    }
}
