<?php

declare(strict_types=1);

namespace Gulf\Payments\Services;

use Gulf\Payments\Data\CustomerResult;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Events\CustomerCreated;
use Gulf\Payments\Events\CustomerDeleted;
use Gulf\Payments\Events\CustomerUpdated;
use Gulf\Payments\Models\PaymentCustomer;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * v2.0.0 Wave 2: the SOLE writer of payment_customers (module 'customers').
 *
 * TWO convergent write sites route here so a given gateway customer is upserted
 * IDENTICALLY no matter which observes it first:
 *  - the API path — CustomerManager create/update/delete, from the driver's own
 *    CustomerResult;
 *  - the webhook path — customer.created / customer.updated / customer.deleted,
 *    routed here by WebhookController's customer-class SIDE BRANCH (it NEVER
 *    reaches the transitioner and NEVER findByReference a payments row).
 *
 * Identity is (gateway, gateway_reference, tenant_id) — the gateway's own
 * "cus_..." — so calling this from more than one site for the same customer is
 * idempotent (the RefundSync find/fill/save/catch-UniqueConstraintViolation/
 * refetch atomic-upsert idiom). CustomerCreated fires once on a genuine INSERT,
 * CustomerUpdated on a converging write to an existing row, CustomerDeleted once
 * when a live row is first soft-deleted — all via DB::afterCommit.
 *
 * Every v2 management column (name/phone/default_payment_method/deleted_at) is
 * Schema::hasColumn-guarded so a v1 customers table without the Wave-2 ALTER is
 * never written a column it lacks. A no-op (module off) leaves the row hydrated
 * but unsaved so an API caller still receives a populated model.
 */
final class CustomerSync
{
    /**
     * Per-instance memo of hasColumn() probes for the v2 additive columns.
     *
     * @var array<string, bool>
     */
    private array $columnExists = [];

    public function __construct(
        private readonly SchemaFeatures $schema,
        private readonly Dispatcher $events,
    ) {}

    /**
     * Upsert a gateway customer from a driver CustomerResult (the API path) or an
     * already-mapped webhook result. Fires CustomerCreated on a genuine insert,
     * CustomerUpdated on a converging update — both after commit.
     *
     * When the 'customers' module is off the row is hydrated but NOT persisted
     * (no DB hit, no event), so an API caller still gets a populated model.
     */
    public function syncFromResult(
        string $gateway,
        CustomerResult $result,
        ?string $tenantId = null,
        ?Model $owner = null,
    ): PaymentCustomer {
        $fill = function (PaymentCustomer $row) use ($gateway, $result, $tenantId, $owner): void {
            $row->uuid = $row->uuid ?? (string) Str::orderedUuid();
            $row->gateway = $gateway;
            $row->gateway_reference = $result->reference;
            $row->tenant_id = $tenantId;
            $row->email = $result->email;

            // Bind the owner morph only when one is supplied AND the row is not
            // already owned — never clobber an existing binding (adopt-on-race).
            if ($owner !== null && $row->owner_id === null) {
                $row->owner_type = $owner->getMorphClass();
                $row->owner_id = $owner->getKey();
            }

            $this->setIfColumn($row, 'name', $result->name);
            $this->setIfColumn($row, 'phone', $result->phone);
            $this->setIfColumn($row, 'default_payment_method', $result->defaultPaymentMethod);

            if ($result->raw !== []) {
                $row->raw = $result->raw;
            }
        };

        if (! $this->schema->enabled('customers')) {
            $row = new PaymentCustomer;
            $fill($row);

            return $row;
        }

        [$row, $isNew] = $this->upsert($gateway, $result->reference, $tenantId, $fill);

        $event = $isNew ? new CustomerCreated($row) : new CustomerUpdated($row);
        $this->dispatchAfterCommit($event);

        return $row;
    }

    /**
     * LOCAL soft-delete of a gateway customer (the API delete path and the
     * customer.deleted webhook converge here). Idempotent: only a LIVE row is
     * trashed and only then does CustomerDeleted fire; an absent or
     * already-trashed row is a no-op. Returns the trashed row, or null on no-op.
     */
    public function syncDeleted(string $gateway, string $reference, ?string $tenantId = null): ?PaymentCustomer
    {
        if ($reference === '' || ! $this->schema->enabled('customers')) {
            return null;
        }

        /** @var class-string<PaymentCustomer> $class */
        $class = PaymentCustomer::class;

        $row = $class::query()
            ->where('gateway', $gateway)
            ->where('gateway_reference', $reference)
            ->where('tenant_id', $tenantId)
            ->first();

        // Absent, or already soft-deleted (default scope excludes trashed) — no-op
        // so a redelivery / converging site never double-fires CustomerDeleted.
        if ($row === null) {
            return null;
        }

        // A v1 table without the deleted_at column cannot soft-delete; leave the
        // row intact rather than hard-delete it (the SoftDeletes trait would issue
        // an UPDATE of a missing column). CustomerDeleted still fires so listeners
        // observe the intent.
        if ($this->hasColumn('deleted_at')) {
            $row->delete();
        }

        $this->dispatchAfterCommit(new CustomerDeleted($row));

        return $row;
    }

