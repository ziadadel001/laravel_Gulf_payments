<?php

declare(strict_types=1);

namespace Gulf\Payments\Services;

use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\PaymentMethodResult;
use Gulf\Payments\Events\PaymentMethodAttached;
use Gulf\Payments\Events\PaymentMethodDetached;
use Gulf\Payments\Events\PaymentMethodUpdated;
use Gulf\Payments\Models\PaymentCustomer;
use Gulf\Payments\Models\PaymentMethod;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * v2.0.0 Wave 2: the SOLE writer of payment_methods (module 'vault').
 *
 * FOUR convergent write sites route here so a given vault entry is upserted
 * IDENTICALLY no matter which observes it first:
 *  - the attach op — CustomerManager::attach, from the driver's PaymentMethodResult;
 *  - the detach op — CustomerManager::detach;
 *  - the payment_method.* webhook SIDE BRANCH (attached / detached /
 *    automatically_updated) — never reaches the transitioner, never
 *    findByReference a payments row;
 *  - the enriched save path — PaymentManager::recordSavedPaymentMethod (the
 *    refactor target of the old private upsertPaymentMethod).
 *
 * Identity is (gateway, gateway_reference, tenant_id) — the gateway's own
 * "pm_..." — via the RefundSync find/fill/save/catch-UniqueConstraintViolation/
 * refetch atomic-upsert idiom, so calling from more than one site is idempotent.
 *
 * This CLOSES the v1 vault card-detail null limitation (known-limitations.md
 * caveat #2): the already-present-but-null brand/last4/exp_month/exp_year/
 * fingerprint/type columns are populated from a PaymentMethodResult (the driver's
 * retrievePaymentMethod enrichment). is_default is one-per-(payment_customer_id,
 * gateway, tenant_id), enforced by setDefault()'s clear-others-then-set inside a
 * SINGLE transaction. Every column write is Schema::hasColumn-guarded. Fires
 * PaymentMethodAttached / Detached / Updated via DB::afterCommit.
 */
final class VaultSync
{
    /**
     * Per-instance memo of hasColumn() probes for the vault columns.
     *
     * @var array<string, bool>
     */
    private array $columnExists = [];

    public function __construct(
        private readonly SchemaFeatures $schema,
        private readonly Dispatcher $events,
    ) {}

    /**
     * The enriched save path (PaymentManager::recordSavedPaymentMethod). Upserts
     * the vault row for a just-saved pm_ keyed off the payment record's own
     * gateway/tenant, optionally enriching the card columns from $detail. A no-op
     * (returns null) when the 'vault' module is off — exactly the pre-refactor
     * behavior (PaymentManager only called the old upsertPaymentMethod when the
     * module was on).
     */
    public function syncSaved(
        PaymentRecord $record,
        string $reference,
        int|string|null $customerId = null,
        ?PaymentMethodResult $detail = null,
    ): ?PaymentMethod {
        if ($reference === '' || ! $this->schema->enabled('vault')) {
            return null;
        }

        $fill = function (PaymentMethod $row) use ($record, $reference, $customerId, $detail): void {
            $row->uuid = $row->uuid ?? (string) Str::orderedUuid();
            $row->gateway = $record->gateway();
            $row->gateway_reference = $reference;
            $row->tenant_id = $record->tenantId();

            if ($customerId !== null) {
                $row->payment_customer_id = (int) $customerId;
            }

            if ($detail !== null) {
                $this->applyCardColumns($row, $detail);
            }
        };

        [$row, $isNew] = $this->upsert($record->gateway(), $reference, $record->tenantId(), $fill);

        $this->dispatchAfterCommit($isNew ? new PaymentMethodAttached($row) : new PaymentMethodUpdated($row));

        return $row;
    }

    /**
     * The attach op (CustomerManager::attach). Upserts + enriches the vault row
     * from the driver's PaymentMethodResult; resolves the local
     * payment_customer_id from the result's customerReference when not supplied.
     * Fires PaymentMethodAttached on a genuine insert, PaymentMethodUpdated on a
     * converging update.
     */
    public function syncAttached(
        string $gateway,
        PaymentMethodResult $pm,
        ?string $tenantId = null,
        int|string|null $customerId = null,
    ): ?PaymentMethod {
        if ($pm->reference === '' || ! $this->schema->enabled('vault')) {
            return null;
        }

        $customerId ??= $this->resolveCustomerId($gateway, $pm->customerReference, $tenantId);

        $fill = function (PaymentMethod $row) use ($gateway, $pm, $tenantId, $customerId): void {
            $row->uuid = $row->uuid ?? (string) Str::orderedUuid();
            $row->gateway = $gateway;
            $row->gateway_reference = $pm->reference;
            $row->tenant_id = $tenantId;

            if ($customerId !== null) {
                $row->payment_customer_id = (int) $customerId;
            }

            $this->applyCardColumns($row, $pm);
        };

        [$row, $isNew] = $this->upsert($gateway, $pm->reference, $tenantId, $fill);

        $this->dispatchAfterCommit($isNew ? new PaymentMethodAttached($row) : new PaymentMethodUpdated($row));

        return $row;
    }

    /**
     * The detach op (CustomerManager::detach) and the payment_method.detached
     * webhook converge here. Removes the local vault row and fires
     * PaymentMethodDetached (after commit). Idempotent: an absent row is a no-op
     * (returns null) so a redelivery / converging site never double-fires.
     */
    public function syncDetached(string $gateway, string $reference, ?string $tenantId = null): ?PaymentMethod
    {
        if ($reference === '' || ! $this->schema->enabled('vault')) {
            return null;
        }

        $row = PaymentMethod::query()
            ->where('gateway', $gateway)
            ->where('gateway_reference', $reference)
            ->where('tenant_id', $tenantId)
            ->first();

        if ($row === null) {
            return null;
        }

        // payment_methods carries NO deleted_at (vault ships ZERO DDL this wave),
        // so a detach is a hard remove of the vault association.
        $row->delete();

        $this->dispatchAfterCommit(new PaymentMethodDetached($row));

        return $row;
    }

    /**
     * Mark a payment method as the customer's default. Enforces the one-per-
     * (payment_customer_id, gateway, tenant_id) invariant by clearing every
     * sibling's flag and setting this row's — inside a SINGLE transaction on the
     * payments connection. Fires PaymentMethodUpdated. A no-op (returns null) when
     * the module is off, the row is unknown, or the is_default column is absent.
     */
    public function setDefault(string $gateway, string $reference, ?string $tenantId = null): ?PaymentMethod
    {
        if ($reference === '' || ! $this->schema->enabled('vault') || ! $this->hasColumn('is_default')) {
            return null;
        }

        $row = PaymentMethod::query()
            ->where('gateway', $gateway)
            ->where('gateway_reference', $reference)
            ->where('tenant_id', $tenantId)
            ->first();

        if ($row === null) {
            return null;
        }

        (new PaymentMethod)->getConnection()->transaction(function () use ($row, $gateway, $tenantId): void {
            // Fable finding 3: only clear siblings when this row belongs to a
            // customer. A null payment_customer_id would compile where(...,null) to
            // `IS NULL` and wrongly clear is_default on EVERY orphan (customer-less)
            // vault row for this gateway/tenant. An orphan pm_ can still be its own
            // default — just never siblings-clear across unrelated orphans.
            if ($row->payment_customer_id !== null) {
                PaymentMethod::query()
                    ->where('gateway', $gateway)
                    ->where('tenant_id', $tenantId)
                    ->where('payment_customer_id', $row->payment_customer_id)
                    ->whereKeyNot($row->getKey())
                    ->update(['is_default' => false]);
            }

            $row->is_default = true;
            $row->save();
        });

        $this->dispatchAfterCommit(new PaymentMethodUpdated($row));

        return $row;
    }

    /**
     * The payment_method.* SIDE-BRANCH webhook entrypoint: routes attached /
     * automatically_updated to an enriching upsert and detached to a removal.
     * Returns false (no-op) when the module is off or the payload carries no
     * usable pm_ id.
     */
    public function syncFromWebhook(string $gateway, NormalizedEvent $event, ?string $tenantId = null): bool
    {
        if (! $this->schema->enabled('vault')) {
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

        if (str_ends_with($event->type, '.detached')) {
            $this->syncDetached($gateway, $reference, $tenantId);

            return true;
        }

        $this->syncAttached($gateway, $this->resultFromObject($reference, $object), $tenantId);

        return true;
    }

    // --- internals ----------------------------------------------------------

    /**
     * Map a raw Stripe PaymentMethod object (webhook data.object) into a
     * PaymentMethodResult so the webhook path reuses the exact same upsert as the
     * attach op.
     *
     * @param  array<string, mixed>  $object
     */
    private function resultFromObject(string $reference, array $object): PaymentMethodResult
    {
        $type = is_string($object['type'] ?? null) ? $object['type'] : 'card';
        $customer = is_string($object['customer'] ?? null) ? $object['customer'] : null;

        $card = $object['card'] ?? null;
        $card = is_array($card) ? $card : [];

        return new PaymentMethodResult(
            reference: $reference,
            type: $type,
            brand: is_string($card['brand'] ?? null) ? $card['brand'] : null,
            last4: is_string($card['last4'] ?? null) ? $card['last4'] : null,
            expMonth: is_numeric($card['exp_month'] ?? null) ? (int) $card['exp_month'] : null,
            expYear: is_numeric($card['exp_year'] ?? null) ? (int) $card['exp_year'] : null,
            fingerprint: is_string($card['fingerprint'] ?? null) ? $card['fingerprint'] : null,
            customerReference: $customer,
            isDefault: false,
            raw: $object,
        );
    }

    /**
     * Populate the enrichable card columns from a PaymentMethodResult — each
     * hasColumn-guarded and each written only when the result carries a value, so
     * a converging path that lacks a detail never nulls an already-populated
     * column. is_default is NOT touched here: it is owned solely by setDefault().
     */
    private function applyCardColumns(PaymentMethod $row, PaymentMethodResult $pm): void
    {
        if ($this->hasColumn('type')) {
            $row->setAttribute('type', $pm->type);
        }

        if ($pm->brand !== null && $this->hasColumn('brand')) {
            $row->setAttribute('brand', $pm->brand);
        }

        if ($pm->last4 !== null && $this->hasColumn('last4')) {
            $row->setAttribute('last4', $pm->last4);
        }

        if ($pm->expMonth !== null && $this->hasColumn('exp_month')) {
            $row->setAttribute('exp_month', $pm->expMonth);
        }

        if ($pm->expYear !== null && $this->hasColumn('exp_year')) {
            $row->setAttribute('exp_year', $pm->expYear);
        }

        if ($pm->fingerprint !== null && $this->hasColumn('fingerprint')) {
            $row->setAttribute('fingerprint', $pm->fingerprint);
        }
    }

    /**
     * Resolve the local payment_customer_id for a gateway "cus_..." reference, or
     * null when unknown / not supplied.
     */
    private function resolveCustomerId(string $gateway, ?string $customerReference, ?string $tenantId): ?int
    {
        if ($customerReference === null || $customerReference === '') {
            return null;
        }

        $customer = PaymentCustomer::query()
            ->where('gateway', $gateway)
            ->where('gateway_reference', $customerReference)
            ->where('tenant_id', $tenantId)
            ->first();

        if ($customer === null) {
            return null;
        }

        $key = $customer->getKey();

        return $key !== null ? (int) $key : null;
    }

    /**
     * The RefundSync atomic-upsert idiom for payment_methods.
     *
     * @param  callable(PaymentMethod): void  $fill
     * @return array{0: PaymentMethod, 1: bool} [row, isNew]
     */
    private function upsert(string $gateway, string $reference, ?string $tenantId, callable $fill): array
    {
        /** @var class-string<PaymentMethod> $class */
        $class = PaymentMethod::class;

        $find = fn (): ?PaymentMethod => $class::query()
            ->where('gateway', $gateway)
            ->where('gateway_reference', $reference)
            ->where('tenant_id', $tenantId)
            ->first();

        $row = $find();
        $isNew = $row === null;
        $row ??= new $class;
        $fill($row);

        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            // A concurrent upsert of the same (gateway, gateway_reference,
            // tenant_id) payment method won the insert race — re-fetch + update.
            $row = $find() ?? new $class;
            $fill($row);
            $row->save();
            $isNew = false;
        }

        return [$row, $isNew];
    }

    /**
     * Probe (and memoize) whether a vault column exists — belt-and-suspenders for
     * a partially-migrated table (the plan requires every new-column read/write be
     * hasColumn-guarded).
     */
    private function hasColumn(string $column): bool
    {
        if (array_key_exists($column, $this->columnExists)) {
            return $this->columnExists[$column];
        }

        $table = $this->schema->tableFor('vault') ?? 'payment_methods';

        return $this->columnExists[$column] = (new PaymentMethod)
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
