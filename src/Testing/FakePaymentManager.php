<?php

declare(strict_types=1);

namespace Gulf\Payments\Testing;

use Carbon\CarbonImmutable;
use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\PaymentRepository;
use Gulf\Payments\Data\Money;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\PaymentManager;
use Gulf\Payments\PendingPayment;
use Gulf\Payments\PendingPaymentBuilder;
use Gulf\Payments\State\PaymentTransitioner;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use PHPUnit\Framework\Assert;

/**
 * The Payments::fake() backing: a drop-in PaymentManager that records what an app
 * initiated / captured / refunded / settled, and exposes assertions.
 *
 * It is NOT a null object — it runs the SAME fluent builder + flow strategies +
 * state machine against a network-free FakeGatewayDriver, so a full flow (and the
 * manager operations) execute end-to-end and persist real ledger rows. This keeps
 * assertions meaningful: onSucceeded/onCapture sugar fires, the row status
 * advances, and Payments::assertCaptured($uuid) reflects a real transition.
 *
 * PaymentManager::fake() rebinds the container's PaymentManager binding to an
 * instance of this class, so `Payments::flow(...)` transparently runs against it.
 */
final class FakePaymentManager extends PaymentManager
{
    private readonly GatewayManager $fakeGateways;

    private readonly PaymentRepository $fakeRepository;

    /**
     * The single fake driver every gateway resolves to under the fake.
     */
    private FakeGatewayDriver $driver;

    /**
     * Recorded initiations: [flow, strategy, gateway, uuid, status, amount_minor, currency].
     *
     * @var list<array<string, mixed>>
     */
    private array $initiated = [];

    /**
     * Recorded manager operations, keyed by kind (capture/void/refund/settle).
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $operations = [
        'capture' => [],
        'void' => [],
        'refund' => [],
        'settle' => [],
        'subscription' => [],
    ];

    private readonly ConfigRepository $fakeConfig;

    public function __construct(
        Container $container,
        ConfigRepository $config,
        GatewayManager $gateways,
        PaymentRepository $repository,
        PaymentTransitioner $transitioner,
        Dispatcher $events,
    ) {
        parent::__construct($container, $config, $gateways, $repository, $transitioner, $events);

        $this->fakeGateways = $gateways;
        $this->fakeRepository = $repository;
        $this->fakeConfig = $config;
        $this->driver = new FakeGatewayDriver;
    }

    /**
     * The programmable fake driver every gateway resolves to. Program it to
     * exercise declines / next-actions, e.g.:
     *   Payments::fake()->driver()->program('createIntent', fn () => throw ...);
     */
    public function driver(): FakeGatewayDriver
    {
        return $this->driver;
    }

    /**
     * Advance the frozen "now" by the given offset (via CarbonImmutable's test
     * clock), so a test can cross a hold's expires_at or a balance's
     * balance_due_at without real waiting. Additive helper; returns $this for
     * chaining. Passing all-zero re-freezes now() at the current instant.
     */
    public function travel(int $days = 0, int $hours = 0, int $minutes = 0): self
    {
        CarbonImmutable::setTestNow(
            CarbonImmutable::now()
                ->addDays($days)
                ->addHours($hours)
                ->addMinutes($minutes),
        );

        return $this;
    }

    public function executeBuilder(PendingPaymentBuilder $builder): PendingPayment
    {
        $this->bindFakeDriver($builder->gatewayOverride() ?? ($builder->flowConfig()['gateway'] ?? null));

        $pending = parent::executeBuilder($builder);

        $this->initiated[] = [
            'flow' => $builder->flowName(),
            'strategy' => $builder->flowConfig()['strategy'] ?? null,
            'gateway' => $pending->payment()->gateway(),
            'uuid' => $pending->payment()->uuid(),
            'status' => $pending->status(),
            'amount_minor' => $builder->amount()?->minorUnits(),
            'currency' => $builder->amount()?->currency(),
        ];

        return $pending;
    }

    public function capture(string $uuid, ?Money $amount = null): PendingPayment
    {
        $this->bindFakeDriverForRecord($uuid);

        $pending = parent::capture($uuid, $amount);

        $this->operations['capture'][] = ['uuid' => $uuid, 'amount_minor' => $amount?->minorUnits()];

        return $pending;
    }

    public function void(string $uuid): PendingPayment
    {
        $this->bindFakeDriverForRecord($uuid);

        $pending = parent::void($uuid);

        $this->operations['void'][] = ['uuid' => $uuid];

        return $pending;
    }

