<?php

declare(strict_types=1);

namespace Gulf\Payments\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * Route a module Eloquent model onto the payments persistence connection.
 *
 * Every Wave-2 optional-schema model uses this trait so its rows live on the
 * same connection as the owned 'payments' ledger — config('payments.persistence.
 * connection'). When that config is null/empty the model falls back to its own
 * default connection (exactly Eloquent's normal behaviour), so a single-database
 * app needs no configuration at all.
 *
 * @mixin Model
 */
trait HasPaymentsConnection
{
    /**
     * Resolve the connection name for this model: the configured payments
     * connection when set, otherwise the model's own default.
     */
    public function getConnectionName(): ?string
    {
        $configured = config('payments.persistence.connection');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return parent::getConnectionName();
    }
}
