<?php

declare(strict_types=1);

use Gulf\Payments\Enums\RefundReason;
use Gulf\Payments\Enums\RefundStatus;

/*
 * v2.0.0 Wave 1 — the refund enums. countsAgainstCharge() drives the ratified
 * reversal ledger; the string values map 1:1 onto Stripe's vocabulary.
 */

it('counts pending, requires_action and succeeded against the charge', function (): void {
    expect(RefundStatus::Pending->countsAgainstCharge())->toBeTrue()
        ->and(RefundStatus::RequiresAction->countsAgainstCharge())->toBeTrue()
        ->and(RefundStatus::Succeeded->countsAgainstCharge())->toBeTrue();
});

it('does NOT count failed or canceled against the charge', function (): void {
    expect(RefundStatus::Failed->countsAgainstCharge())->toBeFalse()
        ->and(RefundStatus::Canceled->countsAgainstCharge())->toBeFalse();
});

it('maps every Stripe refund status value losslessly via tryFrom', function (): void {
    expect(RefundStatus::tryFrom('pending'))->toBe(RefundStatus::Pending)
        ->and(RefundStatus::tryFrom('requires_action'))->toBe(RefundStatus::RequiresAction)
        ->and(RefundStatus::tryFrom('succeeded'))->toBe(RefundStatus::Succeeded)
        ->and(RefundStatus::tryFrom('failed'))->toBe(RefundStatus::Failed)
        ->and(RefundStatus::tryFrom('canceled'))->toBe(RefundStatus::Canceled)
        ->and(RefundStatus::tryFrom('teleported'))->toBeNull();
});

it('maps the three user-provided reasons and degrades Stripe-internal ones to null', function (): void {
    expect(RefundReason::tryFrom('duplicate'))->toBe(RefundReason::Duplicate)
        ->and(RefundReason::tryFrom('fraudulent'))->toBe(RefundReason::Fraudulent)
        ->and(RefundReason::tryFrom('requested_by_customer'))->toBe(RefundReason::RequestedByCustomer)
        // Stripe reports this internally but a caller may never supply it — it is
        // intentionally not a case, so tryFrom degrades to null rather than throwing.
        ->and(RefundReason::tryFrom('expired_uncaptured_charge'))->toBeNull();
});
