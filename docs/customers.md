# Customers & the payment‑method vault (`Payments::customers()`)

v2.0.0 Wave 2 adds a first‑class customer surface and payment‑method vault on top of
the frozen v1 core. It is **opt‑in**: publish the `customers` (and, for the vault,
`vault`) schema modules and it lights up; leave them off and the default two‑table
install is byte‑identical.

```bash
php artisan payments:install --with=customers --with=vault
# then set the flags (or the PAYMENTS_SCHEMA_* env):
# config/payments.php → 'schema' => ['customers' => true, 'vault' => true, ...]
```

The surface rides entirely on OPTIONAL driver side‑interfaces
(`Contracts\ManagesCustomers`, instanceof‑gated + `Capability::ManageCustomers`) —
the `GatewayDriver` contract is untouched. A driver that does not implement it (or
disclaims the capability) fails loudly with `UnsupportedCapability`.

> **PLATFORM‑ONLY in v2.0.0.** Customers are account‑local. Every op is called with
> a null connected‑account context; passing a connected account (`saveCard([...,
> 'connected_account' => 'acct_…'])`, or a non‑null `$connectedAccountId` at the
> driver) is **rejected** with a clear error. Connected‑account customers are
> deferred to v2.1 (Edge 2).

## The surface

`Payments::customers()` returns a thin sub‑manager over the driver side‑interface
plus the `CustomerSync` / `VaultSync` sole‑writer services. **Every list/search/
methods op returns an `Illuminate\Support\Collection` — never the driver's raw
array shape.**

```php
use Gulf\Payments\Data\CustomerProfile;
use Gulf\Payments\Data\Address;

// Create a gateway customer + local mirror (optionally owner‑morphed).
$profile = new CustomerProfile(
    email: 'a@example.test',
    name: 'Amina',
    phone: '+96500000000',
    address: new Address(line1: '1 Main St', city: 'Kuwait City', country: 'KW'),
    preferredLocales: ['ar', 'en'],
    defaultPaymentMethod: 'pm_123',        // → invoice_settings.default_payment_method
    metadata: ['tier' => 'gold'],
);
$customer = Payments::customers()->create($profile, $user);   // CustomerResult

Payments::customers()->retrieve($cus);                        // CustomerResult (gateway read)
Payments::customers()->update($cus, $profile);                // re‑syncs the mirror
Payments::customers()->delete($cus);                          // LOCAL soft‑delete
Payments::customers()->delete($cus, onGateway: true);         // + gateway delete (irreversible)

Payments::customers()->all(['email' => 'a@example.test']);    // Collection<PaymentCustomer> (local‑first)
Payments::customers()->search('amina');                       // Collection (local‑first)
Payments::customers()->search('amina', onGateway: true);      // Collection<CustomerResult> (Stripe Search)
Payments::customers()->forOwner($user);                       // ?CustomerResult
Payments::customers()->createOrGet($user);                    // idempotent + race‑safe

// Payment methods (the vault):
Payments::customers()->attach($cus, 'pm_123');                // PaymentMethodResult (+ card columns filled)
Payments::customers()->detach('pm_123');
Payments::customers()->paymentMethods($cus);                  // Collection<PaymentMethod>
Payments::customers()->setDefault($cus, 'pm_123');            // invoice_settings.default_payment_method
```

### `createOrGet` — idempotent + race‑safe

`createOrGet($owner)` returns the owner's existing gateway customer or mints one.
It carries a **deterministic Stripe idempotency key** —
`customer:<gateway>:<owner-type>:<owner-id>:<tenant>` (the gateway segment
included) — so two concurrent calls return the **same** `cus_` rather than
duplicating. The local row is guarded by a `unique(gateway, owner_type, owner_id,
tenant_id)` index; a lost insert race is adopted (adopt‑on‑`UniqueConstraintViolation`)
instead of duplicating. The `Concerns\HasGatewayCustomer` trait exposes the same on
your owner model: `$user->createOrGetGatewayCustomer()`, `$user->gatewayCustomerId()`,
`$user->asGatewayCustomer()`.

### Default payment method (Stripe change 5)

`setDefault()` writes **`invoice_settings.default_payment_method`** — the only
durable Stripe default. `VaultSync` mirrors the one‑per‑customer `is_default` flag
locally (clear‑others‑then‑set) in a single transaction, and re‑syncs the customer
mirror's `default_payment_method` column.

### Vault card details (closes 1.0 caveat #2)

`attach()` / `paymentMethods()` read `brand`, `last4`, `exp_month`, `exp_year`,
`fingerprint`, `type` off the driver's `retrievePaymentMethod` / `listPaymentMethods`
result and `VaultSync` writes them to the already‑present `payment_methods` columns,
closing the v1 vault‑null limitation. All new‑column writes are `Schema::hasColumn`
guarded.

## Stripe Search caveats (Fable change 6)

`Payments::customers()->search($query, onGateway: true)` uses **Stripe Search**,
which is **eventually consistent** — a customer created in the last **~1 minute may
not appear** — and is **not available in all regions/API modes**. Prefer the
default **local‑first** search (`onGateway: false`, a `LIKE` over the local mirror's
`email` / `gateway_reference`) for read‑after‑write correctness; use the gateway
search only for records the package never mirrored.

## Events (all after‑commit, idempotent across API/webhook convergence)

- `CustomerCreated` / `CustomerUpdated` / `CustomerDeleted` (`PaymentCustomer`)
- `PaymentMethodAttached` / `PaymentMethodDetached` / `PaymentMethodUpdated`
  (`PaymentMethod`)

Both the API path and the `customer.*` / `payment_method.*` webhook **side branch**
converge on the same sole‑writer services, so a customer is upserted identically no
matter which observes it first, and a redelivery never double‑fires.

## Webhooks

- **`customer.created/updated/deleted`** (keyed on `cus_`) and
  **`payment_method.attached/detached/automatically_updated`** (keyed on `pm_`) are a
  **side branch**: the ingress claims the `(gateway, event_id)` dedupe slot first,
  routes to `CustomerSync` / `VaultSync`, and **never** matches a payments row or
  touches the transitioner. The 202‑no‑consume guarantee for genuine payment events
  is unaffected.
- `setup_intent.*` is **mainline** — see [`save-card.md`](save-card.md).
