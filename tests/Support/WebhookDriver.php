<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Support;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;

/**
 * A network-free driver whose parseWebhook() the WebhookIngressTest fully
 * controls: it returns whatever NormalizedEvent has been queued via next(), or
 * throws WebhookSignatureException when failSignature() is armed, or returns null
 * (ignore) when nothing is queued. The other primitives echo deterministically so
 * a real payment row can be initiated against it first.
 */
final class WebhookDriver implements GatewayDriver
{
    private ?NormalizedEvent $next = null;

    private bool $failSignature = false;

    /** @var list<string> Raw bodies parseWebhook() was asked to parse. */
    public array $parsed = [];

    public function next(NormalizedEvent $event): self
    {
        $this->next = $event;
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
        return 'webhookery';
    }

    public function supports(Capability $capability): bool
    {
        return true;
    }

    public function createIntent(FlowContext $ctx): GatewayResponse
    {
        return new GatewayResponse(
            gatewayReference: 'pi_wh_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::Processing,
            raw: ['wh' => true],
        );
    }

    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        return new GatewayResponse(status: PaymentStatus::Processing, raw: ['wh' => true]);
    }

    public function authorize(FlowContext $ctx): GatewayResponse
    {
        return new GatewayResponse(
            gatewayReference: 'pi_wh_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::RequiresCapture,
            amountAuthorized: $ctx->amount,
            raw: ['wh' => true],
        );
    }

    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Succeeded, amountCaptured: $amount, raw: ['wh' => true]);
    }

    public function void(string $gatewayReference): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Canceled, raw: ['wh' => true]);
    }

    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Refunded, amountRefunded: $amount, raw: ['wh' => true]);
    }

    public function retrieve(string $gatewayReference): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Succeeded, raw: ['wh' => true]);
    }

    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        $this->parsed[] = $payload;

        if ($this->failSignature) {
            throw new WebhookSignatureException('bad signature (test)');
        }

        return $this->next;
    }
}
