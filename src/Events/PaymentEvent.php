<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

use Gulf\Payments\Contracts\PaymentRecord;

/**
 * The abstract base for every domain payment event.
 *
 * Each event carries a snapshot of the PaymentRecord it concerns. Events are
 * dispatched by the PaymentTransitioner AFTER the DB transaction commits
 * (DB::afterCommit), so a listener always observes a durable ledger row.
 *
 * The raw provider payload is reachable through the record but MUST pass
 * through Support\Redactor before it is logged.
 *
 * These classes are authored in M1 because the Transitioner depends on them;
 * M2 flows and the fake reuse them unchanged.
 */
abstract class PaymentEvent
{
    public function __construct(
        public readonly PaymentRecord $payment,
    ) {}
}
