# Recipe: env-var conventions & tenant credentials

## `{GATEWAY}_{FIELD}` env convention

Every shipped gateway config block reads from env using a consistent
`{GATEWAY}_{FIELD}` naming convention — follow it for any gateway you add so
`payments:doctor`'s env-key-collision rule and your own `.env.example` stay
predictable:

```
STRIPE_SECRET=
STRIPE_KEY=
STRIPE_WEBHOOK_SECRET=
STRIPE_API_VERSION=
STRIPE_TIMEOUT=30
```

A second gateway follows the same shape:

```
PAYTABS_SECRET=
PAYTABS_PROFILE_ID=
PAYTABS_WEBHOOK_SECRET=
```

`Installable::envKeys()` is the contract that documents exactly which keys a
gateway installer will append to `.env`/`.env.example` — keep the prefix
matching the gateway's `key()` (uppercased) so `payments:doctor`'s
env-collision rule can reason about which keys belong to which gateway
without guessing.

### Why this matters for `payments:doctor`

The env-key-collision rule flags two gateways that would read the SAME env
var (e.g. both defaulting to `SECRET` without a gateway-specific prefix) —
this is exactly the class of bug the naming convention above prevents by
construction. Always prefix; never share a bare field name (`SECRET`,
`KEY`, `WEBHOOK_SECRET`) across gateways.

## Tenant credentials come from `TenantResolver`, NEVER env

`.env` is a single, process-wide file — it is structurally wrong for
per-tenant credentials in a multi-tenant app (every tenant would need its own
deploy, or you'd have to smuggle a tenant id into an env var name, which
`payments:doctor`'s collision rule would then rightly flag). The package's
answer is the `Contracts\TenantResolver` seam, resolved once per request and
consulted by `GatewayManager` BEFORE a driver is constructed:

```php
final class DatabaseTenantResolver implements \Gulf\Payments\Contracts\TenantResolver
{
    public function currentTenantId(): ?string
    {
        return tenant()?->id;
    }

    public function gatewayConfig(string $gateway, ?string $tenantId): array
    {
        if ($tenantId === null) {
            return [];
        }

        $credentials = TenantGatewayCredential::query()
            ->where('tenant_id', $tenantId)
            ->where('gateway', $gateway)
            ->first();

        if ($credentials === null) {
            return [];
        }

        // Only the keys you want to override per tenant — everything else
        // (timeout, api_version, ...) still falls back to config/payments.php.
        return [
            'secret' => decrypt($credentials->secret),
            'publishable' => $credentials->publishable,
            'webhook_secret' => decrypt($credentials->webhook_secret),
        ];
    }
}
```

```php
// config/payments.php
'tenancy' => [
    'resolver' => \App\Support\DatabaseTenantResolver::class,
],
```

Store the encrypted credential per tenant in your OWN table (never in
`.env`, never in the package's `payments` table — tenant credentials are
business data, not payment-ledger data). `GatewayManager` merges
`gatewayConfig()`'s return value over the gateway's base `config/payments.php`
block and caches the resolved driver per `"<gateway>:<tenantId>"`, so
switching tenants mid-process (e.g. a queue worker processing jobs for
different tenants) always resolves fresh, correctly-scoped credentials.
