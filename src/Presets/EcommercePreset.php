<?php

declare(strict_types=1);

namespace Gulf\Payments\Presets;

use Gulf\Payments\Contracts\ConfigPreset;

/**
 * "ecommerce" — one-off card checkout, optionally hosted (pay-by-link/redirect).
 *
 * The fragment only touches vocabulary that already exists in
 * config/payments.php: it adds a 'checkout' flow entry (hosted redirect
 * checkout, once the integrator registers the 'hosted_checkout' strategy —
 * see FABLE_ROADMAP.md's hosted_checkout item) and suggests reconcile/expire
 * cron cadences. It never flips config('payments.schedule.auto_register') —
 * that boolean stays the app's explicit decision.
 */
final class EcommercePreset implements ConfigPreset
{
    public function key(): string
    {
        return 'ecommerce';
    }

    public function label(): string
    {
        return 'E-commerce';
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
                // Redirect / pay-by-link checkout (needs the 'hosted_checkout'
                // strategy registered — see FABLE_ROADMAP.md). Inert config data
                // until that strategy exists; safe to ship either way.
                'checkout' => [
                    'gateway' => 'stripe',
                    'strategy' => 'hosted_checkout',
                    'params' => [
                        'mode' => 'payment',
                        'success_url' => '/checkout/thanks',
                        'cancel_url' => '/checkout',
                    ],
                ],
            ],
            'schedule' => [
                'reconcile' => ['cron' => '*/15 * * * *'],
                'expire' => ['cron' => '*/30 * * * *'],
            ],
        ];
    }
}
