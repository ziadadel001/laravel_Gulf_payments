<?php

declare(strict_types=1);

namespace Gulf\Payments\Services;

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Events\PayoutReceived;
use Gulf\Payments\Models\PaymentFee;
use Gulf\Payments\Models\PaymentPayout;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WAVE 2 item D (last in the wave): gateway settlement sync for the opt-in
 * `payment_payouts` (module 'payouts') and `payment_fees` (module 'fees')
 * tables, driven from `payout.paid` / `payout.failed` / `payout.updated`
 * webhooks. These events do NOT touch any payment row — a payout aggregates
 * many charges and has no single payments.id to key against.
 *
 * FEE EXTRACTION IS BEST-EFFORT: Stripe's `payout.*` webhook payload does not
 * itself carry a balance-transaction fee breakdown — that requires a
 * separate `balance_transactions.list(payout=...)` API call, which this
 * network-free, webhook-driven ingress does not make. When the payload
 * happens to embed a `balance_transactions.data[]` list (e.g. an app-side
 * expand), it is harvested; otherwise this is a documented no-op — see
 * integratorNotes for the follow-up reconciliation option.
 *
 * Identity is (gateway, gateway_reference) for both tables — the gateway's
 * own payout id (Stripe "po_...") / balance-transaction id ("txn_..."). A
 * no-op (zero queries beyond the SchemaFeatures probe) when the matching
 * module flag is off or its table is absent.
 */
final class PayoutSync
{
    public function __construct(
        private readonly SchemaFeatures $schema,
        private readonly Dispatcher $events,
    ) {}

    public function sync(string $gateway, NormalizedEvent $event): void
    {
        $object = $event->raw['data']['object'] ?? null;

        if (! is_array($object)) {
            return;
        }

        $this->syncPayout($gateway, $object);
        $this->syncFees($gateway, $object);
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function syncPayout(string $gateway, array $object): void
    {
        if (! $this->schema->enabled('payouts')) {
            return;
        }

        $reference = $object['id'] ?? null;
        $amount = $object['amount'] ?? null;
        $currency = $object['currency'] ?? null;

        if (! is_string($reference) || $reference === '' || ! is_numeric($amount) || ! is_string($currency)) {
            return;
        }

        /** @var class-string<PaymentPayout> $class */
        $class = PaymentPayout::class;

        $fill = function (PaymentPayout $row) use ($gateway, $reference, $amount, $currency, $object): void {
            $row->uuid = $row->uuid ?? (string) Str::orderedUuid();
            $row->gateway = $gateway;
            $row->gateway_reference = $reference;
            $row->amount = (int) $amount;
            $row->currency = strtoupper($currency);
            $row->status = $this->mapPayoutStatus(is_string($object['status'] ?? null) ? $object['status'] : null);

            $arrivalDate = $object['arrival_date'] ?? null;
            $row->arrival_date = is_numeric($arrivalDate) ? Carbon::createFromTimestamp((int) $arrivalDate) : null;
            $row->destination = is_string($object['destination'] ?? null) ? $object['destination'] : null;
            $row->raw = $object;
        };

        $find = fn (): ?PaymentPayout => $class::query()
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
            // A concurrent insert of the same (gateway, gateway_reference) won the
            // race. Re-fetch that row and update it instead of rolling the whole
            // webhook transaction back on the unique violation.
            $row = $find() ?? new $class;
            $fill($row);
            $row->save();
            $isNew = false;
        }

        if ($isNew) {
            DB::afterCommit(function () use ($row): void {
                $this->events->dispatch(new PayoutReceived($row));
            });
        }
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function syncFees(string $gateway, array $object): void
    {
        if (! $this->schema->enabled('fees')) {
            return;
        }

        $transactions = $object['balance_transactions']['data'] ?? null;

        if (! is_array($transactions)) {
            return;
        }

        $payoutReference = is_string($object['id'] ?? null) ? $object['id'] : null;

        foreach ($transactions as $transaction) {
            if (is_array($transaction)) {
                $this->upsertFee($gateway, $payoutReference, $transaction);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $transaction
     */
    private function upsertFee(string $gateway, ?string $payoutReference, array $transaction): void
    {
        $reference = $transaction['id'] ?? null;
        $fee = $transaction['fee'] ?? null;
        $currency = $transaction['currency'] ?? null;

        if (! is_string($reference) || $reference === '' || ! is_numeric($fee) || ! is_string($currency)) {
            return;
        }

        // Resolve/link the parent payout row ONLY when the payouts module is on.
        // With fees enabled standalone (payouts off/absent) the payment_payouts
        // table may not exist — querying it would throw ('no such table:
        // payment_payouts') and 500 the webhook. In that case the fee row is
        // written with a null payout_id / feeable.
        $payout = null;

        if ($payoutReference !== null && $this->schema->enabled('payouts')) {
            /** @var class-string<PaymentPayout> $payoutClass */
            $payoutClass = PaymentPayout::class;

            $payout = $payoutClass::query()
                ->where('gateway', $gateway)
                ->where('gateway_reference', $payoutReference)
                ->first();
        }

        /** @var class-string<PaymentFee> $class */
        $class = PaymentFee::class;

        $fill = function (PaymentFee $row) use ($gateway, $reference, $transaction, $fee, $currency, $payout): void {
            $row->gateway = $gateway;
            $row->gateway_reference = $reference;
            $row->fee_type = is_string($transaction['type'] ?? null) ? $transaction['type'] : 'processing';
            $row->amount = (int) $fee;
            $row->currency = strtoupper($currency);
            $row->raw = $transaction;

            if ($payout !== null) {
                $row->payout_id = $payout->getKey();
                $row->feeable_type = $payout->getMorphClass();
                $row->feeable_id = $payout->getKey();
            }
        };

        $find = fn (): ?PaymentFee => $class::query()
            ->where('gateway', $gateway)
            ->where('gateway_reference', $reference)
            ->first();

        $row = $find() ?? new $class;
        $fill($row);

        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            // Concurrent insert of the same (gateway, gateway_reference) fee row —
            // re-fetch and update rather than roll back the webhook transaction.
            $row = $find() ?? new $class;
            $fill($row);
            $row->save();
        }
    }

    private function mapPayoutStatus(?string $status): string
    {
        return match ($status) {
            'paid' => 'paid',
            'in_transit' => 'in_transit',
            'failed', 'canceled' => 'failed',
            default => 'pending',
        };
    }
}
