<?php

declare(strict_types=1);

use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Payments webhook ingress
|--------------------------------------------------------------------------
|
| A single package route ingests, verifies, de-duplicates and applies gateway
| callbacks (SPEC §5.4). The integrator loads this file from the service
| provider ONLY when config('payments.webhooks.enabled') is true, so the route
| simply does not exist when webhooks are disabled (poll/reconcile is then the
| confirmation mechanism).
|
| The {gateway} segment selects the driver: POST {prefix}/{gateway}, e.g.
| POST payments/webhook/stripe.
|
| v2.0.0 Wave 3 (Connect): a SECOND route POST {prefix}/{gateway}/connect ingests
| the SEPARATE Stripe Connect webhook stream (verified against its OWN signing
| secret). It registers ONLY when config('payments.gateways.stripe.connect.
| webhook_secret') is non-empty — no dead route exists for a v1/non-connect
| install. (This whole file already loads only when payments.webhooks.enabled.)
|
*/

$prefix = (string) config('payments.webhooks.prefix', 'payments/webhook');

/** @var array<int, string>|string $middleware */
$middleware = config('payments.webhooks.middleware', ['api']);

Route::post($prefix.'/{gateway}', WebhookController::class)
    ->middleware($middleware)
    ->name('payments.webhook');

$connectSecret = config('payments.gateways.stripe.connect.webhook_secret');

if (is_string($connectSecret) && $connectSecret !== '') {
    Route::post($prefix.'/{gateway}/connect', [WebhookController::class, 'connect'])
        ->middleware($middleware)
        ->name('payments.webhook.connect');
}
