<?php

declare(strict_types=1);

namespace Gulf\Payments;

use Closure;
use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\TenantResolver;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewaySdkMissing;
use Gulf\Payments\Exceptions\PaymentException;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;

/**
 * Resolves a GatewayDriver from config('payments.gateways.<name>.driver') via
 * the container. This is the open/closed extension seam: a gateway is "the
 * class named in config", autowired — there is no runtime registry.
 *
 * Responsibilities:
 *  - name resolution (explicit name, or the default flow's gateway);
 *  - extend(): register a custom driver factory (last-wins);
 *  - tenant-aware resolution cache keyed "<name>:<tenantId>" so a TenantResolver
 *    can vary credentials per request; single-tenant fast path when unbound;
 *  - SDK guard: throw GatewaySdkMissing (never a raw "class not found");
 *  - idempotency-key namespacing (effectiveIdempotencyKey) — the payments table
 *    has a single-column unique on idempotency_key, so the "<tenant>:<key>"
 *    prefix is what makes it tenant-safe;
 *  - the flow-strategy registry seam (registerFlow / flowClassFor) that M2 flows
 *    self-register into via the service provider.
 */
class GatewayManager
{
    /**
     * Custom driver factories registered via extend(), keyed by gateway name.
     *
     * @var array<string, Closure(Container, array<string, mixed>): GatewayDriver>
     */
    private array $extensions = [];

    /**
     * Resolved driver instances cached per "<name>:<tenantId>".
     *
     * @var array<string, GatewayDriver>
     */
    private array $resolved = [];

    /**
     * Strategy-name => flow-class map. M2 flows self-register here.
     *
     * @var array<string, class-string>
     */
    private array $flows = [];

