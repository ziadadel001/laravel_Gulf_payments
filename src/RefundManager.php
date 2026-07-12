<?php

declare(strict_types=1);

namespace Gulf\Payments;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Contracts\PaymentRepository;
use Gulf\Payments\Contracts\SupportsRefundManagement;
use Gulf\Payments\Data\FlowResult;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\RefundDetail;
use Gulf\Payments\Data\RefundQuery;
use Gulf\Payments\Data\RefundRequest;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\ChargeModel;
use Gulf\Payments\Enums\FlowResultType;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Enums\RefundReason;
use Gulf\Payments\Enums\RefundStatus;
use Gulf\Payments\Events\RefundCanceled;
use Gulf\Payments\Events\RefundCreated;
use Gulf\Payments\Events\RefundFailed;
use Gulf\Payments\Events\RefundSucceeded;
use Gulf\Payments\Exceptions\RefundException;
use Gulf\Payments\Models\PaymentRefund;
use Gulf\Payments\State\PaymentTransitioner;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The v2 refund sub-manager behind Payments::refunds().
 *
 * It is the BC-safe fluent + terminal surface for the complete refund
 * lifecycle (a builder-returning overload of the frozen refund() is impossible —
 * refund() already returns a PendingPayment on a 1-arg call). It routes to the
 * optional Contracts\SupportsRefundManagement side-interface when the resolved
 * driver implements it (and supports Capability::RefundManagement), and DEGRADES
 * to the frozen PaymentManager::refund() primitive otherwise.
 *
 * Enriched-path guarantees:
 *  - ROW-FIRST uuid7 idempotency: a payment_refunds row (idempotency_key) is
 *    persisted BEFORE the gateway call; a retry with the same key reuses the row
 *    (Stripe dedupes server-side), a second intended refund mints a fresh key and
 *    a new row — killing the v1 same-amount-partial limitation for this surface.
 *  - the amount ledger moves through the PaymentTransitioner (the sole ledger
 *    writer), which resolves partially_refunded vs refunded from the ledger.
 *  - cancel() is TIGHTENED to a requires_action refund only, and runs the
 *    RATIFIED reversal recompute (decrement amount_refunded back through the
 *    transitioner) — double-gated on the row moving FROM a countsAgainstCharge
 *    status and on schema.refunds being ON.
 *  - list() ALWAYS returns Collection<Data\RefundDetail> — hydrated from local
 *    rows when the module is ON (zero gateway calls), from listRefunds() when OFF.
 *
 * Reads/writes of the v2 payment_refunds columns are Schema::hasColumn-guarded so
 * an un-migrated v1 refunds table degrades gracefully.
 */
final class RefundManager
{
    /** @var array<string, bool> Memoized payment_refunds column presence. */
    private array $columnMemo = [];

    public function __construct(
        private readonly PaymentManager $manager,
        private readonly PaymentRepository $repository,
        private readonly GatewayManager $gateways,
        private readonly PaymentTransitioner $transitioner,
        private readonly Dispatcher $events,
        private readonly SchemaFeatures $schema,
    ) {}

    /**
     * Begin a fluent refund for the given payment uuid.
     */
    public function of(string $paymentUuid): RefundBuilder
    {
        return new RefundBuilder($this, $paymentUuid);
    }

