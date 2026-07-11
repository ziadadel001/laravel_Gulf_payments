# Connected accounts — onboarding & lifecycle

> v2.0.0 **Wave 3** — Stripe Connect **account** onboarding + CRUD + the connect
> webhook ingress. This wave is the account lifecycle only: charge-model routing
> (direct/destination charges, `on_behalf_of`, transfer groups) is **Wave 4** and
> money movement (transfers, payouts, application-fee refunds) is **Wave 5**.

`Payments::connect()` is a first-class connected-account surface, opt-in via the
`connected_accounts` schema module. It rides on the OPTIONAL
`Contracts\SupportsConnectedAccounts` driver side-interface (the frozen
`GatewayDriver` is untouched — the same `instanceof`-gating as
`SupportsRefundManagement` / `ManagesCustomers`) and the `Services\ConnectedAccountSync`
sole-writer. Every list op returns an `Illuminate\Support\Collection`, never the
driver array shape; every account read/mutation returns a `Data\ConnectedAccount`.

**Platform-key (Wave 3):** every account op is issued with the platform key and
**no `Stripe-Account` header** — account CRUD is platform-scoped.

## Enable the module

```bash
php artisan payments:install --with=connected_accounts
```

```env
PAYMENTS_SCHEMA_CONNECTED_ACCOUNTS=true
STRIPE_CONNECT_WEBHOOK_SECRET=whsec_...   # the SEPARATE connect signing secret
```

Then `php artisan migrate`. The `connected_accounts` module is **dual-gated** (the
flag **and** the `payment_connected_accounts` table existing), so a flag with no
migration is a silent no-op, never a fatal.

## The three account types

`Enums\AccountType` maps 1:1 onto Stripe's `accounts.create` `type`:

| Type | Onboarding / dashboard | Use |
| --- | --- | --- |
| `Express` | Platform-managed onboarding + a Stripe-hosted Express dashboard (the login-link surface). | The first-class marketplace default. |
| `Standard` | The connected user owns a full Stripe dashboard; the platform only creates + links for onboarding. | Sellers who want their own Stripe relationship. |
| `Custom` | The platform owns everything (no Stripe dashboard); requirements are surfaced to the platform to resolve. | Fully white-labelled payouts. |

## Create an account

```php
use Gulf\Payments\Data\ConnectAccountRequest;
use Gulf\Payments\Enums\AccountType;
use Gulf\Payments\Facades\Payments;

$account = Payments::connect()->createAccount(new ConnectAccountRequest(
    type: AccountType::Express,
    country: 'US',
    email: 'seller@example.test',
    requestedCapabilities: ['card_payments', 'transfers'], // the default
    owner: $seller,   // optional Eloquent owner (morphed onto the local mirror)
));

$account->reference;        // "acct_..."
$account->chargesEnabled;   // bool
$account->payoutsEnabled;   // bool
```

The create **persists a local mirror** (`payment_connected_accounts`) through the
sole-writer `ConnectedAccountSync` and fires `Events\ConnectedAccountCreated`. When
`owner:` is supplied the owner morph (`owner_type` / `owner_id`) is bound.

### From the owner model (`Concerns\HasConnectedAccount`)

Mix `HasConnectedAccount` onto your seller/vendor model for owner-first ergonomics.
Its read methods **return `null` when the module is off**, so an off-module install
never hits a missing table.

```php
class Seller extends Model
{
    use \Gulf\Payments\Concerns\HasConnectedAccount;
}

$seller->createConnectedAccount(AccountType::Express);   // Data\ConnectedAccount
$seller->connectedAccountReference();                    // "acct_..." | null
$seller->asConnectedAccount();                           // Data\ConnectedAccount | null
```

## Onboarding links (Express / Standard) & login links (Express)

An **account link** is a single-use, short-lived hosted onboarding (or update)
URL. A **login link** opens the Express dashboard. **Neither is ever persisted** —
regenerate on demand.

```php
$link = Payments::connect()->onboardingLink(
    $account->reference,
    refreshUrl: route('connect.refresh'),   // where Stripe sends the user if the link expires
    returnUrl:  route('connect.return'),    // where the user lands on completion
);
return redirect()->away($link->url);        // $link->expiresAt is set for account links

// Re-open onboarding to update an already-onboarded account:
Payments::connect()->onboardingLink($ref, $refresh, $return, AccountLinkType::AccountUpdate);

// Express dashboard login (no expiry):
$login = Payments::connect()->loginLink($account->reference);
```

