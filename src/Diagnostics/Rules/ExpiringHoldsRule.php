<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics\Rules;

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorResult;
use Gulf\Payments\Diagnostics\DoctorRule;
use Gulf\Payments\Enums\PaymentStatus;
use Illuminate\Support\Carbon;

/**
 * PROD, read-only: count of authorized/requires_capture holds whose
 * expires_at falls within the next N minutes (config
 * 'payments.doctor.thresholds.expiring_holds_window_minutes', default 60) —
 * a heads-up that Jobs\ExpireHeldPayments is about to void/cancel them.
 */
final class ExpiringHoldsRule implements DoctorRule
{
    use ResolvesPaymentsQuery;

    public function key(): string
    {
        return 'expiring_holds';
    }

    public function run(DoctorContext $context): DoctorResult
    {
        $windowMinutes = (int) $context->config->get('payments.doctor.thresholds.expiring_holds_window_minutes', 60);

        $count = $this->paymentsQuery($context)
            ->whereIn('status', [PaymentStatus::Authorized->value, PaymentStatus::RequiresCapture->value])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', Carbon::now()->addMinutes($windowMinutes))
            ->count();

        if ($count > 0) {
            return DoctorResult::warning(
                $this->key(),
                "{$count} hold(s) expire within the next {$windowMinutes} minute(s).",
                ['count' => $count],
            );
        }

        return DoctorResult::ok($this->key(), 'No holds expiring soon.');
    }
}
