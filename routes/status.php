<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Http\Controllers\PaymentStatusController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Payments status endpoint (WAVE3_BRIEF item C) — AUTH-GATED, default-OFF
|--------------------------------------------------------------------------
|
| Mirrors routes/webhooks.php's shape: the integrator loads this file ONLY
| when config('payments.http.status_endpoint.enabled') is true. Unlike the
| webhook route, core additionally REFUSES to register this route unless the
| configured middleware list names an auth guard — the package must never
| ship a money-data endpoint reachable without app auth, even if an
| integrator forgets to add one to the config. This is a hard fail (not a
| silent skip) so a misconfiguration is caught at boot, not in production.
|
| GET {prefix}/{uuid} — e.g. GET payments/status/018f2e4b-....
|
*/

/** @var array<string, mixed> $config */
$config = (array) config('payments.http.status_endpoint', []);

/** @var array<int, string>|string $middleware */
$middleware = (array) ($config['middleware'] ?? []);

$hasAuthGuard = collect($middleware)->contains(static function ($entry): bool {
    if (! is_string($entry)) {
        return false;
    }

    return $entry === 'auth'
        || str_starts_with($entry, 'auth:')
        || str_starts_with($entry, 'auth.')
        || str_contains($entry, 'Authenticate');
});

if (! $hasAuthGuard) {
    throw new GatewayConfigurationException(
        "config('payments.http.status_endpoint.middleware') must include an app auth guard (e.g. 'auth' or ".
        "'auth:sanctum') before the status endpoint can be enabled — core never ships an unauthenticated ".
        'money-data route.'
    );
}

$prefix = (string) ($config['prefix'] ?? 'payments/status');

Route::get($prefix.'/{uuid}', PaymentStatusController::class)
    ->middleware($middleware)
    ->name('payments.status');
