<?php

declare(strict_types=1);

namespace Gulf\Payments\State;

use Gulf\Payments\Contracts\Metrics;
use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Contracts\PaymentRepository;
use Gulf\Payments\Data\FlowResult;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\CardSaved;
use Gulf\Payments\Events\PaymentAuthorized;
use Gulf\Payments\Events\PaymentBalanceCharged;
use Gulf\Payments\Events\PaymentCanceled;
use Gulf\Payments\Events\PaymentCaptured;
use Gulf\Payments\Events\PaymentDisputed;
use Gulf\Payments\Events\PaymentExpired;
use Gulf\Payments\Events\PaymentFailed;
use Gulf\Payments\Events\PaymentInitiated;
use Gulf\Payments\Events\PaymentPartiallyRefunded;
use Gulf\Payments\Events\PaymentProcessing;
use Gulf\Payments\Events\PaymentRefunded;
use Gulf\Payments\Events\PaymentRequiresAction;
use Gulf\Payments\Events\PaymentSucceeded;
use Gulf\Payments\Events\PaymentTransitionRejected;
use Gulf\Payments\Models\PaymentStatusTransition;
use Gulf\Payments\Models\PaymentTransaction;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Support\NullMetrics;
use Gulf\Payments\Support\PaymentsLogger;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The ONLY writer of a payment's status + amount ledger.
 *
 * It applies either a FlowResult (from a flow's initiate()) or a NormalizedEvent
 * (from advance()) to a PaymentRecord, guarded by the PaymentStateMachine:
 *  - out-of-order events are dropped (monotonic guard) → returns false, no throw;
 *  - illegal transitions are dropped → returns false, no throw;
 *  - the refund terminal (partially_refunded vs refunded) is decided by the
 *    amount ledger, not the incoming status alone.
 *
 * On a real, applied transition it persists via the repository and dispatches
 * the matching domain event(s) AFTER the DB transaction commits
 * (DB::afterCommit), so a listener always observes a durable row. When no
 * transaction is open, afterCommit fires the callback immediately.
 */
final class PaymentTransitioner
{
    private readonly Metrics $metrics;

    /**
     * WAVE 2: the optional-schema-module gate for the ledger (Tier A) and
     * audit write sites below. OPTIONAL, TRAILING, and default-null so an
     * un-updated provider binding (which constructs this class with exactly 5
     * args) keeps compiling unchanged; when null it is resolved lazily on
     * first use — see schemaFeatures(). INTEGRATOR: wire the 6th constructor
     * arg explicitly to skip that lazy resolve (see integratorNotes).
     */
    private ?SchemaFeatures $schema;

    /**
     * $logger and $metrics are OPTIONAL, trailing, and default to a no-op so an
     * un-updated provider binding (or a direct construction) keeps working. The
     * integrator wires the real PaymentsLogger + Metrics through the provider
     * binding to activate observability; the core transition/dispatch behaviour
     * is identical either way (events dispatch via $events regardless).
     */
    public function __construct(
        private readonly PaymentStateMachine $machine,
        private readonly PaymentRepository $repository,
        private readonly Dispatcher $events,
        private readonly ?PaymentsLogger $logger = null,
        ?Metrics $metrics = null,
        ?SchemaFeatures $schema = null,
    ) {
        $this->metrics = $metrics ?? new NullMetrics;
        $this->schema = $schema;
    }

    /**
     * Apply the outcome of a flow's initiate() to the (freshly persisted)
     * 'created' record. Returns true when the record advanced. $cause
     * (initiation|webhook|reconcile|manual|job) feeds the opt-in audit module
     * (item F) — defaults to 'initiation', this method's original sole use.
     */
    public function applyResult(PaymentRecord $record, FlowResult $result, bool $isInitiation = true, string $cause = 'initiation'): bool
    {
        $target = $result->status;
        $from = $record->status();

        if (! $this->machine->canTransition($from, $target)) {
            return $this->reject($record, 'illegal');
        }

        if ($result->gatewayReference !== null) {
            $record->setGatewayReference($result->gatewayReference);
        }

        $before = $this->ledgerSnapshot($record);

        $this->applyLedger(
            $record,
            $result->amountAuthorized,
            $result->amountCaptured,
            $result->amountRefunded,
        );

        $resolved = $this->resolveTargetStatus($record, $target);
        $record->setStatus($resolved);

        $this->repository->save($record);

        // Item E: Tier-A ledger append, AFTER applyLedger()+save().
        $this->appendLedger($record, $before, null);

        // The initiation event is always announced; the lifecycle event for the
        // resolved status follows so listeners see both the "started" signal and
        // any synchronous terminal outcome.
        if ($isInitiation) {
            $this->emit(PaymentInitiated::class, $record);
        }

        $this->emitFor($resolved, $record, $from, $cause, null);

        $this->metrics->increment('payments.transition.applied');

        return true;
    }

    /**
     * Apply a normalized webhook/poll event to an existing record. Returns true
     * when the record advanced; false when stale or illegal (caller ACKs 2xx).
     * $cause defaults to 'reconcile' — ReconcilePendingPayments is this
     * method's sole caller.
     */
    public function applyEvent(PaymentRecord $record, NormalizedEvent $event, string $cause = 'reconcile'): bool
    {
        if ($this->machine->isStale($record, $event->occurredAt)) {
            return $this->reject($record, 'stale');
        }

        $from = $record->status();

        if (! $this->machine->canTransition($from, $event->status)) {
            return $this->reject($record, 'illegal');
        }

        if ($event->gatewayReference !== '' && $record->gatewayReference() === null) {
            $record->setGatewayReference($event->gatewayReference);
        }

        $before = $this->ledgerSnapshot($record);

        $this->applyLedger(
            $record,
            $event->amountAuthorized,
            $event->amountCaptured,
            $event->amountRefunded,
        );

        $resolved = $this->resolveTargetStatus($record, $event->status);
        $record->setStatus($resolved);
        $record->setLastEventAt($event->occurredAt);

        $this->repository->save($record);

        $this->appendLedger($record, $before, $event->eventId);

        $this->emitFor($resolved, $record, $from, $cause, $event->eventId);

        $this->metrics->increment('payments.transition.applied');

        return true;
    }

    /**
     * Apply a flow's advance() interpretation of a webhook/poll event, keyed by
     * the event for the monotonic (out-of-order) guard. Unlike applyEvent(), which
     * applies the raw normalized event, this honors any status/ledger remapping the
     * flow performs in advance() (SPEC §5.4). Returns true when the record advanced.
     * $cause defaults to 'webhook' — WebhookController is this method's sole
     * caller.
     *
     * FOLLOW-UP #1: $matchedReference is the reference the ingress actually
     * FOUND the row by. It is normally the same as the event's canonical
     * reference, but for a hosted Checkout Session the row is keyed on the
     * provisional 'cs_...' session id while the completed event's canonical
     * reference is the 'pi_...' payment intent — the ingress matched via the
     * session id, and passing it here lets the reference stamping UPGRADE the
     * row cs_ -> pi_ so subsequent pi_ events (payment_intent.succeeded) match.
     * Default null preserves the original stamp-only-when-unset behavior.
     */
    public function applyEventResult(PaymentRecord $record, FlowResult $result, NormalizedEvent $event, string $cause = 'webhook', ?string $matchedReference = null): bool
    {
        if ($this->machine->isStale($record, $event->occurredAt)) {
            return $this->reject($record, 'stale');
        }

        $from = $record->status();

        if (! $this->machine->canTransition($from, $result->status)) {
            return $this->reject($record, 'illegal');
        }

        $reference = $result->gatewayReference
            ?? ($event->gatewayReference !== '' ? $event->gatewayReference : null);

        $current = $record->gatewayReference();

        // Stamp when the row has no reference yet (the usual first-event case),
        // OR upgrade a provisional session reference to the canonical one: the
        // ingress found the row via $matchedReference (the cs_ session id) and the
        // event now carries a different canonical reference (the pi_), so promote
        // it. A normal pi_-keyed flow re-delivers its own reference here and is
        // untouched (current === reference).
        $isUpgrade = $reference !== null
            && $matchedReference !== null
            && $current === $matchedReference
            && $current !== $reference;

        if ($reference !== null && ($current === null || $isUpgrade)) {
            $record->setGatewayReference($reference);
        }

        $before = $this->ledgerSnapshot($record);

        $this->applyLedger(
            $record,
            $result->amountAuthorized,
            $result->amountCaptured,
            $result->amountRefunded,
        );

        $resolved = $this->resolveTargetStatus($record, $result->status);
        $record->setStatus($resolved);
        $record->setLastEventAt($event->occurredAt);

        $this->repository->save($record);

        $this->appendLedger($record, $before, $event->eventId);

        $this->emitFor($resolved, $record, $from, $cause, $event->eventId);

        $this->metrics->increment('payments.transition.applied');

        return true;
    }

    /**
     * Overlay ledger figures onto the record and persist WITHOUT changing status
     * or emitting any status event. Used by settleBalance()'s success path so a
     * deferred balance charge moves the amount_captured ledger up while the row
     * STAYS Succeeded — it must not re-fire PaymentSucceeded (which would
     * double-trigger receipt/fulfilment listeners). The distinct
     * PaymentBalanceCharged event is emitted by the caller. $cause is threaded
     * from settleBalance(): 'job' when the SettleDueBalances/SettleDueSubscriptions
     * sweep triggers it, 'manual' for an explicit Payments::settleBalance() call.
     */
    public function applyLedgerOnly(
        PaymentRecord $record,
        ?Money $authorized = null,
        ?Money $captured = null,
        ?Money $refunded = null,
        string $cause = 'manual',
    ): void {
        $before = $this->ledgerSnapshot($record);

        $this->applyLedger($record, $authorized, $captured, $refunded);

        $this->repository->save($record);

        // The captured delta here is a deferred BALANCE settlement, not an
        // initial capture — label it distinctly in the Tier-A ledger.
        $this->appendLedger($record, $before, null, capturedType: 'balance_charge');

        // Same-status ledger adjustment: from === to (status did not change),
        // but the amount snapshots still capture the money movement.
        $this->scheduleAudit($record, $record->status(), $record->status(), $cause, null);
    }

    /**
     * v2.0.0 Wave 1 — the RATIFIED refund-reversal recompute, applied ONLY here
     * so the transitioner stays the sole ledger writer (SPEC §5.4). When a
     * refund that previously counted against the charge FAILS or is CANCELED,
     * RefundSync calls this with that refund's amount: the cumulative
     * amount_refunded is recomputed as max(0, current − reversedAmount) and the
     * status is re-derived from the amount ledger (refundStatusFor), which walks
     * the new reversal edges (partially_refunded→succeeded, refunded→
     * partially_refunded, refunded→succeeded) and re-fires the matching
     * PaymentSucceeded / PaymentPartiallyRefunded lifecycle event.
     *
     * Idempotency is guaranteed UPSTREAM by RefundSync's double-gate (it only
     * calls this on a refund row moving FROM a countsAgainstCharge status TO
     * failed/canceled, and only when schema.refunds is ON), so this deliberately
     * does NOT consult the monotonic stale guard — a reversal is a corrective
     * ledger write, not a status-progression event. Returns true when the row
     * changed; false when the (recomputed) transition is illegal.
     */
    public function applyRefundReversal(
        PaymentRecord $record,
        Money $reversedAmount,
        string $cause = 'webhook',
        ?string $eventId = null,
    ): bool {
        $current = $record->amountRefunded();
        $newMinor = max(0, $current->minorUnits() - $reversedAmount->minorUnits());
        $newRefunded = Money::ofMinor($newMinor, $current->currency());

        $from = $record->status();
        $target = $this->machine->refundStatusFor($record->amountCaptured(), $newRefunded);

        if (! $this->machine->canTransition($from, $target)) {
            return $this->reject($record, 'illegal');
        }

        $before = $this->ledgerSnapshot($record);

        $this->applyLedger($record, null, null, $newRefunded);

        $record->setStatus($target);

        $this->repository->save($record);

        $this->appendLedger($record, $before, $eventId);

        $this->emitFor($target, $record, $from, $cause, $eventId);

        $this->metrics->increment('payments.transition.applied');

        return true;
    }

    /**
     * Overlay any non-null ledger figures from the result/event onto the record.
     * Absent (null) figures leave the existing ledger untouched.
     */
    private function applyLedger(
        PaymentRecord $record,
        ?Money $authorized,
        ?Money $captured,
        ?Money $refunded,
    ): void {
        if ($authorized !== null) {
            $record->setAmountAuthorized($authorized);
        }

        if ($captured !== null) {
            $record->setAmountCaptured($captured);
        }

        if ($refunded !== null) {
            $record->setAmountRefunded($refunded);
        }
    }

    /**
     * For refund targets, let the amount ledger decide partially_refunded vs
     * refunded; every other target passes through unchanged.
     */
    private function resolveTargetStatus(PaymentRecord $record, PaymentStatus $target): PaymentStatus
    {
        if ($target === PaymentStatus::Refunded || $target === PaymentStatus::PartiallyRefunded) {
            return $this->machine->refundStatusFor(
                $record->amountCaptured(),
                $record->amountRefunded(),
            );
        }

        return $target;
    }

    /**
     * Dispatch the lifecycle event mapped to $status, after commit, AND (item
     * F) schedule the opt-in audit row for this transition — every applied
     * transition gets one, even Created (whose $event mapping is null),
     * because the audit timeline's job is "every applied status change", not
     * just the ones with a public domain event.
     */
    private function emitFor(PaymentStatus $status, PaymentRecord $record, PaymentStatus $from, string $cause, ?string $eventId): void
    {
        $this->scheduleAudit($record, $from, $status, $cause, $eventId);

        $event = match ($status) {
            PaymentStatus::RequiresAction => PaymentRequiresAction::class,
            PaymentStatus::Processing => PaymentProcessing::class,
            PaymentStatus::Authorized,
            PaymentStatus::RequiresCapture => PaymentAuthorized::class,
            // WAVE 2 (save_card): a save_card row reaching Succeeded means "card
            // saved", NOT "money charged" (amount 0) — announce the DISTINCT
            // CardSaved so a ->onSucceeded / global PaymentSucceeded money-charge
            // listener is never conflated with a zero-amount card vaulting. The
            // flow name is compared as a literal to avoid a State -> Flows import.
            PaymentStatus::Succeeded => $record->flow() === 'save_card'
                ? CardSaved::class
                : PaymentSucceeded::class,
            PaymentStatus::Failed => PaymentFailed::class,
            PaymentStatus::Canceled => PaymentCanceled::class,
            PaymentStatus::Expired => PaymentExpired::class,
            PaymentStatus::Refunded => PaymentRefunded::class,
            PaymentStatus::PartiallyRefunded => PaymentPartiallyRefunded::class,
            PaymentStatus::Disputed => PaymentDisputed::class,
            PaymentStatus::Created => null,
        };

        if ($event !== null) {
            $this->emit($event, $record);
        }
    }

    /**
     * A captured funds transition on a manual-capture hold is a capture, not a
     * plain success; the flow layer (M2) may prefer PaymentCaptured explicitly.
     * Exposed so callers can announce a capture distinctly.
     */
    public function emitCaptured(PaymentRecord $record): void
    {
        $this->emit(PaymentCaptured::class, $record);
    }

    /**
     * Announce a deferred balance charge (deposit_balance flow, M2).
     */
    public function emitBalanceCharged(PaymentRecord $record): void
    {
        $this->emit(PaymentBalanceCharged::class, $record);
    }

    /**
     * @param  class-string  $eventClass
     */
    private function emit(string $eventClass, PaymentRecord $record): void
    {
        DB::afterCommit(function () use ($eventClass, $record): void {
            $this->events->dispatch(new $eventClass($record));
        });
    }

    /**
     * Record a dropped transition (stale or illegal) for observability and emit
     * PaymentTransitionRejected, then return false so callers keep their existing
     * "dropped → no-op, ACK 2xx" contract. Instrumentation is defensive and never
     * throws into the transition path. $reason is 'stale' or 'illegal'.
     */
    private function reject(PaymentRecord $record, string $reason): bool
    {
        try {
            $this->logger?->warning('payments.transition.rejected', [
                'uuid' => $record->uuid(),
                'status' => $record->status()->value,
                'reason' => $reason,
            ]);

            $this->metrics->increment('payments.transition.rejected', 1, ['reason' => $reason]);

            DB::afterCommit(function () use ($record, $reason): void {
                $this->events->dispatch(new PaymentTransitionRejected($record, $reason));
            });
        } catch (\Throwable) {
            // Observability must never break the transition contract.
        }

        return false;
    }

    // --- WAVE 2 item E: Tier-A single-entry append ledger ---------------------

    /**
     * Snapshot the ledger totals (minor units) BEFORE this apply overlays
     * them, so appendLedger() can compute the delta each call represents.
     *
     * @return array{authorized: int, captured: int, refunded: int}
     */
    private function ledgerSnapshot(PaymentRecord $record): array
    {
        return [
            'authorized' => $record->amountAuthorized()->minorUnits(),
            'captured' => $record->amountCaptured()->minorUnits(),
            'refunded' => $record->amountRefunded()->minorUnits(),
        ];
    }

    /**
     * Compare $before against the record's CURRENT ledger totals (already
     * overlaid by applyLedger()+save()) and append one signed-minor
     * PaymentTransaction row per non-zero delta. A capture/authorize delta is
     * recorded positive (money held/received); a refund delta is recorded
     * negative (money leaving) regardless of the underlying aggregate's own
     * sign convention. NEVER read back for status/aggregates — this is a pure
     * projection. A no-op (zero queries beyond the SchemaFeatures probe) when
     * the 'ledger' module is off.
     *
     * @param  array{authorized: int, captured: int, refunded: int}  $before
     */
    private function appendLedger(PaymentRecord $record, array $before, ?string $eventId, string $capturedType = 'capture'): void
    {
        if (! $this->schemaFeatures()->enabled('ledger')) {
            return;
        }

        $currency = $record->currency();

        $this->appendLedgerDelta($record, 'authorize', $before['authorized'], $record->amountAuthorized()->minorUnits(), $currency, $eventId, negate: false);
        $this->appendLedgerDelta($record, $capturedType, $before['captured'], $record->amountCaptured()->minorUnits(), $currency, $eventId, negate: false);
        $this->appendLedgerDelta($record, 'refund', $before['refunded'], $record->amountRefunded()->minorUnits(), $currency, $eventId, negate: true);
    }

    private function appendLedgerDelta(
        PaymentRecord $record,
        string $type,
        int $before,
        int $after,
        string $currency,
        ?string $eventId,
        bool $negate,
    ): void {
        $delta = $after - $before;

        if ($delta === 0) {
            return;
        }

        $signed = $negate ? -$delta : $delta;

        // Webhook/reconcile applies carry a real, stable eventId — the natural
        // idempotent-replay key (unique(payment_id,type,event_id) on the
        // migration). A synthetic direct-API apply (capture/void/refund/manual
        // settle) has no such id; each such call already represents a genuinely
        // new driver-side mutation (a true duplicate call is blocked upstream by
        // the state-machine's illegal-transition guard before reaching here), so
        // a fresh key per call is the correct, documented behavior.
        $eventKey = $eventId ?? ('local:'.(string) Str::uuid7());
        $now = Carbon::now();

        PaymentTransaction::query()->insertOrIgnore([[
            'uuid' => (string) Str::orderedUuid(),
            'payment_id' => $record->id(),
            'type' => $type,
            'amount' => $signed,
            'currency' => $currency,
            'gateway' => $record->gateway(),
            'gateway_reference' => $record->gatewayReference(),
            'event_id' => $eventKey,
            'occurred_at' => $now,
            'tenant_id' => $record->tenantId(),
            'created_at' => $now,
            'updated_at' => $now,
        ]]);
    }

    // --- WAVE 2 item F: status-transition audit timeline ----------------------

    /**
     * Schedule the opt-in PaymentStatusTransition row inside the SAME
     * DB::afterCommit envelope as the domain event dispatch, so a crash before
     * commit never leaves an orphaned audit row. A no-op (zero queries beyond
     * the SchemaFeatures probe) when the 'audit' module is off.
     *
     * $gatewayEventId is the gateway's OWN string event id (NormalizedEvent's
     * eventId), NOT the row's FK value: per the ratified schema,
     * payment_status_transitions.event_id is a FK to payment_webhook_events.id
     * (its internal PK), so it is resolved here from the already-claimed
     * dedupe row (WebhookController claims that slot BEFORE calling the
     * transitioner, in the same open transaction, so the lookup sees it). A
     * non-webhook cause (initiation/manual/job) or a reconcile-synthesized
     * event with no matching retained row simply yields a null FK.
     */
    private function scheduleAudit(PaymentRecord $record, PaymentStatus $from, PaymentStatus $to, string $cause, ?string $gatewayEventId): void
    {
        if (! $this->schemaFeatures()->enabled('audit')) {
            return;
        }

        $paymentId = $record->id();
        $tenantId = $record->tenantId();
        $capturedAfter = $record->amountCaptured()->minorUnits();
        $refundedAfter = $record->amountRefunded()->minorUnits();

        // Scope by gateway: the dedupe unique is (gateway, event_id), so a
        // cross-gateway event-id collision (plausible once a 2nd gateway ships)
        // must not stamp the wrong webhook row onto the audit trail.
        $webhookEventId = $gatewayEventId !== null
            ? WebhookEvent::query()
                ->where('gateway', $record->gateway())
                ->where('event_id', $gatewayEventId)
                ->value('id')
            : null;

        DB::afterCommit(function () use ($paymentId, $tenantId, $from, $to, $cause, $webhookEventId, $capturedAfter, $refundedAfter): void {
            try {
                PaymentStatusTransition::query()->create([
                    'payment_id' => $paymentId,
                    'tenant_id' => $tenantId,
                    'occurred_at' => Carbon::now(),
                    'from_status' => $from->value,
                    'to_status' => $to->value,
                    'cause' => $cause,
                    'event_id' => $webhookEventId,
                    'amount_captured_after' => $capturedAfter,
                    'amount_refunded_after' => $refundedAfter,
                ]);
            } catch (\Throwable $e) {
                // Audit is additive detail — never break the transition contract.
                report($e);
            }
        });
    }

    /**
     * WAVE 2: lazily resolve SchemaFeatures — the constructor arg is optional
     * (see the class-level note) so an un-updated provider binding still
     * compiles.
     */
    private function schemaFeatures(): SchemaFeatures
    {
        return $this->schema ??= app(SchemaFeatures::class);
    }
}
