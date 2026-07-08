<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics\Rules;

use Brick\Money\Currency;
use Brick\Money\Exception\UnknownCurrencyException;
use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorResult;
use Gulf\Payments\Diagnostics\DoctorRule;

/**
 * config('payments.money.default_currency') must be a valid ISO-4217 code —
 * brick/money (Data\Money's own source of truth) is asked directly rather
 * than hand-rolling a currency list.
 */
final class CurrencyIsoValidRule implements DoctorRule
{
    public function key(): string
    {
        return 'currency_iso';
    }

    public function run(DoctorContext $context): DoctorResult
    {
        $code = (string) $context->config->get('payments.money.default_currency', 'USD');

        try {
            Currency::of(strtoupper($code));
        } catch (UnknownCurrencyException) {
            return DoctorResult::error(
                $this->key(),
                "payments.money.default_currency [{$code}] is not a valid ISO-4217 currency code.",
            );
        } catch (\Throwable $e) {
            return DoctorResult::error($this->key(), "Could not validate currency [{$code}]: ".$e->getMessage());
        }

        return DoctorResult::ok($this->key(), "The default currency [{$code}] is a valid ISO-4217 code.");
    }
}
