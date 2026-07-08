<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics\Rules;

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorResult;
use Gulf\Payments\Diagnostics\DoctorRule;
use Illuminate\Routing\Router;

/**
 * The single package webhook route (POST {prefix}/{gateway}, name
 * 'payments.webhook') must be registered whenever webhooks are enabled, or
 * every callback 404s silently. Skipped (Ok) when webhooks are disabled.
 */
final class WebhookRouteRegisteredRule implements DoctorRule
{
    public function key(): string
    {
        return 'webhook_route';
    }

    public function run(DoctorContext $context): DoctorResult
    {
        if (! (bool) $context->config->get('payments.webhooks.enabled', true)) {
            return DoctorResult::ok($this->key(), 'Webhooks are disabled; skipping route check.');
        }

        try {
            /** @var Router $router */
            $router = $context->container->make('router');
        } catch (\Throwable) {
            return DoctorResult::error($this->key(), 'Could not resolve the router to inspect registered routes.');
        }

        $routes = $router->getRoutes();

        if ($routes->hasNamedRoute('payments.webhook')) {
            return DoctorResult::ok($this->key(), 'The webhook ingress route is registered.');
        }

        // Fall back to a raw URI/method scan in case the route lost its name.
        $prefix = trim((string) $context->config->get('payments.webhooks.prefix', 'payments/webhook'), '/');

        foreach ($routes->getRoutes() as $route) {
            if (str_starts_with(trim($route->uri(), '/'), $prefix) && in_array('POST', $route->methods(), true)) {
                return DoctorResult::ok($this->key(), 'The webhook ingress route is registered.');
            }
        }

        return DoctorResult::error(
            $this->key(),
            "No POST route matching the configured webhook prefix [{$prefix}] is registered.",
        );
    }
}
