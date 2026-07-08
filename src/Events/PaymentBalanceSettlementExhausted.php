<?php

declare(strict_types=1);

namespace Gulf\Payments\Events;

/**
 * Domain event: a deferred settlement has hit its retry ceiling and will NOT be
 * retried again (Wave 3, settlement retry ceiling).
 *
 * Dispatched via DB::afterCommit when either a deposit_balance balance charge
 * (PaymentManager::settleBalance) or a recurring subscription renewal
 * (PaymentManager::chargeSubscription) exhausts config('payments.settlement.
 * max_attempts') declined attempts, or short-circuits on a hard-decline code
 * (lost_card / stolen_card / fraudulent) when
 * config('payments.settlement.hard_decline_is_terminal') is on.
 *
 * Unlike a transient decline, no further automatic retry follows: for a deposit
 * the balance is left un-restored (the sweep no longer picks it up); for a
 * subscription the schedule is canceled. Listen for this to collect the money by
 * another channel (email the customer, dunning outreach, downgrade the plan).
 *
 * Carries the PaymentRecord the settlement was against (the deposit row, or the
 * subscription's anchor payment row).
 */
final class PaymentBalanceSettlementExhausted extends PaymentEvent {}
