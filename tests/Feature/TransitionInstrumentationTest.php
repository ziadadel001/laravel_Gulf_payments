<?php

declare(strict_types=1);

use Gulf\Payments\Contracts\Metrics;
use Gulf\Payments\Contracts\PaymentRepository;
use Gulf\Payments\Data\FlowResult;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\FlowResultType;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\PaymentTransitionRejected;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\State\PaymentStateMachine;
use Gulf\Payments\State\PaymentTransitioner;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The PaymentTransitioner instrumentation: a dropped transition (stale/illegal)
 * emits PaymentTransitionRejected and bumps the 'rejected' counter; an applied
 * transition bumps the 'applied' counter. Instrumentation never changes the
 * existing drop → false / apply → true contract.
 */

/**
 * @param  array<string, mixed>  $attributes
 */
function transitionRow(array $attributes): Payment
{
    return Payment::query()->create(array_merge([
        'uuid' => (string) Str::orderedUuid(),
        'flow' => 'pay_now',
        'gateway' => 'prog',
        'strategy' => 'payment_intent',
        'status' => PaymentStatus::Processing,
        'currency' => 'USD',
        'amount_authorized' => 0,
        'amount_captured' => 0,
        'amount_refunded' => 0,
    ], $attributes));
}

/**
 * A counting Metrics spy.
 */
function countingMetrics(): Metrics
{
    return new class implements Metrics
    {
        /** @var array<string, int> */
        public array $counts = [];

        public function increment(string $name, int $by = 1, array $tags = []): void
        {
            $this->counts[$name] = ($this->counts[$name] ?? 0) + $by;
        }

        public function gauge(string $name, float $value, array $tags = []): void {}

        public function timing(string $name, float $ms, array $tags = []): void {}
    };
}

it('emits PaymentTransitionRejected(illegal) and no advance for an illegal transition', function (): void {
    $rejected = [];
    $this->app->make('events')->listen(
        PaymentTransitionRejected::class,
        function (PaymentTransitionRejected $e) use (&$rejected): void {
            $rejected[] = $e->reason;
        },
    );

    // Canceled is terminal → any move is illegal.
    $record = transitionRow(['status' => PaymentStatus::Canceled]);

    $transitioner = app(PaymentTransitioner::class);

    $applied = $transitioner->applyResult(
        $record,
        new FlowResult(type: FlowResultType::Completed, status: PaymentStatus::Succeeded),
        isInitiation: false,
    );

    expect($applied)->toBeFalse()
        ->and($rejected)->toBe(['illegal'])
        ->and($record->fresh()->status())->toBe(PaymentStatus::Canceled);
});

it('emits PaymentTransitionRejected(stale) for an out-of-order event', function (): void {
    $rejected = [];
    $this->app->make('events')->listen(
        PaymentTransitionRejected::class,
        function (PaymentTransitionRejected $e) use (&$rejected): void {
            $rejected[] = $e->reason;
        },
    );

    $record = transitionRow([
        'status' => PaymentStatus::Processing,
        'last_event_at' => Carbon::now(),
    ]);

    $transitioner = app(PaymentTransitioner::class);

    $stale = new NormalizedEvent(
        eventId: 'evt_old',
        type: 'payment_intent.processing',
        gatewayReference: 'pi_x',
        status: PaymentStatus::Succeeded,
        occurredAt: Carbon::now()->subHour(),
        amountCaptured: Money::of('10.00', 'USD'),
    );

    $applied = $transitioner->applyEvent($record, $stale);

    expect($applied)->toBeFalse()
        ->and($rejected)->toBe(['stale']);
});

it('bumps the applied counter on a successful transition and the rejected counter on a drop', function (): void {
    $metrics = countingMetrics();

    $transitioner = new PaymentTransitioner(
        app(PaymentStateMachine::class),
        app(PaymentRepository::class),
        app('events'),
        null,
        $metrics,
    );

    // Applied: Processing → Succeeded is legal.
    $ok = transitionRow(['status' => PaymentStatus::Processing]);
    $transitioner->applyResult(
        $ok,
        new FlowResult(type: FlowResultType::Completed, status: PaymentStatus::Succeeded),
        isInitiation: false,
    );

    // Rejected: Failed is terminal → illegal move.
    $bad = transitionRow(['status' => PaymentStatus::Failed]);
    $transitioner->applyResult(
        $bad,
        new FlowResult(type: FlowResultType::Completed, status: PaymentStatus::Succeeded),
        isInitiation: false,
    );

    expect($metrics->counts['payments.transition.applied'] ?? 0)->toBe(1)
        ->and($metrics->counts['payments.transition.rejected'] ?? 0)->toBe(1);
});