    /**
     * Execute a fluent RefundBuilder. Routes to the side-interface (enriched) or
     * degrades to the frozen primitive; see the class docblock for guarantees.
     */
    public function executeBuilder(RefundBuilder $builder): PendingPayment
    {
        $uuid = $builder->paymentUuid();
        $record = $this->repository->findByUuid($uuid);

        if ($record === null) {
            throw RefundException::paymentNotFound($uuid);
        }

        $driver = $this->gateways->gateway($record->gateway());

        // Degrade-to-primitive when the driver lacks the side-interface: the
        // frozen refund() keeps its documented same-amount-partial limitation.
        // (The inline instanceof narrows $driver to SupportsRefundManagement below.)
        if (! $driver instanceof SupportsRefundManagement || ! $driver->supports(Capability::RefundManagement)) {
            return $this->manager->refund($uuid, $builder->amountValue(), $builder->reasonValue()?->value);
        }

        $tenantId = $record->tenantId();
        $appKey = $builder->idempotencyKeyValue() ?? (string) Str::uuid7();
        $effectiveKey = $this->gateways->effectiveIdempotencyKey($appKey, $tenantId);

        // MF-3 idempotent-replay guard: the row-first payment_refunds row (carrying
        // this idempotency_key) is persisted BEFORE the gateway call, so a row for
        // this exact key means a prior attempt already ran createRefund + moved the
        // forward ledger. Key the short-circuit off that persisted idempotency_key —
        // NOT off gateway_reference, which is stamped only AFTER applyForwardLedger
        // (a crash in that createRefund→stampRow window left it null and let the
        // retry re-run applyForwardLedger, DOUBLE-COUNTING the aggregate). Re-running
        // the gateway would be safe (Stripe dedupes on the same key); re-running the
        // ledger is not — so any existing row for the key short-circuits here.
        if ($effectiveKey !== null && $this->moduleOn() && $this->columnExists('idempotency_key')) {
            $existing = PaymentRefund::query()->where('idempotency_key', $effectiveKey)->first();

            if ($existing !== null) {
                return new PendingPayment(
                    new FlowResult(type: FlowResultType::Completed, status: $record->status()),
                    $record,
                );
            }
        }

        // THE refund-on-connect matrix (Wave 5, Edge 2c — ONE AUTHORITY): resolve the
        // charge model ONCE and derive EXACTLY the ratified connect params from it.
        [, $accountId, $refundApplicationFee, $reverseTransfer] = $this->resolveRefundOnConnect($record, $builder);
        [$paymentIntentReference, $chargeReference] = $this->resolveReferences($record, $builder->chargeReferenceValue(), $uuid);
        $amount = $builder->amountValue(); // null = full remaining

        // Row-first persist (module ON only).
        $row = $this->rowFirst($record, $effectiveKey, $amount, $chargeReference, $accountId, $builder->reasonValue());

        $request = new RefundRequest(
            paymentIntentReference: $paymentIntentReference,
            chargeReference: $chargeReference,
            amount: $amount,
            reason: $builder->reasonValue(),
            idempotencyKey: (string) ($effectiveKey ?? ''),
            refundApplicationFee: $refundApplicationFee,
            reverseTransfer: $reverseTransfer,
            accountId: $accountId,
            metadata: $builder->metadataValue(),
        );

        $detail = $driver->createRefund($request);

        $result = $this->applyForwardLedger($record, $detail);

        if ($row !== null) {
            $this->stampRow($row, $detail, $record);
        }

        return new PendingPayment($result, $record);
    }

    /**
     * List a payment's refunds. ALWAYS a Collection<Data\RefundDetail>:
     * local-first when the module is ON (zero gateway calls), from the gateway's
     * listRefunds() when OFF.
     *
     * @return Collection<int, RefundDetail>
     */
    public function list(string $paymentUuid): Collection
    {
        $record = $this->repository->findByUuid($paymentUuid);

        if ($record === null) {
            throw RefundException::paymentNotFound($paymentUuid);
        }

        if ($this->moduleOn()) {
            return PaymentRefund::query()
                ->where('payment_id', $record->id())
                ->orderBy('id')
                ->get()
                ->map(fn (PaymentRefund $row): RefundDetail => $this->detailFromRow($row, $record))
                ->values();
        }

        $driver = $this->gateways->gateway($record->gateway());

        if (! $driver instanceof SupportsRefundManagement) {
            return collect();
        }

        $query = new RefundQuery(
            paymentUuid: $paymentUuid,
            chargeReference: null,
            paymentIntentReference: $record->gatewayReference(),
            limit: 100,
            accountId: $this->connectedAccountIdFor($record),
        );

        /** @var array<int, RefundDetail> $refunds */
        $refunds = $driver->listRefunds($query);

        return collect($refunds);
    }

