<?php

declare(strict_types=1);

namespace Gulf\Payments\Services;

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Events\TransferCreated;
use Gulf\Payments\Events\TransferReversed;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentTransfer;
use Gulf\Payments\Support\Redactor;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * v2.0.0 Wave 5 (Money movement, Edge 2c): the SOLE writer of payment_transfers
 * (module 'transfers').
 *
 * TWO convergent write sites route here so a given Stripe transfer (tr_...) is
 * upserted IDENTICALLY no matter which observes it first:
 *  - the API path — ConnectManager's transfer / reverseTransfer / retrieveTransfer
 *    ops, from the driver's Data\GatewayResponse envelope (via syncFromResponse);
 *  - the webhook path — transfer.created / transfer.reversed / transfer.updated,
 *    routed here PAYOUT-CLASS-STYLE by WebhookController's connect side branch
 *    (own claim-first dedupe slot; it NEVER reaches the transitioner and NEVER
 *    findByReference a payments row — §5.4). transfer.updated is a PURE upsert of
 *    amount_reversed/status; it is NEVER a payment mutation.
 *
 * Identity is (gateway, gateway_reference) — the gateway's own globally-unique
 * "tr_..." — matching the RefundSync/ConnectedAccountSync atomic-upsert idiom
 * (find / fill / save / catch UniqueConstraintViolation / refetch-by-reference),
 * so calling this from more than one site for the same transfer is idempotent.
 *
 * AFTER-COMMIT EVENTS:
 *  - TransferCreated on a genuine INSERT.
 *  - TransferReversed — FIRES ONLY on a genuine reversal INCREASE (amount_reversed
 *    grew past the stored high-water mark), carrying the DELTA reversed in this
 *    transition (not the cumulative total), so a partial-then-full reversal fires
 *    twice with each increment and a redelivered transfer.reversed / a steady-state
 *    transfer.updated does NOT refire. MONOTONIC (R-REVERSE): Stripe transfers carry
 *    no natural monotonic cursor, so the stored amount_reversed is a HIGH-WATER MARK
 *    — the incoming total is floored at max(incoming, stored) and the persisted
 *    status + the reversal delta are derived from that floored value, so an
 *    OUT-OF-ORDER transfer.updated can neither regress amount_reversed, flip
 *    'reversed' back to 'partially_reversed', nor fire a spurious delta. On a partial
 *    table lacking the amount_reversed column the high-water mark cannot be tracked,
 *    so the reversal event is SKIPPED (never fired with a double-counting cumulative).
 *    CONCURRENCY-SAFE (the Wave-3 lesson): the before-snapshot (amount_reversed) is
 *    read under a row lock (lockForUpdate) inside the upsert transaction, so a
 *    concurrent distinct-event writer serializes behind it and reads the
 *    already-applied total; and the insert-race adopt path RECOMPUTES the
 *    before-snapshot (and re-floors) from the WINNING row — so neither a concurrent
 *    update nor an insert race can double-fire (or miss) the reversal delta.
 *
 * Back-ref: payment_id is set best-effort when source_transaction (ch_) maps to a
 * platform payment, so a reversal reconciles against the original ledger; the
 * lookup is guarded (module/table/column) and NEVER clobbers an existing binding.
 *
 * Every column write is Schema::hasColumn-guarded (R1 lesson); raw/metadata are
 * Redactor-scrubbed at rest. A no-op (module off) leaves the row hydrated but
 * unsaved so an API caller still receives a populated model.
 */
final class TransferSync
{
    /**
     * Per-instance memo of hasColumn() probes for the transfer columns.
     *
     * @var array<string, bool>
     */
    private array $columnExists = [];

    public function __construct(
        private readonly SchemaFeatures $schema,
        private readonly Dispatcher $events,
        private readonly Redactor $redactor,
    ) {}

    /**
     * The API path (envelope form): upsert a transfer from a driver
     * GatewayResponse whose raw() is the untouched Stripe Transfer object, routed
     * through the SAME shared locked persist() as the webhook path so both paths
     * converge on identical rows/events. This is the entrypoint ConnectManager's
     * transfer op funnels through — the manager never re-projects the envelope
     * just to persist it.
     */
    public function syncFromResponse(
        string $gateway,
        GatewayResponse $response,
        ?string $tenantId = null,
    ): PaymentTransfer {
        $raw = $response->raw();

        $reference = $response->gatewayReference();
        if (($reference === null || $reference === '') && is_string($raw['id'] ?? null)) {
            $reference = $raw['id'];
        }

        return $this->persistFromObject($gateway, (string) ($reference ?? ''), $raw, $tenantId);
    }

