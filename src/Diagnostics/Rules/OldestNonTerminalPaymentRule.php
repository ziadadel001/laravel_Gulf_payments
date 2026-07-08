<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics\Rules;

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorResult;
use Gulf\Payments\Diagnostics\DoctorRule;
use Gulf\Payments\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * PROD, read-only: age of the oldest payment row still in a non-terminal
 * status. A very old non-terminal row usually means the webhook + reconcile
 * safety net both missed it. Threshold is
 * config('payments.doctor.thresholds.stuck_minutes', 120).
 */
final class OldestNonTerminalPaymentRule implements DoctorRule
{
    use ResolvesPaymentsQuery;

    public function key(): string
    {
        return 'oldest_non_terminal_payment';
    }

    public function run(DoctorContext $context): DoctorResult
    {
        $terminal = array_map(
            static fn (PaymentStatus $status): string => $status->value,
            array_values(array_filter(
                PaymentStatus::cases(),
                static fn (PaymentStatus $status): bool => $status->isTerminal(),
            )),
        );

        /** @var Model|null $oldest */
        $oldest = $this->paymentsQuery($context)
            ->whereNotIn('status', $terminal)
            ->oldest('created_at')
            ->first();

        if ($oldest === null) {
            return DoctorResult::ok($this->key(), 'No non-terminal payments outstanding.');
        }

        /** @var Carbon|null $createdAt */
        $createdAt = $oldest->getAttribute('created_at');
        $ageMinutes = $createdAt === null ? 0 : (int) $createdAt->diffInMinutes(now());
        $thresholdMinutes = (int) $context->config->get('payments.doctor.thresholds.stuck_minutes', 120);

        if ($ageMinutes > $thresholdMinutes) {
            return DoctorResult::warning(
                $this->key(),
                "The oldest non-terminal payment is {$ageMinutes} minute(s) old (threshold {$thresholdMinutes}).",
                ['age_minutes' => $ageMinutes, 'uuid' => $oldest->getAttribute('uuid')],
            );
        }

        return DoctorResult::ok($this->key(), "The oldest non-terminal payment is {$ageMinutes} minute(s) old.");
    }
}