    /**
     * Retrieve a single refund by its re_ reference (gateway read).
     */
    public function retrieve(string $refundReference): RefundDetail
    {
        [$row, $record] = $this->locate($refundReference);
        $driver = $this->driverFor($record);

        if (! $driver instanceof SupportsRefundManagement) {
            throw RefundException::refundNotFound($refundReference);
        }

        // MINOR-3: thread the row's connected account so a refund created on a
        // connected account is retrievable through the manager (dormant-safe: null
        // when the column/value is absent).
        $accountId = $row !== null ? $this->readColumn($row, 'connected_account_id') : null;

        return $driver->retrieveRefund($refundReference, $accountId);
    }

    /**
     * Cancel a refund. TIGHTENED: only a requires_action refund is cancelable
     * (Stripe rejects canceling a pending refund) — any other status throws a
     * clear RefundException instead of forwarding a doomed call. On success the
     * ledger reversal recompute runs (module ON) and RefundCanceled fires.
     */
    public function cancel(string $refundReference): PendingPayment
    {
        [$row, $record] = $this->locate($refundReference);

        if ($row === null || ! $record instanceof PaymentRecord) {
            throw RefundException::refundNotFound($refundReference);
        }

        $driver = $this->driverFor($record);

        if (! $driver instanceof SupportsRefundManagement) {
            throw RefundException::refundNotFound($refundReference);
        }

        $status = RefundStatus::tryFrom((string) $row->status);

        if ($status !== RefundStatus::RequiresAction) {
            $label = $status instanceof RefundStatus ? $status->value : (string) $row->status;

            throw RefundException::notCancelable($refundReference, $label);
        }

        // MINOR-3: thread the row's connected account (dormant-safe: null when the
        // column/value is absent) so a connected-account refund is cancelable.
        $accountId = $this->readColumn($row, 'connected_account_id');

        $detail = $driver->cancelRefund($refundReference, $accountId);

        // Reverse the ledger FIRST (reads the row's pre-cancel status), THEN stamp
        // the row canceled + emit — so the gate sees the FROM-countsAgainstCharge
        // transition exactly once.
        $this->applyReversal($record, $row, $detail);
        $this->stampRow($row, $detail, $record);

        return new PendingPayment(
            new FlowResult(type: FlowResultType::Completed, status: $record->status()),
            $record,
        );
    }

    /**
     * Low-level create used by the builder's execute(). Kept public for callers
     * who assemble a RefundBuilder programmatically.
     */
    public function create(string $paymentUuid, RefundBuilder $builder): PendingPayment
    {
        return $this->executeBuilder($builder);
    }

    // --- internals ----------------------------------------------------------

    /**
     * Move the amount ledger forward for a just-created refund. Only counts
     * against the charge when the refund's status does (pending/requires_action/
     * succeeded); a synchronously failed/canceled refund leaves the ledger alone.
     */
    private function applyForwardLedger(PaymentRecord $record, RefundDetail $detail): FlowResult
    {
        if (! $detail->status->countsAgainstCharge()) {
            return new FlowResult(
                type: FlowResultType::Completed,
                status: $record->status(),
                raw: $detail->raw,
            );
        }

        // MF-3: serialize the read-compute-apply of the cumulative amount_refunded
        // under a payment-row lock so two concurrent distinct-key partial refunds
        // cannot both read the same base and lose an update (under-count). The
        // transitioner stays the SOLE ledger writer — this only wraps its call in a
        // locked transaction and re-reads the authoritative amount_refunded under
        // the lock before computing the cumulative.
        return DB::transaction(function () use ($record, $detail): FlowResult {
            $this->lockLedger($record);

            $cumulative = $record->amountRefunded()->plus($detail->amount);

            // Target Refunded triggers the transitioner's ledger-driven resolution of
            // partially_refunded vs refunded; gatewayReference stays null so the row's
            // pi_ is never overwritten with the re_.
            $result = new FlowResult(
                type: FlowResultType::Completed,
                status: PaymentStatus::Refunded,
                amountRefunded: $cumulative,
                raw: $detail->raw,
            );

            $this->transitioner->applyResult($record, $result, isInitiation: false, cause: 'manual');

            return $result;
        });
    }