    /**
     * The connect webhook entrypoint (payout-class-style): routes transfer.created
     * to an insert and transfer.reversed / transfer.updated to a PURE upsert of
     * amount_reversed/status. Returns false (no-op) when the module is off or the
     * payload carries no usable transfer reference. NEVER touches the transitioner
     * and NEVER mutates a payment row (§5.4).
     */
    public function syncFromWebhook(string $gateway, NormalizedEvent $event, ?string $tenantId = null): bool
    {
        if (! $this->schema->enabled('transfers')) {
            return false;
        }

        $object = $event->raw['data']['object'] ?? null;

        if (! is_array($object)) {
            return false;
        }

        $reference = is_string($object['id'] ?? null) ? $object['id'] : null;

        if ($reference === null || $reference === '') {
            return false;
        }

        $this->persistFromObject($gateway, $reference, $object, $tenantId);

        return true;
    }

    // --- internals ----------------------------------------------------------

    /**
     * Project a raw transfer object (Stripe Transfer shape) into the persist
     * fields and route them through the shared locked upsert.
     *
     * @param  array<string, mixed>  $object
     */
    private function persistFromObject(
        string $gateway,
        string $reference,
        array $object,
        ?string $tenantId,
    ): PaymentTransfer {
        $amount = is_numeric($object['amount'] ?? null) ? (int) $object['amount'] : null;
        $currency = is_string($object['currency'] ?? null) ? strtoupper($object['currency']) : null;
        $amountReversed = is_numeric($object['amount_reversed'] ?? null) ? (int) $object['amount_reversed'] : 0;
        $destination = $this->stringOrNull($object['destination'] ?? null);
        $transferGroup = $this->stringOrNull($object['transfer_group'] ?? null);
        $sourceTransaction = $this->stringOrNull($object['source_transaction'] ?? null);
        $status = $this->deriveStatus($object, $amount, $amountReversed);
        $metadata = is_array($object['metadata'] ?? null) ? $object['metadata'] : null;

        return $this->persist(
            gateway: $gateway,
            reference: $reference,
            amount: $amount,
            currency: $currency,
            amountReversed: $amountReversed,
            destination: $destination,
            transferGroup: $transferGroup,
            sourceTransaction: $sourceTransaction,
            status: $status,
            raw: $object,
            metadata: $metadata,
            tenantId: $tenantId,
        );
    }

