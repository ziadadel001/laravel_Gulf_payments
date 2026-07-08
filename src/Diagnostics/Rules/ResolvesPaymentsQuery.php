<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics\Rules;

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Shared read-only query helper for the prod diagnostics rules: resolves the
 * configured Payment model + connection, mirroring the pattern used by the
 * scheduled jobs (Jobs\ReconcilePendingPayments and friends).
 */
trait ResolvesPaymentsQuery
{
    /**
     * @return Builder<Model>
     */
    private function paymentsQuery(DoctorContext $context): Builder
    {
        /** @var class-string<Model> $class */
        $class = $context->config->get('payments.persistence.model', Payment::class);

        $model = new $class;

        $connection = $context->config->get('payments.persistence.connection');

        if (is_string($connection) && $connection !== '') {
            $model->setConnection($connection);
        }

        return $model->newQuery();
    }
}
