<?php

declare(strict_types=1);

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorStatus;
use Gulf\Payments\Diagnostics\Rules\StatusEndpointAuthRule;

/*
 * WAVE4_BRIEF.md item D / follow-up #4: the status-endpoint IDOR doctor rule.
 */

function statusEndpointContext(bool $enabled, array|string|null $middleware = null): DoctorContext
{
    config()->set('payments.http.status_endpoint.enabled', $enabled);

    if ($middleware !== null) {
        config()->set('payments.http.status_endpoint.middleware', $middleware);
    }

    return new DoctorContext(app('config'), app(), false);
}

it('is ok when the endpoint is disabled (the default)', function (): void {
    $result = (new StatusEndpointAuthRule)->run(statusEndpointContext(false));

    expect($result->status)->toBe(DoctorStatus::Ok)
        ->and($result->key)->toBe('status_endpoint_auth');
});

it('warns when the endpoint is enabled with only the bare [web, auth] middleware', function (): void {
    $result = (new StatusEndpointAuthRule)->run(statusEndpointContext(true, ['web', 'auth']));

    expect($result->status)->toBe(DoctorStatus::Warning)
        ->and($result->message)->toContain('any authenticated user can read')
        ->and($result->details['middleware'])->toBe(['web', 'auth']);
});

it('warns regardless of the bare middleware order', function (): void {
    $result = (new StatusEndpointAuthRule)->run(statusEndpointContext(true, ['auth', 'web']));

    expect($result->status)->toBe(DoctorStatus::Warning);
});

it('is ok when an additional ownership-gate middleware is present', function (): void {
    $result = (new StatusEndpointAuthRule)->run(statusEndpointContext(true, ['web', 'auth', 'can:view,payment']));

    expect($result->status)->toBe(DoctorStatus::Ok)
        ->and($result->message)->toContain('presumably present');
});
