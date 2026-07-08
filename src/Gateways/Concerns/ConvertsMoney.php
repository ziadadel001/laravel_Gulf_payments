<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Concerns;

use Gulf\Payments\Data\Money;

/**
 * Money-to-gateway conversion helpers for a driver.
 *
 * The single source of truth for currency precision is brick/money's ISO-4217
 * exponent data, already wrapped by Data\Money — so a 3-decimal KWD/BHD/OMR
 * amount yields three-digit minor units (12.500 KWD => 12500) and a zero-decimal
 * JPY amount yields the integer major (500 JPY => 500), with NO hand-rolled
 * exponent table. These helpers are the thin, reusable seam a driver uses when
 * building request bodies, so a regional-PSP driver never re-derives minor units.
 */
trait ConvertsMoney
{
    /**
     * The integer minor-unit amount a gateway expects (KWD 12.500 => 12500,
     * JPY 500 => 500).
     */
    protected function toMinorUnits(Money $money): int
    {
        return $money->minorUnits();
    }

    /**
     * The ISO-4217 currency code, upper- or (for gateways that demand it)
     * lower-cased.
     */
    protected function currencyCode(Money $money, bool $lowercase = false): string
    {
        $code = $money->currency();

        return $lowercase ? strtolower($code) : $code;
    }

    /**
     * The conventional {amount, currency} pair many gateways accept, with the
     * currency casing the gateway expects.
     *
     * @return array{amount: int, currency: string}
     */
    protected function moneyPayload(Money $money, bool $lowercaseCurrency = false): array
    {
        return [
            'amount' => $this->toMinorUnits($money),
            'currency' => $this->currencyCode($money, $lowercaseCurrency),
        ];
    }
}
