<?php

declare(strict_types=1);

namespace Gulf\Payments\Presets;

use Gulf\Payments\Contracts\ConfigPreset;

/**
 * "saas" — off-session, recurring month-2+ billing.
 *
 * Adds a 'subscription' flow entry (the shipped 'recurring' strategy) using
 * only existing config vocabulary. Renewal schedule rows still need the opt-in
 * 'subscriptions' schema module, whose table is a separate, explicit step
 * (config('payments.schema.subscriptions') /
 * `payments:install --with=subscriptions`) — this preset never flips a schema
 * flag.
 */
final class SaasPreset implements ConfigPreset
{
    public function key(): string
    {
        return 'saas';
    }

    public function label(): string
    {
        return 'SaaS (recurring billing)';
    }

    public function defaults(): array
    {
        return [
            'flows' => [
                'pay_now' => [
                    'gateway' => 'stripe',
                    'strategy' => 'payment_intent',
                    'params' => [
                        'capture' => 'automatic',
                        'confirmation' => 'automatic',
                        'sca' => 'required',
                    ],
                ],
                'subscription' => [
                    'gateway' => 'stripe',
                    'strategy' => 'recurring',
                    'params' => [
                        'off_session' => true,
                    ],
                ],
            ],
            'schedule' => [
                'reconcile' => ['cron' => '*/15 * * * *'],
            ],
        ];
    }
}
