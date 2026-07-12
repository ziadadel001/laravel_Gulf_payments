<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Feature\Conformance;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Data\ConnectAccountRequest;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\RefundRequest;
use Gulf\Payments\Data\TransferRequest;
use Gulf\Payments\Enums\AccountType;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Enums\RefundReason;
use Gulf\Payments\Enums\RefundStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Testing\DriverConformanceTest;
use Gulf\Payments\Testing\FakeGatewayDriver;

/**
 * Proves Testing\DriverConformanceTest itself: FakeGatewayDriver is entirely
 * network-free and self-contained, so this is the Wave-4 SELF-VERIFY run the
 * brief calls for (WAVE4_BRIEF.md item A) — it does not depend on Opus's
 * follow-up #1 parser fix landing. See StripeGatewayConformanceTest for the
 * real-driver run, which DOES depend on that fix for the round-trip assertion.
 *
 * FakeGatewayDriver has no native gateway vocabulary to map statuses FROM (it
 * already speaks PaymentStatus everywhere) and parseWebhook() is null unless
 * programmed (Testing\FakeGatewayDriver::programWebhook(), added in this
 * wave purely for this kit). This test supplies a tiny, self-contained JSON
 * webhook fixture format + a matching mapNativeStatus() purely to exercise
 * the kit's assertion machinery end-to-end.
 */
final class FakeGatewayConformanceTest extends DriverConformanceTest
{
    protected function makeDriver(): GatewayDriver
    {
        $driver = new FakeGatewayDriver;

        $driver->programWebhook(function (string $payload, array $headers): ?NormalizedEvent {
            $decoded = json_decode($payload, true);

            if (! is_array($decoded) || ! isset($decoded['event_id'], $decoded['reference'], $decoded['status'])) {
                return null;
            }

            return new NormalizedEvent(
                eventId: (string) $decoded['event_id'],
                type: 'fake.event',
                gatewayReference: (string) $decoded['reference'],
                status: PaymentStatus::from((string) $decoded['status']),
                occurredAt: new \DateTimeImmutable('@1700000000'),
            );
        });

        return $driver;
    }

    protected function capabilityProbes(): array
    {
        return [
            'CreateIntent' => fn (GatewayDriver $driver) => $driver->createIntent($this->context('probe-create-intent')),
            'HostedCheckout' => fn (GatewayDriver $driver) => $driver->createCheckoutSession($this->context('probe-checkout')),
            'Authorize' => fn (GatewayDriver $driver) => $driver->authorize($this->context('probe-authorize')),
            'Capture' => fn (GatewayDriver $driver) => $driver->capture('pi_fake_probe'),
            'Void' => fn (GatewayDriver $driver) => $driver->void('pi_fake_probe'),
            'Refund' => fn (GatewayDriver $driver) => $driver->refund('pi_fake_probe'),
            'ConnectedAccounts' => fn (GatewayDriver $driver) => $driver->createAccount(new ConnectAccountRequest(type: AccountType::Express)),
            // v2.1 (MF-7, D6-3 fold-in): the fake speaks the full Wave-5 money-
            // movement surface, so both capabilities get a direct primitive probe.
            'Transfers' => fn (GatewayDriver $driver) => $driver->createTransfer(new TransferRequest(
                amount: Money::ofMinor(9000, 'USD'),
                currency: 'USD',
                destinationAccount: 'acct_fake_conformance_1',
            )),
            'Payouts' => fn (GatewayDriver $driver) => $driver->createPayout('acct_fake_conformance_1', Money::ofMinor(9000, 'USD')),
        ];
    }

    protected function disclaimedCapabilities(): array
    {
        // FakeGatewayDriver::supports() is unconditionally true — it disclaims
        // nothing, so there is no capability to prove throws here.
        return [];
    }

    protected function statusFixtures(): array
    {
        return [
            ['native' => 'succeeded', 'expected' => PaymentStatus::Succeeded],
            ['native' => 'processing', 'expected' => PaymentStatus::Processing],
            ['native' => 'requires_capture', 'expected' => PaymentStatus::RequiresCapture],
            ['native' => 'canceled', 'expected' => PaymentStatus::Canceled],
        ];
    }

