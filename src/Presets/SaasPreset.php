<?php

declare(strict_types=1);

namespace Gulf\Payments\Presets;

use Gulf\Payments\Contracts\ConfigPreset;

/**
 * "saas" — off-session, recurring month-2+ billing.
 *
 * Adds a 'subscription' flow entry (needs the 'recurring' strategy + the
 * opt-in 'subscriptions' schema module — see FABLE_ROADMAP.md) using only
 * existing config vocabulary. Enabling the subscriptions table itself is a
 * separate, explicit step (config('payments.schema.subscriptions') /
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
