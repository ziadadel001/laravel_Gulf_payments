<?php

declare(strict_types=1);

use Brick\Math\Exception\RoundingNecessaryException;
use Gulf\Payments\Data\Money;

it('constructs from minor units and reports currency and minor amount', function (): void {
    $money = Money::ofMinor(12500, 'KWD');

    expect($money->minorUnits())->toBe(12500)
        ->and($money->currency())->toBe('KWD')
        ->and($money->isZero())->toBeFalse();
});

it('respects 3-decimal Gulf currency precision from brick/money', function (): void {
    // 12.500 KWD => 12500 minor units (3-decimal exponent).
    $money = Money::of('12.500', 'KWD');

    expect($money->minorUnits())->toBe(12500)
        ->and($money->currency())->toBe('KWD');
});

it('upper-cases the currency code', function (): void {
    expect(Money::of('10.00', 'usd')->currency())->toBe('USD');
});

it('throws rather than silently rounding an over-precise major amount', function (): void {
    // KWD has 3 decimals; 4 decimals cannot be represented exactly.
    Money::of('1.23456', 'KWD');
})->throws(RoundingNecessaryException::class);

it('treats zero as zero', function (): void {
    expect(Money::ofMinor(0, 'USD')->isZero())->toBeTrue();
});

it('compares equal amounts of the same currency', function (): void {
    expect(Money::ofMinor(500, 'USD')->equals(Money::of('5.00', 'USD')))->toBeTrue();
});

it('adds and subtracts amounts of the same currency', function (): void {
    $sum = Money::ofMinor(500, 'USD')->plus(Money::ofMinor(250, 'USD'));
    $diff = Money::ofMinor(500, 'USD')->minus(Money::ofMinor(200, 'USD'));

    expect($sum->minorUnits())->toBe(750)
        ->and($diff->minorUnits())->toBe(300);
});

it('guards against mixing currencies in ledger math', function (): void {
    Money::ofMinor(500, 'USD')->plus(Money::ofMinor(500, 'EUR'));
})->throws(InvalidArgumentException::class);

it('serializes to minor units and currency', function (): void {
    expect(Money::ofMinor(12500, 'KWD')->jsonSerialize())
        ->toBe(['minor' => 12500, 'currency' => 'KWD']);
});
