<?php

declare(strict_types=1);

namespace Gulf\Payments\Presets;

use Gulf\Payments\Contracts\ConfigPreset;

/**
 * "ecommerce" — one-off card checkout, optionally hosted (pay-by-link/redirect).
 *
 * The fragment only touches vocabulary that already exists in
 * config/payments.php: it adds a 'checkout' flow entry (the shipped
 * 'hosted_checkout' strategy — Stripe Checkout / pay-by-link) and suggests
 * reconcile/expire cron cadences. It never flips
 * config('payments.schedule.auto_register') — that boolean stays the app's
 * explicit decision.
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
                        // Add a card-statement descriptor (or any other Stripe
                        // request field) config-only via the gateway_options
                        // passthrough — no custom flow strategy needed:
                        //   'gateway_options' => [
                        //       'statement_descriptor' => 'ACME STORE',
                        //       'receipt_email' => 'orders@acme.test',
                        //   ],
                    ],
                ],
                // Redirect / pay-by-link checkout via the shipped
                // 'hosted_checkout' strategy (Stripe Checkout / pay-by-link).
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
