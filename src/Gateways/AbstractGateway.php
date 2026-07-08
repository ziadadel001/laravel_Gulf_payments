<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Gateways\Concerns\ConvertsMoney;
use Gulf\Payments\Gateways\Concerns\ForwardsIdempotency;
use Gulf\Payments\Gateways\Concerns\SendsHttpRequests;

/**
 * A non-final base a NEW driver can extend to become a valid GatewayDriver with
 * just name(), supports(), and the mapped primitives it actually implements
 * (Wave 4 multi-gateway anchor). StripeGateway is deliberately NOT required to
 * extend it — it stays a hand-rolled `implements GatewayDriver` (backward-
 * compatible); this base exists so a regional PSP (Tap / PayTabs / Moyasar,
 * PayPal) is "one class" instead of re-deriving HTTP/retry/minor-unit/idempotency
 * plumbing.
 *
 * CAPABILITY-GATED DEFAULTS: every primitive ships a default that first calls
 * requireCapability(): if supports() returns FALSE for the matching capability it
 * throws UnsupportedCapability::for(name, capability) (the honesty contract the
 * conformance kit enforces — a disclaimed primitive MUST throw). If the driver
 * CLAIMS the capability but did not override the primitive, the default throws a
 * LogicException (a clear "you must implement this" developer error, never a
 * silent success). A driver therefore implements only the primitives it supports.
 *
 * Reusable plumbing is mixed in via the Concerns traits: SendsHttpRequests
 * (Laravel Http client with the retryable 5xx/429/transport -> GatewayUnavailable
 * split), ConvertsMoney (brick/money minor units incl. 3-decimal KWD/BHD/OMR +
 * zero-decimal JPY), ForwardsIdempotency (attach a key only when non-empty).
 */
abstract class AbstractGateway implements GatewayDriver
{
    use ConvertsMoney;
    use ForwardsIdempotency;
    use SendsHttpRequests;

    /** The driver machine name, e.g. "tap". */
    abstract public function name(): string;

    /** Honest per-capability support; the gate below reads exactly this. */
    abstract public function supports(Capability $capability): bool;

    public function createIntent(FlowContext $ctx): GatewayResponse
    {
        $this->requireCapability(Capability::CreateIntent);

        throw $this->unimplemented('createIntent', Capability::CreateIntent);
    }

    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        $this->requireCapability(Capability::HostedCheckout);

        throw $this->unimplemented('createCheckoutSession', Capability::HostedCheckout);
    }

    public function authorize(FlowContext $ctx): GatewayResponse
    {
        $this->requireCapability(Capability::Authorize);

        throw $this->unimplemented('authorize', Capability::Authorize);
    }

    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        $this->requireCapability(Capability::Capture);

        throw $this->unimplemented('capture', Capability::Capture);
    }

    public function void(string $gatewayReference): GatewayResponse
    {
        $this->requireCapability(Capability::Void);

        throw $this->unimplemented('void', Capability::Void);
    }

    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        $this->requireCapability(Capability::Refund);

        throw $this->unimplemented('refund', Capability::Refund);
    }

    /**
     * retrieve() is a reconciliation primitive with no matching Capability case
     * (the enum has none) — it is not capability-gated. A driver that can poll
     * the gateway MUST override it; the default is a clear developer error.
     */
    public function retrieve(string $gatewayReference): GatewayResponse
    {
        throw new \LogicException(sprintf(
            'Driver [%s] does not implement retrieve(); override it to support reconciliation/polling.',
            $this->name(),
        ));
    }

    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        $this->requireCapability(Capability::Webhooks);

        throw $this->unimplemented('parseWebhook', Capability::Webhooks);
    }

    /**
     * Guard: throw UnsupportedCapability when the driver disclaims $capability.
     * Call this at the top of every overridden primitive too, so a mis-declared
     * driver fails loudly rather than half-acting.
     */
    protected function requireCapability(Capability $capability): void
    {
        if (! $this->supports($capability)) {
            throw UnsupportedCapability::for($this->name(), $capability);
        }
    }

    /**
     * The "you claim it but didn't build it" error: reached only when supports()
     * returned TRUE for $capability yet the driver left the default primitive in
     * place. Distinct from UnsupportedCapability (an honest disclaim).
     */
    protected function unimplemented(string $primitive, Capability $capability): \LogicException
    {
        return new \LogicException(sprintf(
            'Driver [%s] reports supporting %s but does not implement %s(); override it.',
            $this->name(),
            $capability->name,
            $primitive,
        ));
    }
}
