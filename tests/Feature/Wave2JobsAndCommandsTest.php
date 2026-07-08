<?php

declare(strict_types=1);

use Gulf\Payments\Console\Commands\BackfillRefundsCommand;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\DisputeEvidenceDue;
use Gulf\Payments\Jobs\RemindDisputeEvidence;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentDispute;
use Gulf\Payments\Models\PaymentRefund;
use Gulf\Payments\Models\WebhookEvent;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Illuminate\Support\Str;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * WAVE 2 items G (payments:backfill-refunds) and H (RemindDisputeEvidence
 * sweep). Neither command/job is registered by the shared provider in this
 * wave (see integratorNotes) — both are constructed and run directly,
 * mirroring DoctorCommandTest's pattern for the command and
 * ScheduledJobsTest's pattern (`$this->app->call([...])`) for the job.
 */

/**
 * @param  array<string, mixed>  $options
 * @return array{exitCode: int, output: string}
 */
function runBackfillRefundsCommand(array $options = []): array
{
    $command = new BackfillRefundsCommand;
    $command->setLaravel(app());

    $input = new ArrayInput($options);
    $output = new BufferedOutput;

    $exitCode = $command->run($input, $output);

    return ['exitCode' => $exitCode, 'output' => $output->fetch()];
}

function makeWave2Payment(string $reference): Payment
{
    return Payment::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'idempotency_key' => 'backfill-'.$reference,
        'flow' => 'pay_now',
        'gateway' => 'stripe',
        'strategy' => 'payment_intent',
        'gateway_reference' => $reference,
        'status' => PaymentStatus::Succeeded,
        'currency' => 'USD',
        'amount_authorized' => 0,
        'amount_captured' => 4000,
        'amount_refunded' => 4000,
    ]);
}

// --- Item G: payments:backfill-refunds --------------------------------------

it('item G: backfills PaymentRefund rows from retained charge.refunded payloads when refunds is enabled', function (): void {
    loadPaymentModule('refunds');

    $payment = makeWave2Payment('pi_backfill_1');

    WebhookEvent::query()->create([
        'event_id' => 'evt_backfill_1',
        'gateway' => 'stripe',
        'type' => 'charge.refunded',
        'processed_at' => now(),
        'payload' => [
            'id' => 'evt_backfill_1',
            'type' => 'charge.refunded',
            'data' => ['object' => [
                'object' => 'charge',
                'payment_intent' => 'pi_backfill_1',
                'refunds' => ['data' => [[
                    'object' => 'refund',
                    'id' => 're_backfill_1',
                    'amount' => 4000,
                    'currency' => 'usd',
                    'status' => 'succeeded',
                    'reason' => 'requested_by_customer',
                ]]],
            ]],
        ],
    ]);

    $result = runBackfillRefundsCommand();

    expect($result['exitCode'])->toBe(0);

    $row = PaymentRefund::query()->where('gateway_reference', 're_backfill_1')->first();

    expect($row)->not->toBeNull()
        ->and($row->payment_id)->toBe($payment->getKey())
        ->and($row->amount)->toBe(4000)
        ->and($row->event_id)->toBe('evt_backfill_1');
});

it('item G: is idempotent (safe to re-run) and honors --dry-run', function (): void {
    loadPaymentModule('refunds');

    makeWave2Payment('pi_backfill_2');

    WebhookEvent::query()->create([
        'event_id' => 'evt_backfill_2',
        'gateway' => 'stripe',
        'type' => 'charge.refund.updated',
        'processed_at' => now(),
        'payload' => [
            'data' => ['object' => [
                'object' => 'refund',
                'id' => 're_backfill_2',
                'payment_intent' => 'pi_backfill_2',
                'amount' => 1500,
                'currency' => 'usd',
                'status' => 'succeeded',
            ]],
        ],
    ]);

    // --dry-run reports what would happen but writes nothing.
    runBackfillRefundsCommand(['--dry-run' => true]);
    expect(PaymentRefund::query()->where('gateway_reference', 're_backfill_2')->exists())->toBeFalse();

    // A real run writes the row...
    runBackfillRefundsCommand();
    expect(PaymentRefund::query()->where('gateway_reference', 're_backfill_2')->count())->toBe(1);

    // ...and re-running again is a safe no-op (same identity upserts).
    runBackfillRefundsCommand();
    expect(PaymentRefund::query()->where('gateway_reference', 're_backfill_2')->count())->toBe(1);
});

it('item G: fails fast when the refunds module is not enabled', function (): void {
    $result = runBackfillRefundsCommand();

    expect($result['exitCode'])->toBe(1);
});

// --- Item H: RemindDisputeEvidence sweep ------------------------------------

it('item H: dispatches DisputeEvidenceDue for a dispute whose evidence deadline is approaching', function (): void {
    loadPaymentModule('disputes');

    $payment = makeWave2Payment('pi_dispute_h1');

    $dueSoon = PaymentDispute::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'payment_id' => $payment->getKey(),
        'gateway' => 'stripe',
        'gateway_reference' => 'dp_h1',
        'amount' => 4000,
        'currency' => 'USD',
        'status' => 'needs_response',
        'evidence_due_at' => now()->addHours(12),
        'opened_at' => now(),
    ]);

    $dueLater = PaymentDispute::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'payment_id' => $payment->getKey(),
        'gateway' => 'stripe',
        'gateway_reference' => 'dp_h2',
        'amount' => 4000,
        'currency' => 'USD',
        'status' => 'needs_response',
        'evidence_due_at' => now()->addDays(5),
        'opened_at' => now(),
    ]);

    $alreadyResolved = PaymentDispute::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'payment_id' => $payment->getKey(),
        'gateway' => 'stripe',
        'gateway_reference' => 'dp_h3',
        'amount' => 4000,
        'currency' => 'USD',
        'status' => 'won',
        'evidence_due_at' => now()->addHours(6),
        'opened_at' => now(),
        'resolved_at' => now(),
    ]);

    $reminded = [];
    $this->app->make('events')->listen(DisputeEvidenceDue::class, function ($e) use (&$reminded): void {
        $reminded[] = $e->dispute->gateway_reference;
    });

    $this->app->call([new RemindDisputeEvidence, 'handle']);

    expect($reminded)->toBe(['dp_h1']);
});

it('item H: dispatches nothing when the disputes module is off', function (): void {
    $reminded = [];
    $this->app->make('events')->listen(DisputeEvidenceDue::class, function ($e) use (&$reminded): void {
        $reminded[] = $e;
    });

    // No table exists at all — the handler must short-circuit before any query.
    $this->app->call([new RemindDisputeEvidence, 'handle']);

    expect($reminded)->toBe([]);
});
