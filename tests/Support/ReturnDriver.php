<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Support;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\SupportsReturnConfirmation;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;

/**
 * A network-free driver that ALSO implements SupportsReturnConfirmation, so the
 * Wave-4 return-URL ingress can be driven end to end: parseReturn() returns
 * whatever NormalizedEvent the test queued via nextReturn(), throws
 * WebhookSignatureException when failSignature() is armed, or returns null
 * (ignore) when nothing is queued. createIntent echoes a deterministic reference
 * so a real payment row can be initiated against it first.
 */
final class ReturnDriver implements GatewayDriver, SupportsReturnConfirmation
{
    private ?NormalizedEvent $nextReturn = null;

    private bool $failSignature = false;

    public function nextReturn(NormalizedEvent $event): self
    {
        $this->nextReturn = $event;
        $this->failSignature = false;

        return $this;
    }

    public function failSignature(): self
    {
        $this->failSignature = true;

        return $this;
    }

    public function name(): string
    {
        return 'returnery';
    }

    public function supports(Capability $capability): bool
    {
        return true;
    }

    public function createIntent(FlowContext $ctx): GatewayResponse
    {
        return new GatewayResponse(
            gatewayReference: 'pi_ret_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::Processing,
            raw: ['ret' => true],
        );
    }

    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        return new GatewayResponse(status: PaymentStatus::Processing, raw: ['ret' => true]);
    }

    public function authorize(FlowContext $ctx): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: 'pi_ret_'.substr(md5($ctx->idempotencyKey), 0, 16), status: PaymentStatus::RequiresCapture, amountAuthorized: $ctx->amount, raw: ['ret' => true]);
    }

    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Succeeded, amountCaptured: $amount, raw: ['ret' => true]);
    }

    public function void(string $gatewayReference): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Canceled, raw: ['ret' => true]);
    }

    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Refunded, amountRefunded: $amount, raw: ['ret' => true]);
    }

    public function retrieve(string $gatewayReference): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Succeeded, raw: ['ret' => true]);
    }

    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        return null;
    }

    public function parseReturn(array $query, array $headers): ?NormalizedEvent
    {
        if ($this->failSignature) {
            throw new WebhookSignatureException('bad return signature (test)');
        }

        return $this->nextReturn;
    }
}
