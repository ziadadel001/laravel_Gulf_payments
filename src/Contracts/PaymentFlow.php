<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts;

use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\FlowResult;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\Capability;

/**
 * A named orchestration strategy (SPEC §5.1). Selected by config
 * (flows.*.strategy), a flow composes driver primitives; correctness lives
 * here, never in config.
 */
interface PaymentFlow
{
    /**
     * The strategy machine name, e.g. "payment_intent". Matches the config
     * flows.*.strategy value.
     */
    public static function name(): string;

    /**
     * Start the payment. Runs after the manager has persisted the 'created'
     * ledger row (SPEC §5.4 race rule).
     */
    public function initiate(FlowContext $ctx, GatewayDriver $driver): FlowResult;

    /**
     * Advance an existing payment in response to a normalized webhook event.
     */
    public function advance(PaymentRecord $state, NormalizedEvent $event, GatewayDriver $driver): FlowResult;

    /**
     * Capabilities the resolved gateway must support, validated against
     * GatewayDriver::supports() at BOOT by ConfigValidator.
     *
     * @return Capability[]
     */
    public function requiredCapabilities(): array;
}
