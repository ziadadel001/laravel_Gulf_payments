<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

use Brick\Math\RoundingMode;
use Brick\Money\Money as BrickMoney;

/**
 * The package's public money type — a thin, immutable wrapper over brick/money.
 *
 * brick/money's ISO-4217 exponent data is the single source of truth for
 * currency precision (3-decimal KWD/BHD/OMR, zero-decimal JPY, etc). There is
 * deliberately NO hand-rolled exponent table anywhere in the package, and the
 * underlying Brick\Money\Money is never leaked across a contract boundary.
 */
final readonly class Money implements \JsonSerializable, \Stringable
{
    private function __construct(
        private BrickMoney $money,
    ) {}

    /**
     * Build from integer minor units (e.g. 12500 KWD => 12.500).
     */
    public static function ofMinor(int $minor, string $currency): self
    {
        return new self(BrickMoney::ofMinor($minor, strtoupper($currency)));
    }

    /**
     * Build from a human/major amount. Rounding is UNNECESSARY so an amount
     * with more precision than the currency allows throws rather than silently
     * rounding away a customer's money.
     */
    public static function of(string|int $major, string $currency): self
    {
        return new self(
            BrickMoney::of($major, strtoupper($currency), roundingMode: RoundingMode::UNNECESSARY)
        );
    }

    public function minorUnits(): int
    {
        return $this->money->getMinorAmount()->toInt();
    }

    /**
     * The exact-scale decimal MAJOR-unit amount, as a string, at the currency's
     * ISO-4217 precision: "12.500" (KWD), "100.00" (USD), "500" (JPY). This is
     * the value a major-unit gateway (MyFatoorah, Tabby, ...) wants on the wire,
     * and it is deliberately a STRING — never a PHP float — so a binary-float
     * rounding error can never touch a customer's money. brick/money's BigDecimal
     * is the source of truth for the scale; the underlying Brick type stays
     * unleaked (this is the amount half of what __toString() already exposes,
     * minus the currency suffix).
     */
    public function amount(): string
    {
        return (string) $this->money->getAmount();
    }

    public function currency(): string
    {
        return $this->money->getCurrency()->getCurrencyCode();
    }

    public function isZero(): bool
    {
        return $this->money->isZero();
    }

    public function equals(self $other): bool
    {
        return $this->money->isEqualTo($other->money);
    }

    /**
     * Ledger addition, guarding against mixing currencies.
     */
    public function plus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->money->plus($other->money));
    }

    /**
     * Ledger subtraction, guarding against mixing currencies.
     */
    public function minus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->money->minus($other->money));
    }

    /**
     * @return array{minor: int, currency: string}
     */
    public function jsonSerialize(): array
    {
        return [
            'minor' => $this->minorUnits(),
            'currency' => $this->currency(),
        ];
    }

    public function __toString(): string
    {
        return $this->money->getAmount().' '.$this->currency();
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency() !== $other->currency()) {
            throw new \InvalidArgumentException(sprintf(
                'Cannot combine money of different currencies: %s and %s.',
                $this->currency(),
                $other->currency(),
            ));
        }
    }
}
