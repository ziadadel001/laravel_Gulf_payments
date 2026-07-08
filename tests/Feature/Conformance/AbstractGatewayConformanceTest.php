<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Feature\Conformance;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Gateways\AbstractGateway;
use Gulf\Payments\Testing\DriverConformanceTest;

/**
 * Proves the OTHER half of test_supports_honesty() that neither the Stripe
 * nor the Fake conformance class exercises: BOTH of them currently support()
 * everything they are probed for, so disclaimedCapabilities() is legitimately
 * empty in both — the "invoking a disclaimed capability must throw
 * UnsupportedCapability" branch never actually runs against a real driver.
 *
 * This class closes that gap using Opus's AbstractGateway (Wave 4 anchor):
 * a minimal in-file concrete subclass that CLAIMS CreateIntent + Webhooks and
 * explicitly DISCLAIMS Void (leaving AbstractGateway's capability-gated
 * default in place, which throws UnsupportedCapability::for() per its own
 * contract). This is a self-test of the conformance kit itself, not a
 * replacement for AbstractGateway's own unit tests.
 */
final class AbstractGatewayConformanceTest extends DriverConformanceTest
{
    protected function makeDriver(): GatewayDriver
    {
        return new class extends AbstractGateway
        {
            public function name(): string
            {
                return 'minimal';
            }

            public function supports(Capability $capability): bool
            {
                // Claims CreateIntent + Webhooks; disclaims everything else,
                // notably Void — left as AbstractGateway's own gated default.
                return match ($capability) {
                    Capability::CreateIntent, Capability::Webhooks => true,
                    default => false,
                };
            }

            public function createIntent(FlowContext $ctx): GatewayResponse
            {
                $this->requireCapability(Capability::CreateIntent);

                return new GatewayResponse(
                    gatewayReference: 'pi_min_'.substr(md5($ctx->idempotencyKey), 0, 12),
                    status: PaymentStatus::Succeeded,
                    amountCaptured: $ctx->amount,
                    raw: ['minimal' => true],
                );
            }

            public function retrieve(string $gatewayReference): GatewayResponse
            {
                return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Succeeded, raw: ['minimal' => true]);
            }

            public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
            {
                $this->requireCapability(Capability::Webhooks);

                $decoded = json_decode($payload, true);

                if (! is_array($decoded) || ! isset($decoded['event_id'], $decoded['reference'], $decoded['status'])) {
                    return null;
                }

                return new NormalizedEvent(
                    eventId: (string) $decoded['event_id'],
                    type: 'minimal.event',
                    gatewayReference: (string) $decoded['reference'],
                    status: PaymentStatus::from((string) $decoded['status']),
                    occurredAt: new \DateTimeImmutable('@1700000000'),
                );
            }
        };
    }

    protected function capabilityProbes(): array
    {
        return [
            'CreateIntent' => fn (GatewayDriver $driver) => $driver->createIntent($this->context('probe-create-intent')),
            'Void' => fn (GatewayDriver $driver) => $driver->void('pi_minimal_probe'),
        ];
    }

    protected function disclaimedCapabilities(): array
    {
        // The minimal driver above claims ONLY CreateIntent + Webhooks —
        // Void is left disclaimed (AbstractGateway's default throws).
        return ['Void'];
    }

    protected function statusFixtures(): array
    {
        return [
            ['native' => 'succeeded', 'expected' => PaymentStatus::Succeeded],
            ['native' => 'processing', 'expected' => PaymentStatus::Processing],
        ];
    }

    protected function mapNativeStatus(mixed $native): PaymentStatus
    {
        return match ($native) {
            'succeeded' => PaymentStatus::Succeeded,
            'processing' => PaymentStatus::Processing,
            default => throw UnmappedGatewayStatus::for('minimal', (string) $native),
        };
    }

    protected function unknownNativeStatus(): mixed
    {
        return 'not_a_real_status';
    }

    protected function determinismFixtures(): array
    {
        return [
            [
                'payload' => (string) json_encode([
                    'event_id' => 'evt_minimal_determinism_1',
                    'reference' => 'pi_minimal_determinism',
                    'status' => 'succeeded',
                ]),
                'headers' => [],
            ],
        ];
    }

    protected function webhookFixtures(): array
    {
        return [
            [
                'initiator' => 'createIntent',
                'context' => $this->context('conformance-roundtrip-minimal'),
                'payload' => fn (string $ref): string => (string) json_encode([
                    'event_id' => 'evt_'.substr(md5($ref), 0, 12),
                    'reference' => $ref,
                    'status' => 'succeeded',
                ]),
            ],
        ];
    }

    private function context(string $idempotencyKey): FlowContext
    {
        return new FlowContext(
            amount: Money::of('10.00', 'USD'),
            idempotencyKey: $idempotencyKey,
        );
    }
}