## Retrieve / update / reject / delete / list

```php
Payments::connect()->retrieveAccount($ref);              // pure gateway read (no local upsert)
Payments::connect()->syncAccount($ref);                  // force retrieve + local upsert

Payments::connect()->updateAccount($ref, new ConnectAccountUpdate(
    email: 'new@example.test',
    businessProfile: ['url' => 'https://seller.example'],
    requestedCapabilities: ['transfers'],
    metadata: ['tier' => 'gold'],
));                                                       // re-syncs the mirror

Payments::connect()->rejectAccount($ref, 'fraud');       // {fraud, terms_of_service, other}
Payments::connect()->deleteAccount($ref);                // bool; marks the mirror deauthorized

Payments::connect()->listAccounts(new ConnectAccountQuery(limit: 20));
// LOCAL-FIRST when the module is on → Collection<PaymentConnectedAccount> (zero gateway calls);
// module off → Collection<Data\ConnectedAccount> projected from the gateway list.
```

> **`listAccounts()` returns ALL mirrored rows — including deauthorized ones.**
> With the module on, the local-first list reflects every row `ConnectedAccountSync`
> has ever upserted, and a `deauthorized_at` row (from a delete or an
> `account.application.deauthorized` webhook) is **not** hidden (there is no global
> soft-delete scope — the R1 lesson below). To list only usable accounts, apply the
> `active()` scope, which filters out deauthorized rows behind a `hasColumn` guard:
>
> ```php
> use Gulf\Payments\Models\PaymentConnectedAccount;
>
> PaymentConnectedAccount::query()->active()->get();   // excludes deauthorized_at rows
> ```

**`rejectAccount` validates the reason at the manager layer** against Stripe's
allowed set `{fraud, terms_of_service, other}` and throws
`InvalidArgumentException` **before** the gateway is called, rather than surfacing
an opaque gateway error.

## Custom accounts — requirements readout

`Data\ConnectedAccount` carries the Stripe `requirements` sub-object and
`disabledReason` so a Custom-account platform can surface what is still due:

```php
$account = Payments::connect()->syncAccount($ref);

$account->requirements['currently_due'] ?? [];   // fields to collect now
$account->requirements['past_due'] ?? [];        // overdue → the account is restricted
$account->disabledReason;                        // requirements.disabled_reason (null when enabled)
```

## Events (all after-commit)

| Event | When |
| --- | --- |
| `ConnectedAccountCreated` | On a genuine insert of the local mirror. |
| `ConnectedAccountUpdated` | On every converging write to an existing mirror row. |
| `ConnectedAccountReady` | **Exactly once**, on the `charges_enabled && payouts_enabled` `false→true` flip. Never refires on a later steady-state update. |
| `ConnectedAccountRestricted` | When `requirements.past_due` becomes non-empty **or** `disabled_reason` becomes non-null. |
| `ConnectedAccountDeauthorized` | Once, when `deauthorized_at` is first stamped (delete or `account.application.deauthorized`). |

Each carries the `Models\PaymentConnectedAccount`.

## The local mirror & the R1 lesson

`Models\PaymentConnectedAccount` (`payment_connected_accounts`) mirrors the
onboarding-capability state the `account.*` webhooks report. Identity is
`unique(gateway, gateway_reference)` (a Stripe `acct_` is globally unique per
gateway) plus the wider `unique(gateway, gateway_reference, tenant_id)`.

`deauthorized_at` is a **plain nullable timestamp** — **not** `SoftDeletes`. The
model carries **no** unconditional global read scope; any "hide deauthorized"
filter is applied **per query** behind a `hasColumn` guard (`scopeActive()`), and
`isDeauthorized()` probes the column per call. So a partial/un-migrated table
lacking `deauthorized_at` degrades to an unfiltered read rather than fataling.

## Not in this wave

- **No `payments.connected_account_id` core column** — that is Wave 4 (charge models).
- **No charge-model builder verbs** (`->directTo()` / `->onBehalfOf()` / `->transferGroup()`).
- **No transfers / payouts / application-fee refunds** — Wave 5.

## Backfill

`php artisan payments:backfill-connected-accounts [--dry-run]` retro-upserts
`payment_connected_accounts` rows from already-retained `account.updated` /
`account.application.deauthorized` payloads in `payment_webhook_events`
(idempotent; a no-op FAILURE with a clear message when the module is off).

See [`docs/connect/webhooks.md`](webhooks.md) for the `/connect` ingress, the
separate signing secret, and the acct-prefixed dedupe.
