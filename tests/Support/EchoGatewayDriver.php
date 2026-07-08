<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Support;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\PaymentStatus;

/**
 * A fully network-free driver for M1 tests. It echoes deterministic references
 * and supports every capability, so flows and the manager can be exercised
 * without touching Stripe or any SDK.
 */
final class EchoGatewayDriver implements GatewayDriver
{
    /** @var array<int, array{method: string, ctx: FlowContext|null, ref: string|null}> */
    public array $calls = [];

    public function name(): string
    {
        return 'echo';
    }

    public function supports(Capability $capability): bool
    {
        return true;
    }

    public function createIntent(FlowContext $ctx): GatewayResponse
    {
        $this->calls[] = ['method' => 'createIntent', 'ctx' => $ctx, 'ref' => null];

        return new GatewayResponse(
            gatewayReference: 'pi_echo_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::Succeeded,
            amountCaptured: $ctx->amount,
            raw: ['echo' => true],
        );
    }

    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        $this->calls[] = ['method' => 'createCheckoutSession', 'ctx' => $ctx, 'ref' => null];

        return new GatewayResponse(
            gatewayReference: 'cs_echo_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::Processing,
            action: new RedirectAction(url: 'https://echo.test/checkout'),
            raw: ['echo' => true],
        );
    }

    public function authorize(FlowContext $ctx): GatewayResponse
    {
        $this->calls[] = ['method' => 'authorize', 'ctx' => $ctx, 'ref' => null];

        return new GatewayResponse(
            gatewayReference: 'pi_echo_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::RequiresCapture,
            amountAuthorized: $ctx->amount,
            raw: ['echo' => true],
        );
    }

    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        $this->calls[] = ['method' => 'capture', 'ctx' => null, 'ref' => $gatewayReference];

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Succeeded,
            amountCaptured: $amount,
            raw: ['echo' => true],
        );
    }

    public function void(string $gatewayReference): GatewayResponse
    {
        $this->calls[] = ['method' => 'void', 'ctx' => null, 'ref' => $gatewayReference];

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Canceled,
            raw: ['echo' => true],
        );
    }

    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        $this->calls[] = ['method' => 'refund', 'ctx' => null, 'ref' => $gatewayReference];

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Refunded,
            amountRefunded: $amount,
            raw: ['echo' => true],
        );
    }

    public function retrieve(string $gatewayReference): GatewayResponse
    {
        $this->calls[] = ['method' => 'retrieve', 'ctx' => null, 'ref' => $gatewayReference];

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Succeeded,
            raw: ['echo' => true],
        );
    }

    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        return null;
    }
}