    /**
     * MF-3: take a row lock on the payment and overlay its freshly-committed ledger
     * onto $record, so applyForwardLedger computes the cumulative amount_refunded
     * from the authoritative value under the lock rather than a possibly-stale
     * in-memory snapshot (closing the concurrent partial-refund lost-update window).
     * Best-effort: a non-Eloquent PaymentRecord (custom repository) keeps the
     * documented non-atomic behavior. A harmless no-op on SQLite; effective on
     * MySQL/Postgres — mirrors ConnectedAccountSync/TransferSync's lockForUpdate idiom.
     */
    private function lockLedger(PaymentRecord $record): void
    {
        if (! $record instanceof Model) {
            return;
        }

        $locked = $record->newQuery()
            ->whereKey($record->getKey())
            ->lockForUpdate()
            ->first();

        if ($locked instanceof Model) {
            $record->setRawAttributes($locked->getAttributes(), sync: true);
        }
    }

    /**
     * The RATIFIED reversal recompute: on a refund that FAILS or CANCELS, decrement
     * the parent's amount_refunded by this refund's amount, applied ONLY through
     * the transitioner. Double-gated: the row must currently COUNT against the
     * charge and the new status must NOT (so a redelivered fail/cancel cannot
     * double-decrement). Requires schema.refunds ON (the caller only reaches here
     * with a local row).
     */
    private function applyReversal(PaymentRecord $record, PaymentRefund $row, RefundDetail $detail): void
    {
        // Second gate: a reversal only applies when the refund's NEW (terminal)
        // status stops counting against the charge (failed/canceled). If it still
        // counts, there is nothing to reverse.
        if ($detail->status->countsAgainstCharge()) {
            return;
        }

        // MF-2: recompute $wasCounting from the FRESH persisted status under a row
        // lock — NOT the stale in-memory $row captured by locate() BEFORE the
        // cancelRefund() network call. A refund.updated(canceled)/refund.failed
        // webhook racing that network window may have ALREADY flipped the row
        // non-counting and decremented amount_refunded via RefundSync::syncLifecycle;
        // re-reading the persisted status here (the same fresh-oldStatus double-gate
        // the webhook path already uses) keeps the decrement EXACTLY once. If it is
        // already non-counting, skip. The lock is held through applyRefundReversal
        // (a no-op on SQLite; effective on MySQL/Postgres).
        DB::transaction(function () use ($record, $row): void {
            $fresh = PaymentRefund::query()
                ->whereKey($row->getKey())
                ->lockForUpdate()
                ->first();

            // If the row vanished mid-flight there is nothing to reverse; the
            // captured $row is the reversal subject otherwise.
            $subject = $fresh instanceof PaymentRefund ? $fresh : $row;

            $status = RefundStatus::tryFrom((string) $subject->status);

            if ($status === null || ! $status->countsAgainstCharge()) {
                // Already non-counting — a webhook won the race and decremented
                // already; skip so the decrement is not applied a second time.
                return;
            }

            // The transitioner's applyRefundReversal does the decrement + ledger-
            // driven status resolution across the ratified reversal edges (the sole
            // ledger writer stays sole).
            $this->transitioner->applyRefundReversal(
                $record,
                Money::ofMinor((int) $subject->amount, $record->currency()),
                cause: 'manual',
            );
        });
    }

