<?php

declare(strict_types=1);

namespace Gulf\Payments\Presets;

use Gulf\Payments\Contracts\ConfigPreset;

/**
 * "bookings" — book now for free (a hold), capture within a window or auto-void.
 *
 * Tunes the shipped 'book_pay_later' flow's hold window for a typical
 * rental/appointment cadence and suggests a tighter expire cadence so holds
 * release promptly. The 48h `hold_for` is stamped onto expires_at when the hold
 * is created, so the ExpireHeldPayments sweep auto-voids config-only — no
 * ->expiresIn() call needed (an explicit ->expiresIn() still overrides it).
 */
final class BookingsPreset implements ConfigPreset
{
    public function key(): string
    {
        return 'bookings';
    }

    public function label(): string
    {
        return 'Bookings (hold & capture)';
    }

    public function defaults(): array
    {
        return [
            'flows' => [
                'book_pay_later' => [
                    'gateway' => 'stripe',
                    'strategy' => 'authorize_capture',
                    'params' => [
                        'capture' => 'manual',
                        'hold_for' => '48h',
                        'on_expiry' => 'void',
                    ],
                ],
            ],
            'schedule' => [
                'expire' => ['cron' => '*/15 * * * *'],
            ],
        ];
    }
}
