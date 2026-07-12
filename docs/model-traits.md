# Model integration traits

`gulf/payments` ships a set of Eloquent traits (namespace `Gulf\Payments\Concerns`)
that wire your own models into the payment ledger — **read-side accessors**,
**write-side builder sugar**, and the customer / vault / connected-account
surfaces. They add **no columns**: every trait reads/writes the package's own
tables through the polymorphic `subject` morph and the module tables.

There are two model *roles*:

- **The subject** — the thing being paid for (`Order`, `Booking`, `Invoice`).
  Mix in `Payable` (or just `HasPayments` for read-only).
- **The owner** — the party who holds the gateway identity (`User`, `Team`).
  Mix in `HasGatewayCustomer` / `HasPaymentMethods` (customer + vault) and, for
  sellers, `HasConnectedAccount`.

---

## The subject: `Payable` and `HasPayments`

### `HasPayments` — read side

Pure-read access to a subject's payment rows — the inverse of
`Models\Payment::subject()`. No writes, no new columns; it reads the `payments`
table through the model class at `config('payments.persistence.model')`.

```php
use Gulf\Payments\Concerns\HasPayments;

class Order extends Model
{
    use HasPayments;
}
```

| Method | Returns | Notes |
| --- | --- | --- |
| `payments()` | `MorphMany<Payment>` | Every ledger row for this subject (unordered). |
| `payment()` | `?Payment` | The most recent row (`latest('id')`), or null. |
| `paymentStatus()` | `?PaymentStatus` | The latest row's status. |
| `isPaid()` | `bool` | True once the latest **non-`save_card`** row has actually collected funds (successful state + positive captured amount, or `Succeeded`). |
| `isPaymentPending()` | `bool` | True while the latest non-`save_card` row is in flight (exists, not terminal, not paid). |
| `totalPaid()` | `Money` | Sum of `amount_captured` across rows (excludes zero-amount `save_card` rows). |
| `totalRefunded()` | `Money` | Sum of `amount_refunded` across rows. |

> A zero-amount `save_card` row moves no money, so it is **excluded** from
> `isPaid()`, `isPaymentPending()`, and `totalPaid()` — a saved card never reads
> as a paid order. See [save-card.md](save-card.md).

### `Payable` — write side (includes the read side)

`Payable` `use`s `HasPayments`, then adds write-side sugar over the `Payments`
facade. Each method returns a `PendingPaymentBuilder` **pre-attached to `$this`
via `->for($this)`** and never executes — you always finish with `->execute()`.

```php
use Gulf\Payments\Concerns\Payable;

class Order extends Model
{
    use Payable;   // read + write
}
```

| Method | Returns a builder for |
| --- | --- |
| `pay(?string $flow = null)` | The named flow (default `config('payments.default')`). |
| `holdPayment(?string $flow = 'book_pay_later')` | A hold / authorize-capture flow. |
| `depositPayment(?string $flow = 'deposit_balance')` | A deposit + balance flow. |

```php
// Write: charge the order
$order->pay()
    ->charge(Money::of('49.00', 'USD'))
    ->paymentMethod($pmId)
    ->execute();

// Read: reflect status
if ($order->isPaid()) { /* fulfil */ }
```

> The write entrypoint is `pay()`, **not** `payment()` — so it never shadows the
> `HasPayments::payment(): ?Payment` read accessor the read methods rely on.
> Read with `$order->payment()`; write with `$order->pay()->…->execute()`.

---

## The owner: customers, vault, and Connect

Mix these onto the model that owns the gateway identity — the same model
referenced by `PaymentCustomer::owner()` / `PaymentConnectedAccount::owner()`
(typically `User` or `Team`). Each defaults the gateway to the configured default
and the tenant to the bound `TenantResolver`'s current tenant, and each read
method **degrades to null when its module is off** (table absent), so an
off-module install never hits a missing table.

### `HasGatewayCustomer` — the gateway customer identity (module: `customers`)

Resolves the owner's per-gateway/per-tenant `cus_...` and delegates
create-or-adopt to `CustomerManager` (race-safe via the owner-unique index).

| Method | Returns | Role |
| --- | --- | --- |
| `asGatewayCustomer(?string $gateway = null)` | `CustomerContext` | A read-only carrier of this owner's customer identity (`reference` is null when none exists yet). |
| `createOrGetGatewayCustomer(?CustomerProfile, ?string $gateway = null)` | `CustomerResult` | Create — or adopt an existing — gateway customer for this owner. |
| `gatewayCustomerId(?string $gateway = null)` | `?string` | This owner's `cus_...`, or null. |

### `HasPaymentMethods` — the saved-card vault (modules: `customers` + `vault`)

Read helpers over the vault tables. Only meaningful when both modules are
installed.

| Method | Returns |
| --- | --- |
| `paymentCustomers()` | `HasMany<PaymentCustomer>` — one identity per gateway/tenant. |
| `paymentMethods()` | `Collection<PaymentMethod>` — every vaulted method across this owner's customers. |
| `defaultPaymentMethod()` | `?PaymentMethod` — the owner's default vaulted method. |

### `HasConnectedAccount` — Stripe Connect seller identity (module: `connected_accounts`)

For a seller/vendor model. Resolves the owner's per-gateway `acct_...` and
delegates create to `ConnectManager`.

| Method | Returns | Role |
| --- | --- | --- |
| `asConnectedAccount(?string $gateway = null)` | `?ConnectedAccount` | A read-only view of this owner's connected account (charges/payouts enabled, requirements, disabled reason), or null. |
| `createConnectedAccount(AccountType $type, ?string $gateway = null)` | `ConnectedAccount` | Create a Stripe Connect account for this owner. |
| `connectedAccountReference(?string $gateway = null)` | `?string` | This owner's `acct_...`, or null. |

See [connect/onboarding.md](connect/onboarding.md).

---

## Auto-resolving the customer on a charge (opt-in)

When the subject's `->for($owner)` uses `HasGatewayCustomer` and the owner
already has a `cus_...`, you can have that reference threaded into a charge
automatically — set `config('payments.customers.auto_resolve')` (or
`PAYMENTS_CUSTOMERS_AUTO_RESOLVE=true`). It is **off by default**: with it off, a
charge never silently attaches a customer you did not name via `->customer(...)`.
Requires the `customers` module.

## Related

- [customers.md](customers.md) — the `Payments::customers()` surface these traits sit alongside.
- [flows/pay-now.md](flows/pay-now.md) and the other flow pages — what the builder from `pay()` drives.
- [schema-modules.md](schema-modules.md) — the modules the owner-side traits depend on.
