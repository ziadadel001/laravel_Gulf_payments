<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

/**
 * Emitted by ReconcilePendingPayments when a poll of the gateway actually
 * ADVANCED a stuck row (the reconcile safety net repaired a payment whose webhook
 * was lost or 202'd before its ledger row existed).
 *
 * An operational signal: a steady stream here means webhooks are being missed and
 * reconciliation is carrying the load. Carries the repaired record snapshot.
 */
final class ReconcileRepaired extends PaymentEvent {}
