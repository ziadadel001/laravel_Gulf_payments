<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics\Rules;

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorResult;
use Gulf\Payments\Diagnostics\DoctorRule;

/**
 * DEV: config('payments.webhooks.middleware') no longer matches the shipped
 * default (['api']) — a heads-up, not an error. The webhook route MUST stay
 * reachable by an unauthenticated gateway server and must not consume/alter
 * the raw request body before parseWebhook() reads it (a customized group
 * that adds CSRF, session, or body-parsing middleware is a common way to
 * silently break signature verification). This never inspects route
 * registration itself (WebhookRouteRegisteredRule already covers that); it
 * only flags that the middleware list diverges from the tested default so a
 * team double-checks their custom group is compatible.
 */
final class CustomizedWebhookMiddlewareRule implements DoctorRule
{
    /** @var list<string> */
    private const SHIPPED_DEFAULT = ['api'];

    public function key(): string
    {
        return 'customized_webhook_middleware';
    }

    public function run(DoctorContext $context): DoctorResult
    {
        /** @var array<int, string>|string $configured */
        $configured = $context->config->get('payments.webhooks.middleware', self::SHIPPED_DEFAULT);
        $configured = (array) $configured;

        if ($configured === self::SHIPPED_DEFAULT) {
            return DoctorResult::ok($this->key(), "Webhook middleware is the shipped default ('api').");
        }

        return DoctorResult::warning(
            $this->key(),
            "config('payments.webhooks.middleware') is customized (".implode(', ', $configured).'). '.
            'Ensure it stays reachable without app auth and does not consume/alter the raw request body before '.
            'parseWebhook() reads it (CSRF/session/body-parsing middleware are common causes of broken signature '.
            'verification).',
            ['middleware' => $configured],
        );
    }
}
