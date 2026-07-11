<?php

declare(strict_types=1);

namespace Gulf\Payments\Services;

use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\RefundStatus;
use Gulf\Payments\Events\RefundCanceled;
use Gulf\Payments\Events\RefundCreated;
use Gulf\Payments\Events\RefundFailed;
use Gulf\Payments\Events\RefundSucceeded;
use Gulf\Payments\Models\PaymentRefund;
use Gulf\Payments\State\PaymentTransitioner;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WAVE 2 item A/D/G: records one row per individual gateway refund into the
 * opt-in `payment_refunds` table (module 'refunds'), additive beside the
 * authoritative `payments.amount_refunded` aggregate the PaymentTransitioner
 * already maintains — this NEVER writes instead of that aggregate, only
 * alongside it.
 *
 * THREE write sites share this class so a given refund is upserted
 * identically no matter which one observes it first:
 *  - PaymentManager::refund() — the API path, from the driver's own response;
 *  - WebhookController — the charge.refunded / charge.refund.updated path;
 *  - payments:backfill-refunds — retro-backfill from retained webhook payloads.
 *
 * Identity is (gateway, gateway_reference) — the gateway's OWN refund id
 * (Stripe "re_...", never the payment_intent reference) — so calling this
 * from more than one site for the same refund is idempotent.
 *
 * A no-op (zero queries beyond the SchemaFeatures probe) when the 'refunds'
 * module flag is off or its table is absent.
 */
final class RefundSync
{
    /**
     * Per-instance memo of Schema::hasColumn() probes for the v2 additive
     * payment_refunds columns, keyed by column name.
     *
     * @var array<string, bool>
     */
    private array $columnExists = [];

    /**
     * $transitioner is OPTIONAL, trailing, and default-null so a construction
     * that predates Wave 1 (exactly the 2-arg form used before this wave) keeps
     * compiling; it is resolved lazily from the container on first use by
     * syncLifecycle's reversal recompute — see transitioner(). The container
     * auto-injects the real instance for every live resolution.
     */
    public function __construct(
        private readonly SchemaFeatures $schema,
        private readonly Dispatcher $events,
        private ?PaymentTransitioner $transitioner = null,
    ) {}

    /**
     * Upsert one refund row. Returns true when a row was written (created or
     * updated), false on a no-op (module off, or unusable data).
     */
    public function upsert(
        PaymentRecord $payment,
        string $gateway,
        string $reference,
        Money $amount,
        ?string $status,
        ?string $reason,
        ?string $eventId,
    ): bool {
        if ($reference === '' || ! $this->schema->enabled('refunds')) {
            return false;
        }

        /** @var class-string<PaymentRefund> $class */
        $class = PaymentRefund::class;

        $fill = function (PaymentRefund $row) use ($payment, $gateway, $reference, $amount, $status, $reason, $eventId): void {
            $row->uuid = $row->uuid ?? (string) Str::orderedUuid();
            $row->payment_id = (int) $payment->id();
            $row->gateway = $gateway;
            $row->gateway_reference = $reference;
            $row->amount = $amount->minorUnits();
            $row->currency = $amount->currency();
            $row->status = $status;
            $row->reason = $reason;
            $row->event_id = $eventId ?? $row->event_id;
            $row->tenant_id = $payment->tenantId();
        };

        $find = fn (): ?PaymentRefund => $class::query()
            ->where('gateway', $gateway)
            ->where('gateway_reference', $reference)
            ->first();

        $row = $find();
        $isNew = $row === null;
        $row ??= new $class;
        $fill($row);

        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            // A concurrent DIFFERENT event referencing the same (gateway,
            // gateway_reference) refund won the insert race. Re-fetch + update
            // rather than let the unique violation roll back the whole webhook
            // transaction (including the already-applied aggregate).
            $row = $find() ?? new $class;
            $fill($row);
            $row->save();
            $isNew = false;
        }

        if ($isNew) {
            DB::afterCommit(function () use ($row): void {
                $this->events->dispatch(new RefundCreated($row));
            });
        }

