<?php

declare(strict_types=1);

namespace Gulf\Payments\Presets;

use Gulf\Payments\Contracts\ConfigPreset;

/**
 * "donations" — pay-by-link hosted checkout, one-off gift amounts.
 *
 * Adds a 'donation' flow entry (needs the 'hosted_checkout' strategy — see
 * FABLE_ROADMAP.md). The "cover the fees" math itself is deliberately NOT
 * package logic (see docs/recipes/cover-fees.md) — this preset only wires the
 * flow shape.
 */
final class DonationsPreset implements ConfigPreset
{
    public function key(): string
    {
        return 'donations';
    }

    public function label(): string
    {
        return 'Donations (pay-by-link)';
    }

    public function defaults(): array
    {
        return [
            'flows' => [
                'donation' => [
                    'gateway' => 'stripe',
                    'strategy' => 'hosted_checkout',
                    'params' => [
                        'mode' => 'payment',
                        'success_url' => '/donate/thanks',
                        'cancel_url' => '/donate',
                    ],
                ],
            ],
        ];
    }
}
