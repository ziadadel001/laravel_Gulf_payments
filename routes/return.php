<?php

declare(strict_types=1);

use Gulf\Payments\Webhooks\WebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Payments return-URL ingress (WAVE 4) — opt-in, default OFF
|--------------------------------------------------------------------------
|
| Hosted-page-first gateways (Tap / PayTabs / Moyasar, PayPal approve-return)
| confirm a payment via a browser GET back to the app, for which there is no
| webhook. This route ingests that return through the SAME §5.4 pipeline as a
| webhook (verify → dedupe → advance → apply), reusing WebhookController.
|
| The integrator loads this file from the service provider ONLY when
| config('payments.webhooks.return_url_enabled') is true (mirroring how
| routes/webhooks.php loads only when webhooks.enabled), so the route simply
| does not exist otherwise. It shares the webhook prefix + middleware.
|
| GET {prefix}/{gateway}/return — e.g. GET payments/webhook/tap/return.
|
| A {gateway} whose driver does NOT implement SupportsReturnConfirmation returns
| 404 (handled in WebhookController::return()).
|
*/

$prefix = (string) config('payments.webhooks.prefix', 'payments/webhook');

/** @var array<int, string>|string $middleware */
$middleware = config('payments.webhooks.middleware', ['api']);

Route::get($prefix.'/{gateway}/return', [WebhookController::class, 'return'])
    ->middleware($middleware)
    ->name('payments.webhook.return');
