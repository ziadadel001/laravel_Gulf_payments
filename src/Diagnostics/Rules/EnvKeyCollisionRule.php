<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics\Rules;

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorResult;
use Gulf\Payments\Diagnostics\DoctorRule;
use Gulf\Payments\Installer\GatewayInstallerRegistry;

/**
 * Two gateway installers declaring the SAME env key (e.g. two Stripe-like
 * drivers both wanting STRIPE_SECRET) means setting one clobbers the other's
 * credential — flag it as a warning so it is caught before install-time.
 */
final class EnvKeyCollisionRule implements DoctorRule
{
    public function key(): string
    {
        return 'env_key_collisions';
    }

    public function run(DoctorContext $context): DoctorResult
    {
        if (! $context->container->bound(GatewayInstallerRegistry::class)) {
            return DoctorResult::ok($this->key(), 'GatewayInstallerRegistry is not bound; skipping.');
        }

        /** @var GatewayInstallerRegistry $registry */
        $registry = $context->container->make(GatewayInstallerRegistry::class);

        /** @var array<string, list<string>> $owners */
        $owners = [];

        foreach ($registry->all() as $gatewayKey => $installer) {
            foreach (array_keys($installer->envKeys()) as $envKey) {
                $owners[$envKey][] = (string) $gatewayKey;
            }
        }

        $collisions = array_filter(
            $owners,
            static fn (array $gatewaysForKey): bool => count(array_unique($gatewaysForKey)) > 1,
        );

        if ($collisions !== []) {
            $lines = [];

            foreach ($collisions as $envKey => $gatewaysForKey) {
                $lines[] = $envKey.' => '.implode('/', array_unique($gatewaysForKey));
            }

            return DoctorResult::warning(
                $this->key(),
                'Env keys shared across multiple gateway installers: '.implode(', ', $lines).'.',
                ['collisions' => $collisions],
            );
        }

        return DoctorResult::ok($this->key(), 'No env-key collisions across registered gateway installers.');
    }
}
