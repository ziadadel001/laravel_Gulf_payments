<?php

declare(strict_types=1);

namespace Gulf\Payments\Testing;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Enums\ActionType;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\PaymentDeclinedException;

/**
 * A network-free driver backing Payments::fake(). It returns deterministic,
 * successful responses for every primitive so a full flow (and the manager
 * operations) can run end-to-end without touching a real gateway.
 *
 * Each primitive can be PROGRAMMED with an explicit GatewayResponse or a Closure
 * (throwing, e.g. a PaymentDeclinedException, to exercise the decline path).
 */
final class FakeGatewayDriver implements GatewayDriver
{
    /**
     * Programmed responses per primitive: a GatewayResponse or a
     * callable(FlowContext|string, ?Money): GatewayResponse.
     *
     * @var array<string, GatewayResponse|callable>
     */
    private array $programmed = [];

    /**
     * A saved payment-method reference echoed back on createIntent so a
     * deposit_balance deposit records it (raw 'payment_method').
     */
    private ?string $savedPaymentMethod = 'pm_fake_saved';

    /**
     * An optional fixture-driven webhook parser (Wave 4, Testing\DriverConformanceTest).
     * Unprogrammed, parseWebhook() keeps its original behaviour (always null) —
     * this is purely additive so conformance-kit self-tests can exercise the
     * determinism / reference-round-trip assertions against this driver without
     * a real gateway.
     *
     * @var (callable(string, array<string, mixed>): ?NormalizedEvent)|null
     */
    private $webhookParser = null;

    public function name(): string
    {
        return 'fake';
    }

    public function supports(Capability $capability): bool
    {
        return true;
    }

    /**
     * Program a primitive's response. $response may be a GatewayResponse or a
     * callable that receives the primitive's arguments and returns one (or
     * throws to exercise the failure path).
     */
    public function program(string $primitive, GatewayResponse|callable $response): self
    {
        $this->programmed[$primitive] = $response;

        return $this;
    }

    public function withSavedPaymentMethod(?string $paymentMethod): self
    {
        $this->savedPaymentMethod = $paymentMethod;

        return $this;
    }

    /**
     * Program parseWebhook() with a fixture-driven resolver (Wave 4). Used by
     * Testing\DriverConformanceTest's Fake conformance self-test only — real
     * app tests keep relying on the default null (irrelevant/no event).
     *
     * @param  callable(string, array<string, mixed>): ?NormalizedEvent  $parser
     */
    public function programWebhook(callable $parser): self
    {
        $this->webhookParser = $parser;

        return $this;
    }

    /**
     * Preset: the next createIntent hard-declines with a PaymentDeclinedException
     * ('card_declined'), to exercise the decline path without touching a gateway.
     */
    public function declinedCard(): self
    {
        return $this->program('createIntent', static function (): GatewayResponse {
            throw new PaymentDeclinedException('card_declined', declineCode: 'card_declined');
        });
    }

    /**
     * Preset: the next createIntent returns a RequiresAction response carrying a
     * client-confirm next-action (the 3DS/SCA path), so a consumer can assert on
     * requiresAction()/clientSecret().
     */
    public function requiresAction3ds(string $clientSecret = 'pi_secret'): self
    {
        return $this->program('createIntent', static fn (FlowContext $ctx): GatewayResponse => new GatewayResponse(
            gatewayReference: 'pi_fake_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::RequiresAction,
            action: new RedirectAction(
                url: '',
                clientSecret: $clientSecret,
                type: ActionType::ClientConfirm,
            ),
            raw: ['fake' => true, 'requires_action' => true],
        ));
    }

    public function createIntent(FlowContext $ctx): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('createIntent', $ctx)) {
            return $programmed;
        }

        $raw = ['fake' => true];

        // Only echo a saved payment-method ref when the intent asked to save it
        // off-session (a deposit_balance deposit) — a plain pay-now does not.
        $savingOffSession = $ctx->offSession === true
            || ($ctx->gatewayOptions['setup_future_usage'] ?? null) === 'off_session';

        if ($savingOffSession && $this->savedPaymentMethod !== null) {
            $raw['payment_method'] = $this->savedPaymentMethod;
        }

        return new GatewayResponse(
            gatewayReference: 'pi_fake_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::Succeeded,
            amountCaptured: $ctx->amount,
            raw: $raw,
        );
    }

    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('createCheckoutSession', $ctx)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: 'cs_fake_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::Processing,
            action: new RedirectAction(url: 'https://fake.test/checkout'),
            raw: ['fake' => true],
        );
    }

    public function authorize(FlowContext $ctx): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('authorize', $ctx)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: 'pi_fake_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::RequiresCapture,
            amountAuthorized: $ctx->amount,
            raw: ['fake' => true],
        );
    }

    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('capture', $gatewayReference, $amount)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Succeeded,
            amountCaptured: $amount,
            raw: ['fake' => true],
        );
    }

    public function void(string $gatewayReference): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('void', $gatewayReference)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Canceled,
            raw: ['fake' => true],
        );
    }

    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('refund', $gatewayReference, $amount)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Refunded,
            amountRefunded: $amount,
            raw: ['fake' => true],
        );
    }

    public function retrieve(string $gatewayReference): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('retrieve', $gatewayReference)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Succeeded,
            raw: ['fake' => true],
        );
    }

    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        if ($this->webhookParser === null) {
            return null;
        }

        return ($this->webhookParser)($payload, $headers);
    }

    /**
     * Resolve a programmed response for $primitive, invoking a callable form with
     * the given arguments. Returns null when nothing is programmed.
     */
    private function resolveProgrammed(string $primitive, mixed ...$args): ?GatewayResponse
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
