<?php

declare(strict_types=1);

namespace Gulf\Payments\Repositories;

use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Contracts\PaymentRepository;
use Gulf\Payments\Models\Payment;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * The default, Eloquent-backed implementation of the PaymentRepository seam.
 *
 * It reads the configured model class (config('payments.persistence.model'))
 * and connection (config('payments.persistence.connection')) so an app can swap
 * either without touching this class. All returns are typed as the
 * model-agnostic PaymentRecord contract.
 */
final class EloquentPaymentRepository implements PaymentRepository
{
    public function __construct(
        private readonly ConfigRepository $config,
    ) {}

    public function findByReference(string $gatewayReference): ?PaymentRecord
    {
        /** @var Payment|null $record */
        $record = $this->query()
            ->where('gateway_reference', $gatewayReference)
            ->first();

        return $record;
    }

    public function findByIdempotencyKey(string $idempotencyKey, ?string $tenantId = null): ?PaymentRecord
    {
        // The idempotency key is already tenant-namespaced ("{tenant}:{key}") by
        // the GatewayManager, so the single-column lookup is tenant-safe. The
        // $tenantId argument is accepted for contract compatibility and applied
        // defensively as a secondary filter when present.
        $query = $this->query()->where('idempotency_key', $idempotencyKey);

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        /** @var Payment|null $record */
        $record = $query->first();

        return $record;
    }

    public function findByUuid(string $uuid): ?PaymentRecord
    {
        /** @var Payment|null $record */
        $record = $this->query()->where('uuid', $uuid)->first();

        return $record;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): PaymentRecord
    {
        $model = $this->newModel();

        // Always assign a public UUID if the caller did not supply one.
        $attributes['uuid'] ??= (string) Str::orderedUuid();

        $model->forceFill($attributes);
        $model->save();

        return $model;
    }

    public function save(PaymentRecord $record): PaymentRecord
    {
        if ($record instanceof Model) {
            $record->save();
        }

        return $record;
    }

    /**
     * A fresh query on the configured model + connection.
     *
     * @return Builder<Payment>
     */
    private function query()
    {
        return $this->newModel()->newQuery();
    }

    private function newModel(): Payment
    {
        /** @var class-string<Payment> $class */
        $class = $this->config->get('payments.persistence.model', Payment::class);

        /** @var Payment $model */
        $model = new $class;

        $connection = $this->config->get('payments.persistence.connection');

        if ($connection !== null) {
            $model->setConnection($connection);
        }

        return $model;
    }
}