    /**
     * The shared atomic upsert + before/after event derivation for both the API
     * and webhook paths.
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>|null  $metadata
     */
    private function persist(
        string $gateway,
        string $reference,
        ?int $amount,
        ?string $currency,
        int $amountReversed,
        ?string $destination,
        ?string $transferGroup,
        ?string $sourceTransaction,
        ?string $status,
        array $raw,
        ?array $metadata,
        ?string $tenantId,
    ): PaymentTransfer {
        /** @var class-string<PaymentTransfer> $class */
        $class = PaymentTransfer::class;

        // Resolve the platform payment back-ref ONCE (best-effort, guarded) so the
        // fill closure can bind payment_id without clobbering an existing binding.
        $paymentId = $this->resolvePaymentId($gateway, $sourceTransaction, $tenantId);

        // The floored amount_reversed + status derived from it are computed by the
        // caller (inside the locked transaction, from the before-snapshot) and
        // passed in, so a stale-lower delivery can never regress the stored total
        // or flip 'reversed' back to 'partially_reversed' (R-REVERSE).
        $fill = function (PaymentTransfer $row, int $effectiveReversed, ?string $effectiveStatus) use (
            $gateway, $reference, $amount, $currency, $destination,
            $transferGroup, $sourceTransaction, $raw, $metadata, $tenantId, $paymentId,
        ): void {
            $row->uuid = $row->uuid ?? (string) Str::orderedUuid();
            $row->gateway = $gateway;
            $row->gateway_reference = $reference;
            $row->tenant_id = $tenantId;

            // amount/currency are NOT NULL; only (re)write them when the payload
            // actually carries them, so a sparse update never nulls an insert's
            // amount. On a first insert lacking amount the DB default/guard applies.
            if ($amount !== null) {
                $this->setIfColumn($row, 'amount', $amount);
            }

            if ($currency !== null) {
                $this->setIfColumn($row, 'currency', $currency);
            }

            $this->setIfColumn($row, 'amount_reversed', $effectiveReversed);
            $this->setIfColumn($row, 'connected_account_id', $destination);
            $this->setIfColumn($row, 'transfer_group', $transferGroup);
            $this->setIfColumn($row, 'source_transaction', $sourceTransaction);
            $this->setIfColumn($row, 'status', $effectiveStatus);
            $this->setIfColumn($row, 'raw', $this->redactor->redact($raw));

            if ($metadata !== null) {
                $this->setIfColumn($row, 'metadata', $metadata);
            }

            // Bind the platform payment back-ref only when resolved AND not already
            // bound — never clobber an existing binding (adopt-on-race).
            if ($paymentId !== null && $row->payment_id === null) {
                $this->setIfColumn($row, 'payment_id', $paymentId);
            }
        };

        // Module off → hydrate but do not persist; an API caller still receives a
        // populated model and no event fires. No stored row exists, so the floor is
        // a no-op (the incoming reversed IS the effective value) and the caller-
        // derived $status stands.
        if (! $this->schema->enabled('transfers')) {
            $row = new $class;
            $fill($row, $amountReversed, $status);

            return $row;
        }

        // Serialize the before-snapshot (amount_reversed) with the write: the read
        // + upsert + event derivation run inside ONE transaction, and the pre-fill
        // read takes a row lock so a concurrent distinct-event writer BLOCKS until
        // this commits and then reads the already-applied total. The webhook path
        // nests this inside WebhookController's transaction (the lock holds to the
        // outer commit); the API path gets its OWN transaction here — so BOTH paths
        // funnel through the SAME locked persist(). (lockForUpdate is a harmless
        // no-op on SQLite; correct on MySQL/Postgres.)
        /** @var PaymentTransfer $row */
        $row = DB::transaction(function () use (
            $class, $gateway, $reference, $fill, $amount, $amountReversed, $raw, $currency,
        ): PaymentTransfer {
            $existing = $this->findByReference($gateway, $reference, lock: true);

            $beforeReversed = $this->reversedOf($existing);
            $beforeCurrency = $existing !== null && is_string($existing->currency) ? $existing->currency : null;

            // MONOTONIC FLOOR (R-REVERSE): Stripe transfers carry NO natural
            // monotonic cursor, so an OUT-OF-ORDER transfer.updated redelivered
            // AFTER a later reversal would otherwise regress the stored
            // amount_reversed AND flip a fully-'reversed' row back to
            // 'partially_reversed' (and local-first listTransfers would then serve
            // the regressed row). Floor the incoming total at the stored high-water
            // mark, and DERIVE both the persisted status and the reversal DELTA from
            // the FLOORED value — so 'reversed' is STICKY and a stale-lower delivery
            // is a no-op (delta 0 → no event).
            $effectiveReversed = max($amountReversed, $beforeReversed);
            $effectiveStatus = $this->deriveStatus($raw, $amount, $effectiveReversed);

            $isNew = $existing === null;
            $row = $existing ?? new $class;
            $fill($row, $effectiveReversed, $effectiveStatus);

            try {
                $row->save();
            } catch (UniqueConstraintViolationException) {
                // A concurrent upsert of the same (gateway, gateway_reference) won
                // the insert race — refetch by the globally-unique reference and
                // update. Recompute the before-snapshot from the WINNER's ACTUAL
                // prior state (its amount_reversed may already be advanced) BEFORE
                // re-flooring + re-filling, so the adopting loser fires exactly the
                // incremental reversal delta the winner did not already own.
                $winner = $this->findByReference($gateway, $reference, lock: true);
                $beforeReversed = $this->reversedOf($winner);
                $beforeCurrency = $winner !== null && is_string($winner->currency) ? $winner->currency : $beforeCurrency;
                $effectiveReversed = max($amountReversed, $beforeReversed);
                $effectiveStatus = $this->deriveStatus($raw, $amount, $effectiveReversed);
                $row = $winner ?? new $class;
                $fill($row, $effectiveReversed, $effectiveStatus);
                $row->save();
                $isNew = false;
            }

            if ($isNew) {
                $this->dispatchAfterCommit(new TransferCreated($row));
            }

            // Reversal fires ONLY on a genuine INCREASE past the high-water mark,
            // carrying the FLOORED delta — so a stale-lower / redelivered payload
            // fires nothing. GUARDED on the amount_reversed column (R1 lesson): a
            // partial table lacking it cannot track the cumulative high-water mark
            // (reversedOf() pins beforeReversed at 0), so the delta would be the
            // CUMULATIVE total on every delivery and double-count — skip the reversal
            // event/accounting entirely there rather than fire a wrong amount.
            $delta = max(0, $effectiveReversed - $beforeReversed);

            if ($delta > 0 && $this->hasColumn('amount_reversed')) {
                $reversalCurrency = $currency ?? $beforeCurrency ?? (is_string($row->currency) ? $row->currency : null);

                if ($reversalCurrency !== null) {
                    $this->dispatchAfterCommit(
                        new TransferReversed($row, Money::ofMinor($delta, $reversalCurrency)),
                    );
                }
            }

            return $row;
        });

        return $row;
    }