        return true;
    }

    /**
     * v2.0.0 Wave 1: the refund-LIFECYCLE write site (refund.created/updated/
     * failed + charge.refund.updated), routed here by WebhookController's
     * isRefundLifecycleEvent CLAIMED-SLOT side branch (the dispute/payout
     * precedent — the (gateway,event_id) dedupe slot is already claimed, and
     * this NEVER reaches the transitioner's status-apply). It:
     *
     *  1. upserts the payment_refunds row (status + the additive
     *     failure_reason/canceled_at/charge_reference columns, each guarded);
     *  2. dispatches RefundCreated (on a genuine insert) and, when the status
     *     actually changes, the terminal RefundSucceeded/RefundFailed/
     *     RefundCanceled — all after commit;
     *  3. runs the RATIFIED REVERSAL recompute, DOUBLE-GATED: only when the row
     *     transitions FROM a countsAgainstCharge status TO failed/canceled
     *     (AND schema.refunds is ON, the guard at the top). The decrement of
     *     amount_refunded is applied ONLY through the transitioner
     *     (applyRefundReversal — the sole ledger writer), so a redelivered
     *     refund.failed and a later charge.refund.updated(failed) for the SAME
     *     failure cannot double-decrement (the second sees oldStatus already
     *     non-counting).
     *
     * A no-op (returns false) when the 'refunds' module is off — module-OFF
     * installs keep the documented v1 accumulate-only ledger.
     */
    public function syncLifecycle(string $gateway, PaymentRecord $payment, NormalizedEvent $event): bool
    {
        if (! $this->schema->enabled('refunds')) {
            return false;
        }

        $object = $event->raw['data']['object'] ?? null;

        if (! is_array($object)) {
            return false;
        }

        $reference = $object['id'] ?? null;

        if (! is_string($reference) || $reference === '') {
            return false;
        }

        $amountMinor = is_numeric($object['amount'] ?? null) ? (int) $object['amount'] : null;
        $currency = is_string($object['currency'] ?? null) ? strtoupper($object['currency']) : $payment->currency();
        $statusString = is_string($object['status'] ?? null) ? $object['status'] : null;
        $newStatus = $statusString !== null ? RefundStatus::tryFrom($statusString) : null;
        $reason = is_string($object['reason'] ?? null) ? $object['reason'] : null;
        $failureReason = is_string($object['failure_reason'] ?? null) ? $object['failure_reason'] : null;
        $chargeReference = is_string($object['charge'] ?? null) ? $object['charge'] : null;

        /** @var class-string<PaymentRefund> $class */
        $class = PaymentRefund::class;

        $find = fn (): ?PaymentRefund => $class::query()
            ->where('gateway', $gateway)
            ->where('gateway_reference', $reference)
            ->first();

        $existing = $find();
        $oldStatus = $existing !== null && is_string($existing->status)
            ? RefundStatus::tryFrom($existing->status)
            : null;

        // MINOR-1 ordering guard: an out-of-order counting event (pending/
        // requires_action/succeeded) arriving AFTER the row already reached a
        // non-counting terminal (failed/canceled) must NOT regress the row's
        // status. Skipping the status write keeps the row terminal, so the reversal
        // double-gate (oldStatus->countsAgainstCharge()) can never fire a second
        // decrement on a later terminal.
        $isTerminalRegression = $oldStatus !== null
            && ! $oldStatus->countsAgainstCharge()
            && $newStatus !== null
            && $newStatus->countsAgainstCharge();

        $fill = function (PaymentRefund $row) use (
            $payment, $gateway, $reference, $amountMinor, $currency,
            $statusString, $newStatus, $reason, $failureReason, $chargeReference, $event,
            $isTerminalRegression,
        ): void {
            $row->uuid = $row->uuid ?? (string) Str::orderedUuid();
            $row->payment_id = (int) $payment->id();
            $row->gateway = $gateway;
            $row->gateway_reference = $reference;

            if ($amountMinor !== null) {
                $row->amount = $amountMinor;
                $row->currency = $currency;
            }

            if ($statusString !== null && ! $isTerminalRegression) {
                $row->status = $statusString;
            }

            if ($reason !== null) {
                $row->reason = $reason;
            }

            $row->event_id = $event->eventId !== '' ? $event->eventId : $row->event_id;
            $row->tenant_id = $payment->tenantId();

            if ($chargeReference !== null && $this->hasColumn('charge_reference')) {
                $row->setAttribute('charge_reference', $chargeReference);
            }

            if ($failureReason !== null && $this->hasColumn('failure_reason')) {
                $row->setAttribute('failure_reason', $failureReason);
            }

            if ($newStatus === RefundStatus::Canceled && $this->hasColumn('canceled_at')) {
                $row->setAttribute('canceled_at', Carbon::now());
            }
        };

        $row = $existing ?? new $class;
        $isNew = $existing === null;
        $fill($row);

        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            $row = $find() ?? new $class;
            $fill($row);
            $row->save();
            $isNew = false;
        }

        if ($isNew) {
            DB::afterCommit(function () use ($row): void {
                $this->events->dispatch(new RefundCreated($row));
            });
        }

        // Terminal lifecycle events fire ONLY on a genuine status change so two
        // event types converging on the same terminal fire once (redelivery of a
        // single type is already deduped at the webhook layer).
        if ($newStatus !== null && $newStatus !== $oldStatus) {
            $terminalEvent = match ($newStatus) {
                RefundStatus::Succeeded => new RefundSucceeded($row),
                RefundStatus::Failed => new RefundFailed($row),
                RefundStatus::Canceled => new RefundCanceled($row),
                default => null,
            };

            if ($terminalEvent !== null) {
                DB::afterCommit(function () use ($terminalEvent): void {
                    $this->events->dispatch($terminalEvent);
                });
            }
        }

        // DOUBLE-GATED reversal: the row moved FROM a status that counted against
        // the charge TO one that does not (failed/canceled). Decrement the
        // aggregate through the transitioner only.
        if (
            $amountMinor !== null
            && $oldStatus !== null
            && $oldStatus->countsAgainstCharge()
            && $newStatus !== null
            && ! $newStatus->countsAgainstCharge()
        ) {
            $this->transitioner()->applyRefundReversal(
                $payment,
                Money::ofMinor($amountMinor, $currency),
                'webhook',
                $event->eventId !== '' ? $event->eventId : null,
            );
        }

        return true;
    }

    /**
     * Probe (and memoize) whether an additive v2 payment_refunds column exists
     * on the payments connection, so a v1 refunds table without the Wave-1
     * ALTER is never written a column it lacks (the Schema::hasColumn guard the
     * ratified plan requires for every new-column read/write).
     */
    private function hasColumn(string $column): bool
    {
        if (array_key_exists($column, $this->columnExists)) {
            return $this->columnExists[$column];
        }

        $table = $this->schema->tableFor('refunds') ?? 'payment_refunds';

        return $this->columnExists[$column] = (new PaymentRefund)
            ->getConnection()
            ->getSchemaBuilder()
            ->hasColumn($table, $column);
    }

    /**
     * Lazily resolve the transitioner (the constructor arg is optional/trailing
     * for BC — see the class constructor note).
     */
    private function transitioner(): PaymentTransitioner
    {
        return $this->transitioner ??= app(PaymentTransitioner::class);
    }
}