    /**
     * The customer-class SIDE-BRANCH webhook entrypoint: routes
     * customer.created/updated to syncFromResult and customer.deleted to
     * syncDeleted. Returns false (no-op) when the module is off or the payload
     * carries no usable cus_ id.
     */
    public function syncFromWebhook(string $gateway, NormalizedEvent $event, ?string $tenantId = null): bool
    {
        if (! $this->schema->enabled('customers')) {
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

        if (str_ends_with($event->type, '.deleted')) {
            $this->syncDeleted($gateway, $reference, $tenantId);

            return true;
        }

        $this->syncFromResult($gateway, $this->resultFromObject($reference, $object), $tenantId);

        return true;
    }

    /**
     * IDENTITY-ONLY ensure of a gateway customer row from a bare cus_ reference —
     * the behavior-preserving delegate for PaymentManager::recordVault (the old
     * private upsertCustomer). Writes ONLY (gateway, gateway_reference, tenant_id,
     * uuid) and fires NO event, so a converging payment-save never clobbers contact
     * fields (email/name/phone) an API create or customer.* webhook already
     * populated, and no surprising CustomerCreated fires on the opportunistic save
     * path. Returns the row (with its key) or null when the module is off / the
     * reference is empty. Keeps CustomerSync the SOLE writer of payment_customers.
     */
    public function ensureReference(string $gateway, string $reference, ?string $tenantId = null): ?PaymentCustomer
    {
        if ($reference === '' || ! $this->schema->enabled('customers')) {
            return null;
        }

        [$row] = $this->upsert($gateway, $reference, $tenantId, function (PaymentCustomer $row) use ($gateway, $reference, $tenantId): void {
            $row->uuid = $row->uuid ?? (string) Str::orderedUuid();
            $row->gateway = $gateway;
            $row->gateway_reference = $reference;
            $row->tenant_id = $tenantId;
        });

        return $row;
    }

    // --- internals ----------------------------------------------------------

    /**
     * Map a raw Stripe customer object (webhook data.object) into a CustomerResult
     * so the webhook path reuses the exact same upsert as the API path.
     *
     * @param  array<string, mixed>  $object
     */
    private function resultFromObject(string $reference, array $object): CustomerResult
    {
        $email = is_string($object['email'] ?? null) ? $object['email'] : null;
        $name = is_string($object['name'] ?? null) ? $object['name'] : null;
        $phone = is_string($object['phone'] ?? null) ? $object['phone'] : null;

        $invoiceSettings = $object['invoice_settings'] ?? null;
        $default = is_array($invoiceSettings) && is_string($invoiceSettings['default_payment_method'] ?? null)
            ? $invoiceSettings['default_payment_method']
            : null;

        return new CustomerResult(
            reference: $reference,
            email: $email,
            name: $name,
            phone: $phone,
            defaultPaymentMethod: $default,
            deleted: false,
            raw: $object,
        );
    }

    /**
     * The RefundSync atomic-upsert idiom for payment_customers.
     *
     * @param  callable(PaymentCustomer): void  $fill
     * @return array{0: PaymentCustomer, 1: bool} [row, isNew]
     */
    private function upsert(string $gateway, string $reference, ?string $tenantId, callable $fill): array
    {
        /** @var class-string<PaymentCustomer> $class */
        $class = PaymentCustomer::class;

        $find = fn (): ?PaymentCustomer => $class::query()
            ->withTrashed()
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
            // tenant_id) customer won the insert race — re-fetch + update rather
            // than surface the unique violation.
            $row = $find() ?? new $class;
            $fill($row);
            $row->save();
            $isNew = false;
        }

        return [$row, $isNew];
    }

    /**
     * Set a v2 management column only when it exists (hasColumn-guarded), so a v1
     * customers table without the Wave-2 ALTER is never written a missing column.
     */
    private function setIfColumn(PaymentCustomer $row, string $column, ?string $value): void
    {
        if ($this->hasColumn($column)) {
            $row->setAttribute($column, $value);
        }
    }

    /**
     * Probe (and memoize) whether an additive v2 payment_customers column exists.
     */
    private function hasColumn(string $column): bool
    {
        if (array_key_exists($column, $this->columnExists)) {
            return $this->columnExists[$column];
        }

        $table = $this->schema->tableFor('customers') ?? 'payment_customers';

        return $this->columnExists[$column] = (new PaymentCustomer)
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