    public function __construct(
        private readonly Container $container,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * Resolve a driver by gateway name. When $name is null the default flow's
     * gateway is used (config('payments.flows.<default>.gateway')).
     */
    public function gateway(?string $name = null): GatewayDriver
    {
        $name ??= $this->defaultGatewayName();

        $tenantId = $this->currentTenantId();
        $cacheKey = $name.':'.($tenantId ?? '');

        return $this->resolved[$cacheKey] ??= $this->resolve($name, $tenantId);
    }

    /**
     * Register (last-wins) a custom driver factory for a gateway name. The
     * factory receives the container and the gateway's merged config array.
     *
     * @param  Closure(Container, array<string, mixed>): GatewayDriver  $factory
     */
    public function extend(string $name, Closure $factory): self
    {
        $this->extensions[$name] = $factory;

        // Invalidate any cached resolution for this name across tenants.
        foreach (array_keys($this->resolved) as $key) {
            if (str_starts_with($key, $name.':')) {
                unset($this->resolved[$key]);
            }
        }

        return $this;
    }

    /**
     * Register a flow strategy name => class mapping. The provider calls this for
     * each M2 flow so the PaymentManager and ConfigValidator can resolve a
     * strategy string to its class.
     *
     * @param  class-string  $class
     */
    public function registerFlow(string $name, string $class): self
    {
        $this->flows[$name] = $class;

        return $this;
    }

    /**
     * The class registered for a strategy name, or null when none is registered
     * (M1: none are, until M2 ships the flows).
     *
     * @return class-string|null
     */
    public function flowClassFor(string $strategy): ?string
    {
        return $this->flows[$strategy] ?? null;
    }

    /**
     * The full strategy-name => class map (diagnostics / M2 wiring).
     *
     * @return array<string, class-string>
     */
    public function registeredFlows(): array
    {
        return $this->flows;
    }

    /**
     * Compute the effective, persisted idempotency key.
     *
     * Returns null only when idempotency is disabled AND no app key was given
     * (the nullable column then stays NULL — no dedup for that row). Otherwise
     * it returns ($appKey ?? a fresh UUIDv7). When a tenant is in scope the
     * tenant segment is LENGTH-PREFIXED ("<len>:<tenantId>:<key>") so the single
     * column DB unique is tenant-safe AND unambiguous even when the tenant id or
     * key contain ':' (a plain "<tenant>:<key>" join would collide, e.g.
     * tenant "a:b"+key "c" vs tenant "a"+key "b:c"). F9.
     *
     * v2.0.0 Wave 4 (Connect charge models): a DIRECT charge passes the trailing
     * $connectedAccountId so two sellers' same-tenant, same-underlying-key ops
     * never share a global idempotency_key. The acct segment is appended AFTER
     * the tenant segment as a LENGTH-PREFIXED "|a<len>:<acct>" token (the "|a"
     * delimiter is distinct from the tenant "<len>:" join, and the length prefix
     * makes distinct accounts always produce distinct keys). The no-connect call
     * ($connectedAccountId === null) skips the block entirely and is
     * BYTE-IDENTICAL to the pre-Wave-4 key. The Stripe-Account header itself
     * always rides the PLATFORM api_key — the acct id here is a key dimension
     * only, never a swapped secret.
     */
    public function effectiveIdempotencyKey(?string $appKey, ?string $tenantId = null, ?string $connectedAccountId = null): ?string
    {
        $enabled = (bool) $this->config->get('payments.idempotency.enabled', true);

        if (! $enabled && $appKey === null) {
            return null;
        }

        $key = $appKey ?? (string) Str::uuid7();

        if ($tenantId !== null && $tenantId !== '') {
            $key = strlen($tenantId).':'.$tenantId.':'.$key;
        }

        if ($connectedAccountId !== null && $connectedAccountId !== '') {
            $key .= '|a'.strlen($connectedAccountId).':'.$connectedAccountId;
        }

        return $key;
    }

    /**
     * The current tenant id from the configured TenantResolver, or null on the
     * single-tenant fast path (no resolver bound/configured).
     */
    public function currentTenantId(): ?string
    {
        return $this->tenantResolver()?->currentTenantId();
    }

    /**
     * The gateway name of the default flow.
     */
    public function defaultGatewayName(): string
    {
        $defaultFlow = (string) $this->config->get('payments.default', '');
        $gateway = $this->config->get("payments.flows.{$defaultFlow}.gateway");

        if (! is_string($gateway) || $gateway === '') {
            throw GatewayConfigurationException::undefinedFlow($defaultFlow);
        }

        return $gateway;
    }

    /**
     * Build a driver instance for $name (uncached).
     */
    private function resolve(string $name, ?string $tenantId): GatewayDriver
    {
        $baseConfig = $this->config->get("payments.gateways.{$name}");

        if (! is_array($baseConfig)) {
            throw GatewayConfigurationException::undefinedGateway($name);
        }

        $config = $baseConfig + $this->tenantOverrides($name, $tenantId);

        if (isset($this->extensions[$name])) {
            return ($this->extensions[$name])($this->container, $config);
        }

        $driverClass = $config['driver'] ?? null;

        if (! is_string($driverClass) || $driverClass === '') {
            throw GatewayConfigurationException::missingDriver($name);
        }

        if (! class_exists($driverClass)) {
            // A configured driver class that is absent means its SDK/package was
            // never installed. Surface the actionable SDK-missing error rather
            // than a raw container "class not found".
            throw GatewaySdkMissing::for($name, $driverClass, 'dev-main');
        }

        try {
            /** @var GatewayDriver $driver */
            $driver = $this->container->make($driverClass);
        } catch (\Throwable $e) {
            // The driver's own guards (e.g. StripeGateway throwing GatewaySdkMissing
            // at construct, or an UnsupportedCapability) are already actionable —
            // propagate them unchanged rather than masking them.
            if ($e instanceof PaymentException) {
                throw $e;
            }

            // A non-package resolution failure (a genuinely absent/broken binding)
            // — re-throw as an actionable configuration error.
            throw new GatewayConfigurationException(
                "Failed to resolve driver [{$driverClass}] for gateway [{$name}]: {$e->getMessage()}",
                ['gateway' => $name, 'driver' => $driverClass],
                0,
                $e,
            );
        }

        if (! $driver instanceof GatewayDriver) {
            throw GatewayConfigurationException::missingDriver($name);
        }

        return $driver;
    }

    /**
     * Per-tenant config overrides from the resolver, merged over base config.
     *
     * @return array<string, mixed>
     */
    private function tenantOverrides(string $gateway, ?string $tenantId): array
    {
        return $this->tenantResolver()?->gatewayConfig($gateway, $tenantId) ?? [];
    }

    private function tenantResolver(): ?TenantResolver
    {
        $configured = $this->config->get('payments.tenancy.resolver');

        // An explicit resolver class name takes precedence.
        if (is_string($configured) && $configured !== '') {
            if ($this->container->bound($configured) || class_exists($configured)) {
                /** @var TenantResolver $resolver */
                $resolver = $this->container->make($configured);

                return $resolver;
            }
        }

        // Otherwise a bound TenantResolver contract is used if present.
        if ($this->container->bound(TenantResolver::class)) {
            /** @var TenantResolver $resolver */
            $resolver = $this->container->make(TenantResolver::class);

            return $resolver;
        }

        return null;
    }
}
