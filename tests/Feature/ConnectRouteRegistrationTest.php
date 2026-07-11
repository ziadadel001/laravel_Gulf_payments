<?php

declare(strict_types=1);

/**
 * v2.0.0 Wave 3 — the /connect route is DUAL-gated: this whole route file loads
 * only when payments.webhooks.enabled, and the connect route inside it registers
 * only when config('payments.gateways.stripe.connect.webhook_secret') is non-empty
 * (no dead route for a v1/non-connect install). These assertions re-require the
 * shipped route file with the secret set / unset — no route is registered in a
 * beforeEach here, so the boot-time load (empty secret in the test env) is the
 * clean baseline.
 */
function connectRouteUris(): array
{
    return collect(app('router')->getRoutes()->getRoutes())
        ->map(fn ($route) => $route->uri())
        ->all();
}

it('registers POST {prefix}/{gateway}/connect when the connect webhook secret is set', function (): void {
    config()->set('payments.gateways.stripe.connect.webhook_secret', 'whsec_connect_present');

    require dirname(__DIR__, 2).'/routes/webhooks.php';

    expect(connectRouteUris())->toContain('payments/webhook/{gateway}/connect');
});

it('does NOT register the /connect route when the connect webhook secret is empty (no dead route)', function (): void {
    config()->set('payments.gateways.stripe.connect.webhook_secret', null);

    require dirname(__DIR__, 2).'/routes/webhooks.php';

    expect(connectRouteUris())->not->toContain('payments/webhook/{gateway}/connect');
});

it('does NOT register the /connect route for an empty-string secret', function (): void {
    config()->set('payments.gateways.stripe.connect.webhook_secret', '');

    require dirname(__DIR__, 2).'/routes/webhooks.php';

    expect(connectRouteUris())->not->toContain('payments/webhook/{gateway}/connect');
});
