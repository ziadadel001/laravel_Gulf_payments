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
 * A network-free driver whose response per primitive each test dictates. It
 * mirrors the deterministic EchoGatewayDriver defaults but lets a test program
 * any primitive with an explicit GatewayResponse or a Closure (throw inside the
 * Closure to exercise a decline / transport failure). Primitives left
 * unprogrammed return the sensible default below.
 *
 * (Standalone rather than a subclass because EchoGatewayDriver is final.)
 */
final class ProgrammableDriver implements GatewayDriver
{
    /** @var array<int, array{method: string, ctx: FlowContext|null, ref: string|null}> */
    public array $calls = [];

    /** @var array<string, GatewayResponse|callable> */
    private array $programmed = [];

    /** @var array<string, bool> Capability name => true for capabilities marked unsupported. */
    private array $unsupported = [];

    public function program(string $primitive, GatewayResponse|callable $response): self
    {
        $this->programmed[$primitive] = $response;

        return $this;
    }

    public function markUnsupported(Capability $capability): self
    {
        $this->unsupported[$capability->name] = true;

        return $this;
    }

    public function name(): string
    {
        return 'programmable';
    }

    public function supports(Capability $capability): bool
    {
        return ! ($this->unsupported[$capability->name] ?? false);
    }

    public function createIntent(FlowContext $ctx): GatewayResponse
    {
        $this->calls[] = ['method' => 'createIntent', 'ctx' => $ctx, 'ref' => null];

        return $this->programmed('createIntent', [$ctx]) ?? new GatewayResponse(
            gatewayReference: 'pi_prog_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::Succeeded,
            amountCaptured: $ctx->amount,
            raw: ['prog' => true],
        );
    }

    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        $this->calls[] = ['method' => 'createCheckoutSession', 'ctx' => $ctx, 'ref' => null];

        return $this->programmed('createCheckoutSession', [$ctx]) ?? new GatewayResponse(
            gatewayReference: 'cs_prog_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::Processing,
            action: new RedirectAction(url: 'https://prog.test/checkout'),
            raw: ['prog' => true],
        );
    }

    public function authorize(FlowContext $ctx): GatewayResponse
    {
        $this->calls[] = ['method' => 'authorize', 'ctx' => $ctx, 'ref' => null];

        return $this->programmed('authorize', [$ctx]) ?? new GatewayResponse(
            gatewayReference: 'pi_prog_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::RequiresCapture,
            amountAuthorized: $ctx->amount,
            raw: ['prog' => true],
        );
    }

    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        $this->calls[] = ['method' => 'capture', 'ctx' => null, 'ref' => $gatewayReference];

        return $this->programmed('capture', [$gatewayReference, $amount]) ?? new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Succeeded,
            amountCaptured: $amount,
            raw: ['prog' => true],
        );
    }

    public function void(string $gatewayReference): GatewayResponse
    {
        $this->calls[] = ['method' => 'void', 'ctx' => null, 'ref' => $gatewayReference];

        return $this->programmed('void', [$gatewayReference]) ?? new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Canceled,
            raw: ['prog' => true],
        );
    }

    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        $this->calls[] = ['method' => 'refund', 'ctx' => null, 'ref' => $gatewayReference];

        return $this->programmed('refund', [$gatewayReference, $amount, $reason]) ?? new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Refunded,
            amountRefunded: $amount,
            raw: ['prog' => true],
        );
    }

    public function retrieve(string $gatewayReference): GatewayResponse
    {
        $this->calls[] = ['method' => 'retrieve', 'ctx' => null, 'ref' => $gatewayReference];

        return $this->programmed('retrieve', [$gatewayReference]) ?? new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Succeeded,
            raw: ['prog' => true],
        );
    }

    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        return null;
    }

    /**
     * @param  array<int, mixed>  $args
     */
    private function programmed(string $primitive, array $args): ?GatewayResponse
    {
        if (! isset($this->programmed[$primitive])) {
            return null;
        }

        $programmed = $this->programmed[$primitive];

        if ($programmed instanceof GatewayResponse) {
            return $programmed;
        }

        return $programmed(...$args);
    }
}
