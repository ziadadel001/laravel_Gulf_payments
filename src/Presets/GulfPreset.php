<?php

declare(strict_types=1);

namespace Gulf\Payments\Presets;

use Gulf\Payments\Contracts\ConfigPreset;

/**
 * "gulf" — GCC-market defaults: a 3-decimal Gulf currency (brick/money's own
 * ISO-4217 exponent table already handles KWD/BHD/OMR correctly — this preset
 * only picks one as the default so a Gulf-market install is not stuck on the
 * neutral USD base default). Flows are unchanged from the shipped defaults.
 */
final class GulfPreset implements ConfigPreset
{
    public function key(): string
    {
        return 'gulf';
    }

    public function label(): string
    {
        return 'Gulf (GCC market defaults)';
    }

    public function defaults(): array
    {
        return [
            'money' => [
                'default_currency' => 'KWD',
            ],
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
            ],
        ];
    }
}
