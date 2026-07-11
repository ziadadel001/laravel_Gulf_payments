<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics;

use Gulf\Payments\Diagnostics\Rules\ConnectWebhookSecretRule;
use Gulf\Payments\Diagnostics\Rules\CoreMigrationsRanRule;
use Gulf\Payments\Diagnostics\Rules\CurrencyIsoValidRule;
use Gulf\Payments\Diagnostics\Rules\CustomizedWebhookMiddlewareRule;
use Gulf\Payments\Diagnostics\Rules\DefaultFlowResolvesRule;
use Gulf\Payments\Diagnostics\Rules\DueBalanceBacklogRule;
use Gulf\Payments\Diagnostics\Rules\EnvKeyCollisionRule;
use Gulf\Payments\Diagnostics\Rules\ExpiringHoldsRule;
use Gulf\Payments\Diagnostics\Rules\GatewayEnvKeysPresentRule;
use Gulf\Payments\Diagnostics\Rules\OldestNonTerminalPaymentRule;
use Gulf\Payments\Diagnostics\Rules\ScheduledJobsRule;
use Gulf\Payments\Diagnostics\Rules\StatusEndpointAuthRule;
use Gulf\Payments\Diagnostics\Rules\UnknownFlowParamKeysRule;
use Gulf\Payments\Diagnostics\Rules\WebhookProcessedLagRule;
use Gulf\Payments\Diagnostics\Rules\WebhookRouteRegisteredRule;
use Gulf\Payments\Diagnostics\Rules\WebhookSecretNonEmptyRule;

/**
 * The registry of DoctorRule checks `payments:doctor` runs — mirrors
 * Installer\GatewayInstallerRegistry's shape (register / all / last-wins by
 * key). Dev rules run on every invocation; prod rules run ONLY when --prod is
 * passed. Gateway packages or the host app may register more via
 * register()/registerProd().
 *
 * Bound as a singleton by PaymentsServiceProvider via ::withBuiltIns(); apps or
 * gateway packages may rebind it or callAfterResolving() to add more rules.
 */
final class DoctorRuleRegistry
{
    /**
     * @var array<string, DoctorRule>
     */
    private array $devRules = [];

    /**
     * @var array<string, DoctorRule>
     */
    private array $prodRules = [];

    /**
     * Register (last-wins by key) a dev-time rule — runs on every invocation.
     */
    public function register(DoctorRule $rule): self
    {
        $this->devRules[$rule->key()] = $rule;

        return $this;
    }

    /**
     * Register (last-wins by key) a prod-only rule — runs only with --prod.
     */
    public function registerProd(DoctorRule $rule): self
    {
        $this->prodRules[$rule->key()] = $rule;

        return $this;
    }

    /**
     * @return array<string, DoctorRule>
     */
    public function devRules(): array
    {
        return $this->devRules;
    }

    /**
     * @return array<string, DoctorRule>
     */
    public function prodRules(): array
    {
        return $this->prodRules;
    }

    /**
     * Every registered rule, dev then prod (informational listing).
     *
     * @return array<string, DoctorRule>
     */
    public function all(): array
    {
        return $this->devRules + $this->prodRules;
    }

    /**
     * The default registry seeded with every built-in dev + prod rule. The
     * integrator may bind this directly, or start from it and add more.
     */
    public static function withBuiltIns(): self
    {
        $registry = new self;

        $registry->register(new GatewayEnvKeysPresentRule);
        $registry->register(new CoreMigrationsRanRule);
        $registry->register(new WebhookRouteRegisteredRule);
        $registry->register(new ScheduledJobsRule);
        $registry->register(new DefaultFlowResolvesRule);
        $registry->register(new WebhookSecretNonEmptyRule);
        $registry->register(new EnvKeyCollisionRule);
        $registry->register(new CurrencyIsoValidRule);
        $registry->register(new UnknownFlowParamKeysRule);
        $registry->register(new CustomizedWebhookMiddlewareRule);
        $registry->register(new StatusEndpointAuthRule);
        $registry->register(new ConnectWebhookSecretRule);

        $registry->registerProd(new WebhookProcessedLagRule);
        $registry->registerProd(new OldestNonTerminalPaymentRule);
        $registry->registerProd(new ExpiringHoldsRule);
        $registry->registerProd(new DueBalanceBacklogRule);

        return $registry;
    }
}
