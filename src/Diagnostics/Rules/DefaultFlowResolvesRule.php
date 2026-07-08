<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics\Rules;

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorResult;
use Gulf\Payments\Diagnostics\DoctorRule;

/**
 * config('payments.default') must name a flow that exists under
 * payments.flows.* and points at a configured gateway — otherwise every
 * Payments::flow() call with no explicit name fails.
 */
final class DefaultFlowResolvesRule implements DoctorRule
{
    public function key(): string
    {
        return 'default_flow';
    }

    public function run(DoctorContext $context): DoctorResult
    {
        $default = (string) $context->config->get('payments.default', '');

        if ($default === '') {
            return DoctorResult::error($this->key(), 'payments.default is empty.');
        }

        $flow = $context->config->get("payments.flows.{$default}");

        if (! is_array($flow)) {
            return DoctorResult::error(
                $this->key(),
                "payments.default [{$default}] has no matching entry under payments.flows.",
            );
        }

        $gateway = $flow['gateway'] ?? null;

        if (! is_string($gateway) || $gateway === '') {
            return DoctorResult::error($this->key(), "The default flow [{$default}] has no gateway configured.");
        }

        if (! is_array($context->config->get("payments.gateways.{$gateway}"))) {
            return DoctorResult::error(
                $this->key(),
                "The default flow [{$default}] references undefined gateway [{$gateway}].",
            );
        }

        return DoctorResult::ok($this->key(), "The default flow [{$default}] resolves to gateway [{$gateway}].");
    }
}