    /**
     * Persist (or reuse) the row-first payment_refunds row keyed on the effective
     * idempotency key. Returns null when the module is off. Dispatches
     * RefundCreated (after commit) on a genuine new insert.
     */
    private function rowFirst(
        PaymentRecord $record,
        ?string $effectiveKey,
        ?Money $amount,
        ?string $chargeReference,
        ?string $accountId,
        ?RefundReason $reason,
    ): ?PaymentRefund {
        // MAJOR-3: an un-ALTERed v1 payment_refunds table declares gateway_reference
        // NOT NULL and lacks idempotency_key, so it cannot support the row-first
        // pending insert. Skip row-first entirely and RETURN NULL — the caller then
        // falls through to exactly the module-OFF path (enriched createRefund, no
        // local row) instead of fataling with a QueryException on the NULL insert.
        if (! $this->moduleOn() || ! $this->columnExists('idempotency_key')) {
            return null;
        }

        // Reuse an existing row for this key (a retry of the same intended refund).
        // idempotency_key presence is already guaranteed by the guard above.
        if ($effectiveKey !== null) {
            $existing = PaymentRefund::query()->where('idempotency_key', $effectiveKey)->first();

            if ($existing !== null) {
                return $existing;
            }
        }

        $amountMinor = $amount?->minorUnits() ?? $record->amountCaptured()->minorUnits();

        $row = new PaymentRefund;
        $row->uuid = (string) Str::orderedUuid();
        $row->payment_id = (int) $record->id();
        $row->gateway = $record->gateway();
        $row->gateway_reference = null;
        $row->amount = $amountMinor;
        $row->currency = $record->currency();
        $row->status = RefundStatus::Pending->value;
        $row->reason = $reason?->value;
        $row->tenant_id = $record->tenantId();
        $this->setIfColumn($row, 'idempotency_key', $effectiveKey);
        $this->setIfColumn($row, 'charge_reference', $chargeReference);
        $this->setIfColumn($row, 'connected_account_id', $accountId);

        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            // A concurrent retry inserted the same key first — adopt it.
            $winner = $effectiveKey !== null && $this->columnExists('idempotency_key')
                ? PaymentRefund::query()->where('idempotency_key', $effectiveKey)->first()
                : null;

            return $winner ?? $row;
        }

        $this->dispatchAfterCommit(new RefundCreated($row));