    public function refund(string $uuid, ?Money $amount = null, ?string $reason = null): PendingPayment
    {
        $this->bindFakeDriverForRecord($uuid);

        $pending = parent::refund($uuid, $amount, $reason);

        $this->operations['refund'][] = ['uuid' => $uuid, 'amount_minor' => $amount?->minorUnits(), 'reason' => $reason];

        return $pending;
    }

    public function chargeSubscription(string $uuid, string $cause = 'manual'): PendingPayment
    {
        // A subscription uuid is not a payment uuid, so bind the fake driver for
        // every configured gateway to guarantee the renewal resolves the fake.
        foreach (array_keys((array) $this->fakeConfig->get('payments.gateways', [])) as $gateway) {
            $this->bindFakeDriver((string) $gateway);
        }

        $pending = parent::chargeSubscription($uuid, $cause);

        $this->operations['subscription'][] = ['uuid' => $uuid, 'cause' => $cause];

        return $pending;
    }

    public function settleBalance(string $uuid, string $cause = 'manual'): PendingPayment
    {
        $this->bindFakeDriverForRecord($uuid);

        $pending = parent::settleBalance($uuid, $cause);

        $this->operations['settle'][] = ['uuid' => $uuid];

        return $pending;
    }

    // --- Assertions ----------------------------------------------------------

    /**
     * Assert at least one payment was initiated, optionally for a given flow name.
     */
    public function assertInitiated(?string $flow = null): void
    {
        $matches = $flow === null
            ? $this->initiated
            : array_filter($this->initiated, static fn (array $i): bool => $i['flow'] === $flow);

        Assert::assertNotEmpty(
            $matches,
            $flow === null
                ? 'Expected a payment to have been initiated, but none were.'
                : "Expected a payment on flow [{$flow}] to have been initiated, but none were.",
        );
    }

    /**
     * Assert a capture happened, optionally for a specific payment uuid.
     */
    public function assertCaptured(?string $uuid = null): void
    {
        $this->assertOperation('capture', $uuid, 'captured');
    }

    public function assertVoided(?string $uuid = null): void
    {
        $this->assertOperation('void', $uuid, 'voided');
    }

    public function assertRefunded(?string $uuid = null): void
    {
        $this->assertOperation('refund', $uuid, 'refunded');
    }

    public function assertBalanceSettled(?string $uuid = null): void
    {
        $this->assertOperation('settle', $uuid, 'settled');
    }

    /**
     * Assert a subscription renewal was charged, optionally for a subscription uuid.
     */
    public function assertSubscriptionCharged(?string $uuid = null): void
    {
        $this->assertOperation('subscription', $uuid, 'charged as a subscription renewal');
    }

    /**
     * Assert nothing was ever charged (no initiation and no capture/settle).
     */
    public function assertNothingCharged(): void
    {
        Assert::assertEmpty($this->initiated, 'Expected nothing to be charged, but a payment was initiated.');
        Assert::assertEmpty($this->operations['capture'], 'Expected nothing to be charged, but a capture occurred.');
        Assert::assertEmpty($this->operations['settle'], 'Expected nothing to be charged, but a balance was settled.');
    }

    /**
     * The recorded initiations (diagnostics / custom assertions).
     *
     * @return list<array<string, mixed>>
     */
    public function recordedInitiations(): array
    {
        return $this->initiated;
    }

    private function assertOperation(string $kind, ?string $uuid, string $verb): void
    {
        $recorded = $this->operations[$kind] ?? [];

        $matches = $uuid === null
            ? $recorded
            : array_filter($recorded, static fn (array $op): bool => ($op['uuid'] ?? null) === $uuid);

        Assert::assertNotEmpty(
            $matches,
            $uuid === null
                ? "Expected a payment to have been {$verb}, but none were."
                : "Expected payment [{$uuid}] to have been {$verb}, but it was not.",
        );
    }

    /**
     * Register the fake driver for $gateway so parent operations resolve it
     * instead of a real gateway. Idempotent (last-wins).
     */
    private function bindFakeDriver(?string $gateway): void
    {
        if (! is_string($gateway) || $gateway === '') {
            return;
        }

        $driver = $this->driver;

        $this->fakeGateways->extend($gateway, static fn (): GatewayDriver => $driver);
    }

    /**
     * Bind the fake driver for a persisted record's gateway ahead of a manager
     * operation on it, so the operation resolves the fake instead of a real
     * gateway.
     */
    private function bindFakeDriverForRecord(string $uuid): void
    {
        $record = $this->fakeRepository->findByUuid($uuid);

        if ($record !== null) {
            $this->bindFakeDriver($record->gateway());
        }
    }
}
