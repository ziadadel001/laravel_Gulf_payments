<?php

declare(strict_types=1);

namespace Gulf\Payments\Services;

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Events\ApplicationFeeRefunded;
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
 * v2.0.0 Wave 5 (Money movement, Edge 2c): PayoutSync is now acct-scoped. A
 * CONNECTED-account payout (created via ConnectManager::createPayout, or observed
 * on the /connect webhook stream) records its "acct_..." into the guarded
 * connected_account_id column so it is distinguishable from a platform payout, and
 * the API path funnels through the SAME persist as the webhook path via
 * syncFromResponse(). PayoutSync also OWNS (Edge 2, single-owner) the
 * payment_fees.refunded_amount write + the ApplicationFeeRefunded event, both
 * driven by ConnectManager::refundApplicationFee (recordApplicationFeeRefund).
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
    /**
     * Per-instance memo of hasColumn() probes, keyed "<table>.<column>".
     *
     * @var array<string, bool>
     */
    private array $columnExists = [];

    public function __construct(
        private readonly SchemaFeatures $schema,
        private readonly Dispatcher $events,
    ) {}

    /**
     * The webhook path. $connectedAccountId is the acct_ a connected-account
     * payout was observed under on the /connect stream (null for a platform
     * payout on the main stream) — it is written to the guarded
     * connected_account_id column.
     */
    public function sync(string $gateway, NormalizedEvent $event, ?string $connectedAccountId = null): void
    {
        $object = $event->raw['data']['object'] ?? null;

        if (! is_array($object)) {
            return;
        }

        $this->persistPayout($gateway, $object, $connectedAccountId, null);
        $this->syncFees($gateway, $object);
    }

    /**
     * The API path (envelope form): upsert a payout from a driver GatewayResponse
     * whose raw() is the untouched Stripe Payout object, routed through the SAME
     * shared persist as the webhook path so both converge on identical rows/events.
     * This is the entrypoint ConnectManager::createPayout funnels through.
     * $connectedAccountId is the acct the payout was created on behalf of.
     */
    public function syncFromResponse(
        string $gateway,
        GatewayResponse $response,
        ?string $connectedAccountId = null,
        ?string $tenantId = null,
    ): PaymentPayout {
        $raw = $response->raw();

        $reference = $response->gatewayReference();
        if (($reference === null || $reference === '') && is_string($raw['id'] ?? null)) {
            $reference = $raw['id'];
        }

        // The envelope keys the payout on gatewayReference; mirror it into the raw
        // id so persistPayout's identity extraction sees it.
        if (! is_string($raw['id'] ?? null) && is_string($reference)) {
            $raw['id'] = $reference;
        }

        $row = $this->persistPayout($gateway, $raw, $connectedAccountId, $tenantId);

        return $row ?? new PaymentPayout;
    }

    /**
     * Edge 2 (Money movement) — the SINGLE-OWNER write of payment_fees.refunded_amount
     * + the ApplicationFeeRefunded event, driven by ConnectManager::refundApplicationFee.
     * Upserts the fee_type='application_fee' row keyed on (gateway, gateway_reference=
     * the fee_ id) and accumulates refunded_amount (capped at the fee amount). A no-op
     * (still fires the event) when the fees module / refunded_amount column is absent —
     * Edge 1 keeps recording the fr_ as a 1:1 attribute on the refund row regardless,
     * so there is no double bookkeeping.
     */
    public function recordApplicationFeeRefund(
        string $gateway,
        string $applicationFeeReference,
        string $refundReference,
        Money $amount,
        ?string $tenantId = null,
    ): void {
        if ($this->schema->enabled('fees') && $this->columnFor('payment_fees', 'refunded_amount')) {
            $this->upsertApplicationFeeRefund($gateway, $applicationFeeReference, $amount, $tenantId);
        }

        DB::afterCommit(function () use ($applicationFeeReference, $refundReference, $amount): void {
            $this->events->dispatch(new ApplicationFeeRefunded($applicationFeeReference, $refundReference, $amount));
        });
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function persistPayout(
        string $gateway,
        array $object,
        ?string $connectedAccountId,
        ?string $tenantId,
    ): ?PaymentPayout {
        $reference = $object['id'] ?? null;
        $amount = $object['amount'] ?? null;
        $currency = $object['currency'] ?? null;

        if (! is_string($reference) || $reference === '' || ! is_numeric($amount) || ! is_string($currency)) {
            return null;
        }

        /** @var class-string<PaymentPayout> $class */
        $class = PaymentPayout::class;

        $fill = function (PaymentPayout $row) use ($gateway, $reference, $amount, $currency, $object, $connectedAccountId, $tenantId): void {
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

            // v2.0.0 Wave 5: distinguish a connected payout from a platform payout
            // (guarded — the column ships with the Wave-5 payouts ALTER). Never
            // clobber a set value with null (a redelivery lacking the acct context).
            if ($connectedAccountId !== null && $this->columnFor('payment_payouts', 'connected_account_id')) {
                $row->setAttribute('connected_account_id', $connectedAccountId);
            }

            if ($tenantId !== null) {
                $row->tenant_id = $tenantId;
            }
        };

        // Module off → hydrate but do not persist; an API caller still receives a
        // populated model and no event fires.
        if (! $this->schema->enabled('payouts')) {
            $row = new $class;
            $fill($row);

            return $row;
        }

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

        return $row;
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

    /**
     * Upsert the fee_type='application_fee' row (gateway, gateway_reference=fee_)
     * and accumulate refunded_amount (capped at the fee amount). A first-seen fee
     * (application_fee.* harvesting is deferred to v2.1) is created with its amount
     * defaulting to the refunded amount so refunded_amount never exceeds it.
     */
    private function upsertApplicationFeeRefund(
        string $gateway,
        string $applicationFeeReference,
        Money $amount,
        ?string $tenantId,
    ): void {
        /** @var class-string<PaymentFee> $class */
        $class = PaymentFee::class;

        $minor = $amount->minorUnits();

        $find = fn (): ?PaymentFee => $class::query()
            ->where('gateway', $gateway)
            ->where('gateway_reference', $applicationFeeReference)
            ->first();

        $fill = function (PaymentFee $row) use ($gateway, $applicationFeeReference, $amount, $minor, $tenantId): void {
            $isNew = ! $row->exists;

            $row->gateway = $gateway;
            $row->gateway_reference = $applicationFeeReference;
            $row->fee_type = 'application_fee';

            if ($isNew) {
                // First sight of this fee — default its face value to the clawback
                // (application_fee.* harvesting is v2.1) and the currency to the
                // refund's, so refunded_amount is always <= amount.
                $row->amount = $minor;
                $row->currency = strtoupper($amount->currency());
            }

            $cap = is_numeric($row->amount) ? (int) $row->amount : $minor;
            $existing = is_numeric($row->getAttribute('refunded_amount')) ? (int) $row->getAttribute('refunded_amount') : 0;
            $row->setAttribute('refunded_amount', min($cap, $existing + $minor));

            if ($tenantId !== null) {
                $row->tenant_id = $tenantId;
            }
        };

        $row = $find() ?? new $class;
        $fill($row);

        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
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

    /**
     * Probe (and memoize) whether a column exists on a payments-connection table.
     */
    private function columnFor(string $table, string $column): bool
    {
        $key = $table.'.'.$column;

        if (array_key_exists($key, $this->columnExists)) {
            return $this->columnExists[$key];
        }

        return $this->columnExists[$key] = (new PaymentPayout)
            ->getConnection()
            ->getSchemaBuilder()
            ->hasColumn($table, $column);
    }
}
