<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Support;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\PaymentFlow;
use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\FlowResult;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\FlowResultType;
use Gulf\Payments\Enums\PaymentStatus;

/**
 * A minimal, network-free PaymentFlow used to exercise the M1 manager/builder
 * wiring. It records the FlowContext it received and calls the driver's
 * createIntent primitive, returning a synchronous Succeeded result.
 */
final class EchoFlow implements PaymentFlow
{
    /** The last FlowContext the flow was initiated with (assertion hook). */
    public static ?FlowContext $lastContext = null;

    public static function name(): string
    {
        return 'echo_flow';
    }

    public function initiate(FlowContext $ctx, GatewayDriver $driver): FlowResult
    {
        self::$lastContext = $ctx;

        $response = $driver->createIntent($ctx);

        return new FlowResult(
            type: FlowResultType::Completed,
            status: PaymentStatus::Succeeded,
            gatewayReference: $response->gatewayReference(),
            amountCaptured: $ctx->amount,
            raw: $response,
        );
    }

    public function advance(PaymentRecord $state, NormalizedEvent $event, GatewayDriver $driver): FlowResult
    {
        return new FlowResult(
            type: FlowResultType::Completed,
            status: $event->status,
            gatewayReference: $event->gatewayReference,
        );
    }

    /**
     * @return Capability[]
     */
    public function requiredCapabilities(): array
    {
        return [Capability::CreateIntent];
    }
}