    /**
     * Best-effort back-ref: the platform payments.id whose gateway_reference
     * matches the transfer's source_transaction (ch_). Guarded three ways — off
     * when there is no source_transaction, when the payment_id column is absent
     * (partial table), or when the lookup finds nothing — so it NEVER fatals and a
     * transfer_group / independent transfer simply persists with a null payment_id.
     * Tenant-scoped when a tenant id is supplied.
     */
    private function resolvePaymentId(string $gateway, ?string $sourceTransaction, ?string $tenantId): ?int
    {
        if ($sourceTransaction === null || $sourceTransaction === '' || ! $this->hasColumn('payment_id')) {
            return null;
        }

        $query = Payment::query()
            ->where('gateway', $gateway)
            ->where('gateway_reference', $sourceTransaction);

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        $id = $query->value('id');

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * Locate the row for a globally-unique (gateway, gateway_reference). When
     * $lock is true the SELECT takes a row lock so a concurrent distinct-event
     * writer serializes behind it inside the enclosing transaction (no-op on
     * SQLite; effective on MySQL/Postgres).
     */
    private function findByReference(string $gateway, string $reference, bool $lock = false): ?PaymentTransfer
    {
        /** @var class-string<PaymentTransfer> $class */
        $class = PaymentTransfer::class;

        $query = $class::query()
            ->where('gateway', $gateway)
            ->where('gateway_reference', $reference);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    private function reversedOf(?PaymentTransfer $row): int
    {
        return $row !== null && is_numeric($row->amount_reversed) ? (int) $row->amount_reversed : 0;
    }

    /**
     * Derive a coarse transfer status when the payload does not carry one. Stripe's
     * Transfer object has no native status field, so it is inferred from the
     * reversal totals; a gateway that DOES send status passes it through verbatim.
     *
     * $amountReversed is the FLOORED (high-water-mark) reversal total in the persist
     * path, so an out-of-order transfer.updated can never flip a fully-'reversed'
     * row back to 'partially_reversed' (R-REVERSE).
     *
     * @param  array<string, mixed>  $object
     */
    private function deriveStatus(array $object, ?int $amount, int $amountReversed): string
    {
        if (is_string($object['status'] ?? null) && $object['status'] !== '') {
            return $object['status'];
        }

        if ($amountReversed > 0) {
            if ($amount !== null && $amountReversed >= $amount) {
                return 'reversed';
            }

            return 'partially_reversed';
        }

        return 'paid';
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Set a column only when it exists (hasColumn-guarded), so a partial/
     * un-migrated table is never written a column it lacks (R1 lesson).
     */
    private function setIfColumn(PaymentTransfer $row, string $column, mixed $value): void
    {
        if ($this->hasColumn($column)) {
            $row->setAttribute($column, $value);
        }
    }

    /**
     * Probe (and memoize) whether a payment_transfers column exists on the
     * payments connection.
     */
    private function hasColumn(string $column): bool
    {
        if (array_key_exists($column, $this->columnExists)) {
            return $this->columnExists[$column];
        }

        $table = $this->schema->tableFor('transfers') ?? 'payment_transfers';

        return $this->columnExists[$column] = (new PaymentTransfer)
            ->getConnection()
            ->getSchemaBuilder()
            ->hasColumn($table, $column);
    }

    private function dispatchAfterCommit(object $event): void
    {
        DB::afterCommit(function () use ($event): void {
            $this->events->dispatch($event);
        });
    }
}
