<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;

/**
 * Money::amount() (DESIGN §10a) — the exact-scale decimal MAJOR-unit STRING a
 * major-unit gateway (MyFatoorah, Tabby, ...) wants on the wire. It must render at
 * the currency's ISO-4217 precision, always as a string (never a float), and
 * round-trip losslessly with the minor-unit view.
 */
it('renders a 3-decimal Gulf currency at full scale', function (): void {
    // 12500 fils => 12.500 KWD (3-decimal exponent).
    $amount = Money::ofMinor(12500, 'KWD')->amount();

    expect($amount)->toBe('12.500')
        ->and($amount)->toBeString();
});

it('renders 3-decimal BHD and OMR at full scale', function (): void {
    expect(Money::ofMinor(1500, 'BHD')->amount())->toBe('1.500')
        ->and(Money::ofMinor(250, 'OMR')->amount())->toBe('0.250');
});

it('renders a 2-decimal currency with two places', function (): void {
    expect(Money::ofMinor(10000, 'USD')->amount())->toBe('100.00')
        ->and(Money::of('5.00', 'USD')->amount())->toBe('5.00');
});

it('renders a zero-decimal currency with no fractional part', function (): void {
    // JPY has a zero exponent: 500 minor units IS 500 major units.
    $amount = Money::ofMinor(500, 'JPY')->amount();

    expect($amount)->toBe('500')
        ->and($amount)->not->toContain('.');
});

it('renders zero at the currency scale', function (): void {
    expect(Money::ofMinor(0, 'KWD')->amount())->toBe('0.000')
        ->and(Money::ofMinor(0, 'JPY')->amount())->toBe('0');
});

it('round-trips minor <-> major losslessly for a Gulf currency', function (): void {
    $original = Money::ofMinor(12500, 'KWD');

    // The major string re-parses to the identical minor amount.
    expect(Money::of($original->amount(), 'KWD')->minorUnits())->toBe(12500);
});

it('never emits a PHP float', function (): void {
    // The value is a decimal STRING, so a binary-float rounding error (0.1 + 0.2)
    // can never reach the wire — the whole point of the string contract.
    expect(Money::ofMinor(10, 'KWD')->amount())->toBe('0.010')
        ->and(gettype(Money::ofMinor(10, 'KWD')->amount()))->toBe('string');
});
