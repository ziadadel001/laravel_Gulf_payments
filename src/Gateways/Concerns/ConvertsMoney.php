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

    /**
     * The decimal MAJOR-unit string a major-unit gateway expects ("12.500" KWD,
     * "100.00" USD, "500" JPY). A regional aggregator (MyFatoorah, Tabby, ...)
     * that quotes amounts in whole currency units — never fils/cents — takes this
     * instead of toMinorUnits(). Always the exact-scale STRING (no binary float).
     */
    protected function toMajorUnits(Money $money): string
    {
        return $money->amount();
    }

    /**
     * The {amount, currency} pair for a major-unit gateway. The amount is the
     * exact-scale decimal STRING (never a float — no binary-float money); the
     * currency is cased as the gateway demands. The major-unit twin of
     * moneyPayload().
     *
     * @return array{amount: string, currency: string}
     */
    protected function majorMoneyPayload(Money $money, bool $lowercaseCurrency = false): array
    {
        return [
            'amount' => $this->toMajorUnits($money),
            'currency' => $this->currencyCode($money, $lowercaseCurrency),
        ];
    }
}
