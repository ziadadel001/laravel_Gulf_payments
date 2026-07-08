<?php

declare(strict_types=1);

use Gulf\Payments\Enums\PaymentStatus;

it('marks only refunded, failed, canceled and expired as terminal', function (): void {
    $terminal = array_filter(
        PaymentStatus::cases(),
        fn (PaymentStatus $s): bool => $s->isTerminal(),
    );

    expect(array_values($terminal))->toEqualCanonicalizing([
        PaymentStatus::Refunded,
        PaymentStatus::Failed,
        PaymentStatus::Canceled,
        PaymentStatus::Expired,
    ]);
});

it('keeps succeeded non-terminal so refunds can transition', function (): void {
    expect(PaymentStatus::Succeeded->isTerminal())->toBeFalse();
});

it('keeps disputed and partially refunded non-terminal', function (): void {
    expect(PaymentStatus::Disputed->isTerminal())->toBeFalse()
        ->and(PaymentStatus::PartiallyRefunded->isTerminal())->toBeFalse();
});

it('treats held and captured states as successful', function (): void {
    expect(PaymentStatus::Succeeded->isSuccessful())->toBeTrue()
        ->and(PaymentStatus::Authorized->isSuccessful())->toBeTrue()
        ->and(PaymentStatus::RequiresCapture->isSuccessful())->toBeTrue()
        ->and(PaymentStatus::Refunded->isSuccessful())->toBeTrue();
});

it('does not treat failed or created as successful', function (): void {
    expect(PaymentStatus::Failed->isSuccessful())->toBeFalse()
        ->and(PaymentStatus::Created->isSuccessful())->toBeFalse();
});
