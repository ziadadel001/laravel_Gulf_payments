<?php

declare(strict_types=1);

namespace Gulf\Payments\Services;

use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Events\RefundCreated;
use Gulf\Payments\Models\PaymentRefund;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\UniqueConstraintViolationException;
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
    public function __construct(
        private readonly SchemaFeatures $schema,
        private readonly Dispatcher $events,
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
}
