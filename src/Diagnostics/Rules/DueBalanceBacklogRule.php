<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics\Rules;

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorResult;
use Gulf\Payments\Diagnostics\DoctorRule;
use Illuminate\Support\Carbon;

/**
 * PROD, read-only: count of deposit_balance rows with a positive balance_due
 * whose balance_due_at has already passed — a heads-up that
 * Jobs\SettleDueBalances has a backlog (or is not running).
 */
final class DueBalanceBacklogRule implements DoctorRule
{
    use ResolvesPaymentsQuery;

    public function key(): string
    {
        return 'due_balance_backlog';
    }

    public function run(DoctorContext $context): DoctorResult
    {
        $count = $this->paymentsQuery($context)
            ->whereNotNull('balance_due')
            ->where('balance_due', '>', 0)
            ->whereNotNull('balance_due_at')
            ->where('balance_due_at', '<=', Carbon::now())
            ->count();

        if ($count > 0) {
            return DoctorResult::warning(
                $this->key(),
                "{$count} deposit_balance payment(s) have an overdue balance.",
                ['count' => $count],
            );
        }

        return DoctorResult::ok($this->key(), 'No overdue balances.');
    }
}