        return $row;
    }

    /**
     * Stamp the row with the gateway's re_ + terminal attributes, and emit the
     * matching terminal event (RefundSucceeded/Failed/Canceled). Handles the
     * webhook race where RefundSync already inserted a row for this re_.
     */
    private function stampRow(PaymentRefund $row, RefundDetail $detail, PaymentRecord $record): void
    {
        $fill = function (PaymentRefund $target) use ($detail): void {
            $target->gateway_reference = $detail->refundReference;
            $target->amount = $detail->amount->minorUnits();
            $target->currency = $detail->amount->currency();
            $target->status = $detail->status->value;

            if ($detail->reason !== null) {
                $target->reason = $detail->reason->value;
            }

            $this->setIfColumn($target, 'failure_reason', $detail->failureReason);
            $this->setIfColumn($target, 'application_fee_refund', $detail->applicationFeeRefund);
            $this->setIfColumn($target, 'transfer_reversal', $detail->transferReversal);

            if ($detail->connectedAccountId !== null) {
                $this->setIfColumn($target, 'connected_account_id', $detail->connectedAccountId);
            }

            if ($detail->status === RefundStatus::Canceled && $this->columnExists('canceled_at')) {
                $target->setAttribute('canceled_at', now());
            }
        };

        // NIT-1: capture the target row's PRE-fill status so the terminal event
        // fires only on a genuine status change (mirrors syncLifecycle's guard).
        $previousStatus = RefundStatus::tryFrom((string) $row->status);

        $fill($row);

        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            // RefundSync (webhook) already inserted a row for this re_ — adopt the
            // winner, re-apply our columns, and drop our orphan pending row.
            $winner = PaymentRefund::query()
                ->where('gateway', $record->gateway())
                ->where('gateway_reference', $detail->refundReference)
                ->first();

            if ($winner !== null && $winner->getKey() !== $row->getKey()) {
                $previousStatus = RefundStatus::tryFrom((string) $winner->status);
                $fill($winner);

                // MAJOR-1: carry the orphan row-first row's idempotency key onto the
                // adopted winner (only when the winner has none) so a later retry
                // with the same key finds the winner and short-circuits instead of
                // re-inserting + re-applying the forward ledger.
                if ($this->readColumn($winner, 'idempotency_key') === null) {
                    $this->setIfColumn($winner, 'idempotency_key', $this->readColumn($row, 'idempotency_key'));
                }

                // Drop the orphan FIRST — it still holds the UNIQUE idempotency key
                // the winner is about to adopt, so the winner's save would otherwise
                // collide on the idempotency_key index.
                PaymentRefund::query()->whereKey($row->getKey())->delete();
                $winner->save();
                $row = $winner;
            }
        }

        // NIT-1: an API-path stamp racing a webhook that already terminal-ized the
        // row must not double-fire — emit only when the status actually changed.
        $event = $detail->status !== $previousStatus
            ? match ($detail->status) {
                RefundStatus::Succeeded => new RefundSucceeded($row),
                RefundStatus::Failed => new RefundFailed($row),
                RefundStatus::Canceled => new RefundCanceled($row),
                default => null,
            }
        : null;

        if ($event !== null) {
            $this->dispatchAfterCommit($event);
        }
    }

    /**
     * Hydrate a Data\RefundDetail from a local PaymentRefund row (list local-first).
     */
    private function detailFromRow(PaymentRefund $row, PaymentRecord $record): RefundDetail
    {
        $status = RefundStatus::tryFrom((string) $row->status) ?? RefundStatus::Pending;
        $reasonValue = $row->reason;
        $reason = is_string($reasonValue) ? RefundReason::tryFrom($reasonValue) : null;

        return new RefundDetail(
            refundReference: (string) ($row->gateway_reference ?? ''),
            gatewayReference: (string) ($record->gatewayReference() ?? ''),
            chargeReference: $this->readColumn($row, 'charge_reference'),
            amount: Money::ofMinor((int) $row->amount, (string) $row->currency),
            status: $status,
            reason: $reason,
            failureReason: $this->readColumn($row, 'failure_reason'),
            applicationFeeRefund: $this->readColumn($row, 'application_fee_refund'),
            transferReversal: $this->readColumn($row, 'transfer_reversal'),
            connectedAccountId: $this->readColumn($row, 'connected_account_id'),
        );
    }

    /**
     * Resolve the (pi_ XOR charge) references for a RefundRequest. When a specific
     * charge was requested it wins; otherwise the payment's pi_ is used.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveReferences(PaymentRecord $record, ?string $chargeReference, string $uuid): array
    {
        if ($chargeReference !== null && $chargeReference !== '') {
            return [null, $chargeReference];
        }

        $pi = $record->gatewayReference();

        if ($pi === null || $pi === '') {
            throw RefundException::noReference($uuid);
        }

        return [$pi, null];
    }

    /**
     * Locate a refund row (and its parent payment) by re_. Returns [null, null]
     * when the module is off or the refund is not locally known.
     *
     * @return array{0: ?PaymentRefund, 1: ?PaymentRecord}
     */
    private function locate(string $refundReference): array
    {
        if (! $this->moduleOn()) {
            return [null, null];
        }

        $row = PaymentRefund::query()->where('gateway_reference', $refundReference)->first();

        if ($row === null) {
            return [null, null];
        }

        /** @var PaymentRecord|null $record */
        $record = $row->payment;

        return [$row, $record];
    }

    private function driverFor(?PaymentRecord $record): GatewayDriver
    {
        return $this->gateways->gateway($record?->gateway());
    }

    /**
     * The connected-account id to create the refund under (direct charges).
     * DORMANT this wave: a hasColumn-guarded read of Edge 2's
     * payments.connected_account_id — returns null until that column ships, so
     * ->onConnectedAccount() is the explicit override for now.
     */
    private function connectedAccountIdFor(PaymentRecord $record): ?string
    {
        if ($record instanceof Model
            && $record->getConnection()->getSchemaBuilder()->hasColumn($record->getTable(), 'connected_account_id')) {
            $value = $record->getAttribute('connected_account_id');

            return is_string($value) && $value !== '' ? $value : null;
        }

        return null;
    }

    /**
     * THE refund-on-connect matrix (v2.0.0 Wave 5, Edge 2c — the cross-edge finale;
     * ONE AUTHORITY). Deterministically resolves the Stripe Connect charge model of
     * this refund and derives EXACTLY the ratified gateway params from it, wiring the
     * Wave-1 dormant RefundRequest flags (refundApplicationFee / reverseTransfer /
     * accountId) LIVE against Edge 2's persisted connected_account_id context:
     *
     *  - DIRECT (pi_/ch_ ON the connected account) — resolved when the builder pins
     *    an ->onConnectedAccount() acct OR the persisted payments.connected_account_id
     *    is set. Emits opts['stripe_account']=acct_ + refund_application_fee (DEFAULT
     *    true), and NEVER reverse_transfer (no transfer exists on a direct charge).
     *  - DESTINATION (pi_ on the PLATFORM, transfer_data[destination]) — resolved when
     *    the caller flags ->reverseTransfer(). Emits reverse_transfer=true +
     *    refund_application_fee (DEFAULT true) on the PLATFORM (NO Stripe-Account
     *    header) — claws back the transfer AND the fee together.
     *  - SEPARATE charges+transfers / plain PLATFORM charge — neither signal present.
     *    A plain platform refund (no header, no reverse_transfer). Clawing back a
     *    separate transfer is EXPLICITLY Payments::connect()->reverseTransfer(), NEVER
     *    a refund param; refund_application_fee DEFAULTS false here.
     *
     * TRI-STATE refund_application_fee (R-REFUND-SEMANTIC): the "DEFAULT" above applies
     * ONLY when the builder leaves ->refundApplicationFee() UNSET (null). An EXPLICIT
     * ->refundApplicationFee(false) is RESPECTED on EVERY row — keeping the platform
     * fee on a customer-fault direct/destination refund is a legitimate policy (and
     * Stripe's own API default is false), so the matrix never silently overrides it.
     *
     * DIRECT wins over DESTINATION when both signals are present (a direct-charge acct
     * has no platform transfer to reverse). The resolved acct also stamps the refund
     * row's connected_account_id so retrieve()/cancel() replay the same header.
     *
     * @return array{0: ?ChargeModel, 1: ?string, 2: bool, 3: bool}
     */
    private function resolveRefundOnConnect(PaymentRecord $record, RefundBuilder $builder): array
    {
        $account = $builder->connectedAccountValue() ?? $this->connectedAccountIdFor($record);

        // TRI-STATE refund_application_fee (R-REFUND-SEMANTIC): null = UNSET, so the
        // matrix supplies its ratified DEFAULT; an EXPLICIT true/false is RESPECTED
        // and passed through — keeping the platform fee on a customer-fault refund
        // (->refundApplicationFee(false)) is a legitimate policy and is also Stripe's
        // own default, so it must NEVER be silently overridden to true.
        $explicitFee = $builder->refundApplicationFeeValue();

        if ($account !== null) {
            // DIRECT: default TRUE when unset; an explicit false/true wins.
            return [ChargeModel::Direct, $account, $explicitFee ?? true, false];
        }

        if ($builder->reverseTransferValue()) {
            // DESTINATION: default TRUE when unset; an explicit false/true wins.
            return [ChargeModel::Destination, null, $explicitFee ?? true, true];
        }

        // SEPARATE / plain platform: default FALSE (unset) — the explicit value is
        // still honored for a caller that opts in on a separate charge.
        return [null, null, $explicitFee ?? false, false];
    }

    private function moduleOn(): bool
    {
        return $this->schema->enabled('refunds');
    }

    /**
     * Set a v2 column on a refund row only when it exists (hasColumn-guarded).
     */
    private function setIfColumn(PaymentRefund $row, string $column, ?string $value): void
    {
        if ($this->columnExists($column)) {
            $row->setAttribute($column, $value);
        }
    }

    /**
     * Read a v2 column from a refund row only when it exists; null otherwise.
     */
    private function readColumn(PaymentRefund $row, string $column): ?string
    {
        if (! $this->columnExists($column)) {
            return null;
        }

        $value = $row->getAttribute($column);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function columnExists(string $column): bool
    {
        return $this->columnMemo[$column] ??= (function () use ($column): bool {
            $model = new PaymentRefund;

            return $model->getConnection()
                ->getSchemaBuilder()
                ->hasColumn($model->getTable(), $column);
        })();
    }

    private function dispatchAfterCommit(object $event): void
    {
        DB::afterCommit(function () use ($event): void {
            $this->events->dispatch($event);
        });
    }
}
