<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Gateways\Concerns\ConvertsMoney;

/**
 * ConvertsMoney's major-unit helpers (DESIGN §10a) — the seam MyFatoorah (and
 * Tabby next) uses to build request bodies for a gateway that quotes whole
 * currency units. A tiny harness exposes the protected trait methods.
 */
function makeMajorMoneyConverter(): object
{
    return new class
    {
        use ConvertsMoney;

        public function major(Money $money): string
        {
            return $this->toMajorUnits($money);
        }

        /** @return array{amount: string, currency: string} */
        public function payload(Money $money, bool $lowercaseCurrency = false): array
        {
            return $this->majorMoneyPayload($money, $lowercaseCurrency);
        }
    };
}

it('toMajorUnits delegates to Money::amount() at the currency scale', function (): void {
    $converter = makeMajorMoneyConverter();

    expect($converter->major(Money::ofMinor(12500, 'KWD')))->toBe('12.500')
        ->and($converter->major(Money::ofMinor(10000, 'USD')))->toBe('100.00')
        ->and($converter->major(Money::ofMinor(500, 'JPY')))->toBe('500');
});

it('majorMoneyPayload pairs the exact-scale STRING amount with the currency', function (): void {
    $payload = makeMajorMoneyConverter()->payload(Money::ofMinor(12500, 'KWD'));

    expect($payload)->toBe(['amount' => '12.500', 'currency' => 'KWD'])
        ->and($payload['amount'])->toBeString();
});

it('majorMoneyPayload lower-cases the currency when asked', function (): void {
    expect(makeMajorMoneyConverter()->payload(Money::ofMinor(10000, 'USD'), lowercaseCurrency: true))
        ->toBe(['amount' => '100.00', 'currency' => 'usd']);
});

it('majorMoneyPayload defaults the currency to upper-case', function (): void {
    expect(makeMajorMoneyConverter()->payload(Money::ofMinor(500, 'JPY'))['currency'])->toBe('JPY');
});
