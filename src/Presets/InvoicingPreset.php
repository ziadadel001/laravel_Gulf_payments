<?php

declare(strict_types=1);

namespace Gulf\Payments\Presets;

use Gulf\Payments\Contracts\ConfigPreset;

/**
 * "invoicing" — pay-now against an invoice, confirmed via webhook, with a
 * deposit_balance-shaped flow available for installment plans (see
 * docs/recipes/installments.md for the per-installment idempotency-key
 * pattern — that recipe rides on the existing builder API, no new flow logic).
 */
final class InvoicingPreset implements ConfigPreset
{
    public function key(): string
    {
        return 'invoicing';
    }

    public function label(): string
    {
        return 'Invoicing';
    }

    public function defaults(): array
    {
        return [
            'flows' => [
                'invoice' => [
                    'gateway' => 'stripe',
                    'strategy' => 'payment_intent',
                    'params' => [
                        'capture' => 'automatic',
                        'confirmation' => 'webhook',
                        'sca' => 'required',
                    ],
                ],
                'installment' => [
                    'gateway' => 'stripe',
                    'strategy' => 'deposit_balance',
                    'params' => [
                        'deposit' => 'immediate',
                        'balance' => 'deferred',
                        'settle' => 'time',
                        'off_session' => true,
                    ],
                ],
            ],
            'schedule' => [
                'settle' => ['cron' => '0 * * * *'],
            ],
        ];
    }
}
