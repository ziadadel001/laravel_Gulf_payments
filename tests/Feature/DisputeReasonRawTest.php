<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\DisputeEvidenceDue;
use Gulf\Payments\Jobs\RemindDisputeEvidence;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentDispute;
use Gulf\Payments\Services\DisputeSync;
use Gulf\Payments\Support\Redactor;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * v2.1 MF-4 (disputes gain `reason` + `raw`) and B-6 read side
 * (RemindDisputeEvidence honors the `payments.disputes.evidence_reminder_hours`
 * config key). Verifies the guarded writes persist both columns with the raw
 * payload redacted, that the writes are skipped when the v2.1 ALTER is absent,
 * and that the reminder window is config-driven with a 24h default.
 */
function makeDisputePayment(string $reference): Payment
{
    return Payment::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'idempotency_key' => 'dispute-'.$reference,
        'flow' => 'pay_now',
        'gateway' => 'stripe',
        'strategy' => 'payment_intent',
        'gateway_reference' => $reference,
        'status' => PaymentStatus::Succeeded,
        'currency' => 'USD',
        'amount_authorized' => 0,
        'amount_captured' => 4000,
        'amount_refunded' => 0,
    ]);
}

/**
 * @param  array<string, mixed>  $extra
 */
function disputeEvent(string $reference, string $disputeId, array $extra = []): NormalizedEvent
{
    return new NormalizedEvent(
        eventId: 'evt_'.$disputeId,
        type: 'charge.dispute.created',
        gatewayReference: $reference,
        status: PaymentStatus::Disputed,
        occurredAt: Carbon::now(),
        raw: ['data' => ['object' => array_merge([
            'object' => 'dispute',
            'id' => $disputeId,
            'payment_intent' => $reference,
            'amount' => 4000,
            'currency' => 'usd',
            'status' => 'needs_response',
            'reason' => 'fraudulent',
            'created' => Carbon::now()->timestamp,
        ], $extra)]],
    );
}

it('MF-4: DisputeSync persists reason and a redacted raw payload (guarded)', function (): void {
    loadPaymentModule('disputes');

    $payment = makeDisputePayment('pi_dp_reason_1');

    // A sensitive nested value must be scrubbed before it lands in `raw`.
    $event = disputeEvent('pi_dp_reason_1', 'dp_reason_1', [
        'payment_method_details' => ['card' => ['number' => '4242424242424242']],
    ]);

    app(DisputeSync::class)->sync('stripe', $payment, $event);

    $dispute = PaymentDispute::query()->where('gateway_reference', 'dp_reason_1')->first();

    expect($dispute)->not->toBeNull()
        ->and($dispute->reason)->toBe('fraudulent')
        ->and($dispute->raw)->toBeArray()
        // Lossless backstop: the dispute id round-trips through `raw`.
        ->and($dispute->raw['id'])->toBe('dp_reason_1')
        // PII/PAN is redacted at rest.
        ->and($dispute->raw['payment_method_details']['card']['number'])->toBe(Redactor::MASK);
});

it('MF-4: DisputeSync skips reason/raw writes when the v2.1 ALTER is absent (guard)', function (): void {
    loadPaymentModule('disputes');

    // Simulate a disputes table predating the v2.1 additive columns.
    Schema::table('payment_disputes', function ($table): void {
        $table->dropColumn(['reason', 'raw']);
    });

    $payment = makeDisputePayment('pi_dp_reason_2');

    // A fresh container instance re-probes the columns, so the memo reflects the
    // now-absent columns and the guard skips both writes without throwing.
    app(DisputeSync::class)->sync('stripe', $payment, disputeEvent('pi_dp_reason_2', 'dp_reason_2'));

    $dispute = PaymentDispute::query()->where('gateway_reference', 'dp_reason_2')->first();

    expect($dispute)->not->toBeNull()
        ->and($dispute->status)->toBe('needs_response')
        ->and(Schema::hasColumn('payment_disputes', 'reason'))->toBeFalse()
        ->and(Schema::hasColumn('payment_disputes', 'raw'))->toBeFalse();
});

it('B-6: RemindDisputeEvidence honors the evidence_reminder_hours config value', function (): void {
    loadPaymentModule('disputes');

    $payment = makeDisputePayment('pi_dp_window_1');

    // Deadline 30h out — outside the default 24h window, inside a 48h window.
    PaymentDispute::query()->create([
        'uuid' => (string) Str::orderedUuid(),
        'payment_id' => $payment->id(),
        'gateway' => 'stripe',
        'gateway_reference' => 'dp_window_1',
        'amount' => 4000,
        'currency' => 'USD',
        'status' => 'needs_response',
        'evidence_due_at' => now()->addHours(30),
    ]);

    $reminded = [];
    $this->app->make('events')->listen(DisputeEvidenceDue::class, function ($e) use (&$reminded): void {
        $reminded[] = $e->dispute->gateway_reference;
    });

    // Default (key absent) → 24h window → 30h deadline NOT reminded.
    $this->app->call([new RemindDisputeEvidence, 'handle']);
    expect($reminded)->toBe([]);

    // Widen the window via config → the same row is now reminded.
    config()->set('payments.disputes.evidence_reminder_hours', 48);
    $this->app->call([new RemindDisputeEvidence, 'handle']);
    expect($reminded)->toBe(['dp_window_1']);
});
