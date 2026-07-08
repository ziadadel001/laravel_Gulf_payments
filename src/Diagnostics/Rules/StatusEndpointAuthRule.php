<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics\Rules;

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorResult;
use Gulf\Payments\Diagnostics\DoctorRule;

/**
 * DEV: Wave 4 follow-up #4 (WAVE3_AUDIT.txt minor finding — status endpoint
 * IDOR). The AUTH-GATED status endpoint (config('payments.http.status_endpoint'))
 * is disabled by default and, when enabled, requires an app-named auth
 * middleware (the FABLE_ROADMAP.md merge rule) — but auth alone is NOT
 * ownership: any authenticated user can read ANY OTHER user's payment status
 * (and, for a RequiresAction row, a live client_secret) by uuid unless the
 * middleware list also names an ownership/authorization gate (e.g.
 * 'can:view,payment', a scoped route-model-binding middleware, ...).
 *
 * This rule WARNS (never errors — a single-tenant/internal/admin-only app may
 * have no multi-user IDOR surface at all) whenever the endpoint is enabled
 * with EXACTLY the shipped bare default middleware (['web','auth']) and
 * nothing else — the signature of a team that flipped the flag on without
 * adding a gate. Any additional middleware entry is treated as evidence an
 * ownership check is presumably present, so this stays a heuristic, not proof.
 *
 * See docs/status-endpoint.md for the recommended 'can:view,payment'
 * Gate/Policy pattern and README's status-endpoint section.
 */
final class StatusEndpointAuthRule implements DoctorRule
{
    /** @var list<string> */
    private const BARE_DEFAULT = ['auth', 'web'];

    public function key(): string
    {
        return 'status_endpoint_auth';
    }

    public function run(DoctorContext $context): DoctorResult
    {
        $enabled = (bool) $context->config->get('payments.http.status_endpoint.enabled', false);

        if (! $enabled) {
            return DoctorResult::ok($this->key(), 'Status endpoint is disabled (default) — nothing to check.');
        }

        /** @var array<int, string>|string $configured */
        $configured = $context->config->get('payments.http.status_endpoint.middleware', ['web', 'auth']);
        $configured = array_values((array) $configured);

        $normalized = $configured;
        sort($normalized);

        if ($normalized === self::BARE_DEFAULT) {
            return DoctorResult::warning(
                $this->key(),
                "The status endpoint is enabled with only ['web','auth'] middleware — any authenticated user can read ".
                'ANY other payment (including a live requires_action client_secret) by uuid. Add an ownership/'.
                "authorization gate to config('payments.http.status_endpoint.middleware'), e.g. a 'can:view,payment' ".
                'Gate/Policy or a scoped route-model-binding middleware, for multi-user apps. See docs/status-endpoint.md.',
                ['middleware' => $configured],
            );
        }

        return DoctorResult::ok(
            $this->key(),
            'Status endpoint middleware includes more than the bare auth default — an ownership gate is presumably present.',
            ['middleware' => $configured],
        );
    }
}