    protected function mapNativeStatus(mixed $native): PaymentStatus
    {
        return match ($native) {
            'succeeded' => PaymentStatus::Succeeded,
            'processing' => PaymentStatus::Processing,
            'requires_capture' => PaymentStatus::RequiresCapture,
            'canceled' => PaymentStatus::Canceled,
            default => throw UnmappedGatewayStatus::for('fake', (string) $native),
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
                    'event_id' => 'evt_determinism_1',
                    'reference' => 'pi_fake_determinism',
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
                'context' => $this->context('conformance-roundtrip-intent'),
                'payload' => fn (string $ref): string => (string) json_encode([
                    'event_id' => 'evt_'.substr(md5($ref), 0, 12),
                    'reference' => $ref,
                    'status' => 'succeeded',
                ]),
            ],
            [
                'initiator' => 'createCheckoutSession',
                'context' => $this->context('conformance-roundtrip-checkout'),
                'payload' => fn (string $ref): string => (string) json_encode([
                    'event_id' => 'evt_'.substr(md5($ref), 0, 12),
                    'reference' => $ref,
                    'status' => 'processing',
                ]),
            ],
        ];
    }

    protected function refundRoundTripFixtures(): array
    {
        return [
            [
                'request' => new RefundRequest(
                    paymentIntentReference: 'pi_fake_refund_roundtrip',
                    amount: Money::ofMinor(2500, 'USD'),
                    reason: RefundReason::RequestedByCustomer,
                    idempotencyKey: 'refund-roundtrip-fake',
                ),
                'expectedStatus' => RefundStatus::Succeeded,
                'expectedGatewayReference' => 'pi_fake_refund_roundtrip',
            ],
        ];
    }

    protected function setupIntentRoundTripFixtures(): array
    {
        // createSetupIntent() produces seti_fake_<hash>; the fake's programmed
        // webhook parser keys on the payload's 'reference' — so a setup_intent
        // event built from that seti_ round-trips back to the SAME reference.
        return [
            [
                'context' => $this->context('conformance-roundtrip-seti'),
                'payload' => fn (string $ref): string => (string) json_encode([
                    'event_id' => 'evt_seti_'.substr(md5($ref), 0, 12),
                    'reference' => $ref,
                    'status' => 'succeeded',
                ]),
            ],
        ];
    }

    protected function connectWebhookFixtures(): array
    {
        // The fake's default parseConnectWebhook() lifts connectedAccountId from
        // the payload's top-level 'account'.
        return [
            [
                'payload' => (string) json_encode([
                    'id' => 'evt_connect_fake_1',
                    'type' => 'account.updated',
                    'account' => 'acct_fake_conformance_1',
                    'data' => ['object' => ['id' => 'acct_fake_conformance_1', 'object' => 'account', 'charges_enabled' => true, 'payouts_enabled' => true]],
                ]),
                'headers' => [],
                'expectedAccount' => 'acct_fake_conformance_1',
            ],
        ];
    }

    protected function moneyMovementWebhookFixtures(): array
    {
        // createTransfer() mints tr_fake_<hash>; the fake's programmed webhook
        // parser keys on the payload's 'reference' — so a transfer event built from
        // that tr_ round-trips back to the SAME reference (the money-movement leg of
        // the Wave-5 side branch, self-contained like the seti_ round-trip above).
        return [
            [
                'initiate' => fn (GatewayDriver $driver): GatewayResponse => $driver->createTransfer(new TransferRequest(
                    amount: Money::ofMinor(9000, 'USD'),
                    currency: 'USD',
                    destinationAccount: 'acct_fake_conformance_1',
                    transferGroup: 'grp_fake',
                )),
                'payload' => fn (string $ref): string => (string) json_encode([
                    'event_id' => 'evt_tr_'.substr(md5($ref), 0, 12),
                    'reference' => $ref,
                    'status' => 'processing',
                ]),
            ],
        ];
    }

    protected function observeScopedOp(): ?\Closure
    {
        // retrieve() consumes the one-shot scope and records it into
        // FakeGatewayDriver::$lastScopedAccount — so the kit can assert the op
        // observed the armed scope, then observed null (cleared) on the next call.
        return function (GatewayDriver $driver): ?string {
            $driver->retrieve('pi_fake_scope_probe');

            return $driver instanceof FakeGatewayDriver ? $driver->lastScopedAccount : null;
        };
    }

    private function context(string $idempotencyKey): FlowContext
    {
        return new FlowContext(
            amount: Money::of('10.00', 'USD'),
            idempotencyKey: $idempotencyKey,
        );
    }
}
