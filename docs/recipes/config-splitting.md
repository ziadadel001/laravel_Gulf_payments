# Recipe: splitting `config/payments.php` across files

Large installs (many gateways, many flows across several verticals) can make
a single `config/payments.php` unwieldy. The package does **not** implement
multi-file config loading — `config:cache` flattens every config file to one
PHP array keyed by filename regardless, so package-side reassembly of
fragments at boot would defeat config caching for zero functional gain
(rejected explicitly in `FABLE_ROADMAP.md`). Do the splitting yourself, in
your own published `config/payments.php`, with plain `array_replace_recursive`
(or `array_merge` for shallow sections):

```php
<?php // config/payments.php

return array_replace_recursive(
    require __DIR__.'/payments/base.php',
    require __DIR__.'/payments/gateways.php',
    require __DIR__.'/payments/flows.ecommerce.php',
    require __DIR__.'/payments/flows.subscriptions.php',
);
```

```php
<?php // config/payments/flows.ecommerce.php

return [
    'flows' => [
        'pay_now' => [
            'gateway' => 'stripe',
            'strategy' => 'payment_intent',
            'params' => ['capture' => 'automatic', 'confirmation' => 'automatic'],
        ],
    ],
];
```

```php
<?php // config/payments/flows.subscriptions.php

return [
    'flows' => [
        'pro_plan_monthly' => [
            'gateway' => 'stripe',
            'strategy' => 'recurring',
            'params' => ['off_session' => true],
        ],
    ],
];
```

`array_replace_recursive` merges nested arrays key-by-key (later files win on
leaf conflicts), so `flows.ecommerce.php`'s `pay_now` and
`flows.subscriptions.php`'s `pro_plan_monthly` both land in the final
`flows` array without clobbering each other — exactly what
`ConfigPreset::defaults()`'s own floor-merge does internally (see
`Support\PresetRegistry`), just applied one layer earlier, entirely inside
your own config file.

## Why not a package-level split mechanism

- `php artisan config:cache` `require`s every `config/*.php` file into ONE
  merged array under its filename key. There is no hook point between "the
  file is required" and "the value is cached" for a package to inject a
  second require — the split has to happen INSIDE the one file Laravel loads
  for the `payments` key, which is exactly the pattern above.
- This keeps `payments:config:diff` (see the CLI reference) working
  unmodified: it diffs the array your `config/payments.php` ultimately
  returns, regardless of how many files you assembled it from.
