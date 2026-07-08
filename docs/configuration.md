# Configuration

Everything lives in `config/payments.php` (published by
`php artisan payments:install`). It is the single source of truth: config
supplies **data**, never logic. Below is the full file annotated.

## `default`

```php
'default' => env('PAYMENTS_DEFAULT_FLOW', 'pay_now'),
```

The flow used when `Payments::flow()` is called with no name. Must be a key in
`flows`. Ships as `pay_now`.

## `money`

```php
'money' => [
    'default_currency' => env('PAYMENTS_CURRENCY', 'USD'),
],
```

`brick/money` is the ISO-4217 source of truth for precision. `default_currency`
declares the project's default; in practice every builder call supplies its own
`Money`, which already carries the authoritative currency (the manager derives the
ledger currency from that `Money`, not from `default_currency`). Pass a
3-decimal `Money::of('12.500', 'KWD')` and the ledger records `12500` minor units.

## `idempotency`

```php
'idempotency' => [
    'enabled' => env('PAYMENTS_IDEMPOTENCY', true),
    'reuse_window' => 86400,
],
```

- `enabled` — when `true`, the manager auto-mints a UUIDv7 idempotency key if the
  app supplies none. When `false`, an app-supplied `->idempotencyKey()` is still
  forwarded, but no key is auto-minted. **Dedup is never fully off:** the
  single-column DB unique index on `idempotency_key` always applies.
- `reuse_window` — seconds of inactivity after which a stuck `created` row is
  eligible for reconciliation by `ReconcilePendingPayments` (the poll safety net).

## `webhooks`

```php
'webhooks' => [
    'enabled' => env('PAYMENTS_WEBHOOKS', true),
    'prefix' => 'payments/webhook',
    'middleware' => ['api'],
    'tolerance' => 300,
],
```

- `enabled` — register the ingress route `POST {prefix}/{gateway}`. When `false`
  the route does not exist and confirmation relies on the reconcile poll
  (`ReconcilePendingPayments`).
- `prefix` — the route prefix. Default yields `POST payments/webhook/stripe`.
- `middleware` — middleware applied to the ingress route (default `['api']`).
- `tolerance` — signature timestamp window in seconds; events older than this fail
  verification.

See [webhooks.md](webhooks.md) for the full ingress pipeline.

## `persistence`

```php
'persistence' => [
    'enabled' => env('PAYMENTS_PERSISTENCE', true),
    'connection' => env('PAYMENTS_DB_CONNECTION'),
    'repository' => \Gulf\Payments\Repositories\EloquentPaymentRepository::class,
    'model' => \Gulf\Payments\Models\Payment::class,
],
```

- `enabled` — the owned `payments` ledger is on by default.
- `connection` — optional DB connection for the ledger (jobs honour it too).
- `repository` — swap the `PaymentRepository` implementation for a custom store.
- `model` — swap the Eloquent `Payment` model.

## `tenancy`

```php
'tenancy' => [
    'resolver' => env('PAYMENTS_TENANCY_RESOLVER'),
],
```

Optional class implementing `Gulf\Payments\Contracts\TenantResolver` for
per-request credential resolution and tenant-scoped idempotency. `null` selects
the single-tenant fast path. The idempotency unique index is a single column on
`idempotency_key`; the manager namespaces app keys per tenant as `{tenant}:{key}`,
so the same raw key is safe across tenants.

## `gateways`

```php
'gateways' => [
    'stripe' => [
        'driver' => \Gulf\Payments\Gateways\Stripe\StripeGateway::class,
        'secret' => env('STRIPE_SECRET'),
        'publishable' => env('STRIPE_KEY'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'api_version' => env('STRIPE_API_VERSION'),
        'timeout' => env('STRIPE_TIMEOUT', 30),
    ],
    // 'paypal' => ['driver' => PayPalGateway::class, ...],
],
```

Each gateway names the driver **class** (`driver`) — the open/closed extension
seam the container autowires. `api_version` defaults to the driver's pinned
version when the env is unset.

## `flows`

```php
'flows' => [
    'pay_now' => [
        'gateway' => 'stripe',
        'strategy' => 'payment_intent',
        'params' => ['capture' => 'automatic', 'confirmation' => 'automatic', 'sca' => 'required'],
    ],
    'book_pay_later' => [
        'gateway' => 'stripe',
        'strategy' => 'authorize_capture',
        'params' => ['capture' => 'manual', 'hold_for' => '24h', 'on_expiry' => 'void'],
    ],
    'deposit_balance' => [
        'gateway' => 'stripe',
        'strategy' => 'deposit_balance',
        'params' => ['deposit' => 'immediate', 'balance' => 'deferred', 'settle' => 'action', 'off_session' => true],
    ],
],
```

A flow binds a named orchestration **strategy** to a `gateway` plus data-only
`params`. Correctness lives in the strategy class, never in this array. Rename or
duplicate these freely — a `book_pay_later_48h` with a different `hold_for` is
just another entry.

### The `params` knobs

| Param          | Flows                | Meaning                                                         |
| -------------- | -------------------- | -------------------------------------------------------------- |
| `capture`      | pay_now, book_pay_later | `automatic` or `manual` capture.                            |
| `confirmation` | pay_now              | `automatic` \| `manual` \| `webhook` \| `poll`.                |
| `sca`          | pay_now              | SCA requirement hint.                                          |
| `hold_for`     | book_pay_later       | Documented default hold window.                                |
| `on_expiry`    | book_pay_later       | `void` on expiry.                                              |
| `deposit` / `balance` | deposit_balance | Deposit-now / balance-deferred markers.                     |
| `settle`       | deposit_balance      | `action` (via `settleBalance()`) or `time` (via schedule).     |
| `off_session`  | deposit_balance      | Save the PM and confirm the balance off-session.               |

## Boot-time validation

`ConfigValidator` runs at boot (outside console). Each flow declares
`requiredCapabilities()` and they are checked against the resolved gateway's
`supports()`. A flow that needs a capability its gateway lacks — or an undefined
gateway/flow — fails on **deploy**, not on the first customer charge. Credential-
less boots (e.g. during `payments:install`) are tolerated; a missing SDK or
unresolvable driver surfaces at first resolve instead.
