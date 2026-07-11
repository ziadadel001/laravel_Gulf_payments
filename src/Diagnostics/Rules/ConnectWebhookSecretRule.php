<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics\Rules;

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorResult;
use Gulf\Payments\Diagnostics\DoctorRule;
use Gulf\Payments\Support\SchemaFeatures;

/**
 * WAVE 3: when the 'connected_accounts' schema module is enabled, the SEPARATE
 * Connect webhook signing secret must be set — an empty
 * payments.gateways.stripe.connect.webhook_secret means the /connect route never
 * registers (it is gated on a non-empty secret), so Stripe Connect account.*
 * events are silently un-ingested and the local mirror drifts.
 *
 * A WARNING (not an error): an install may enable the module and backfill/create
 * accounts via the API before wiring the webhook, so this is a "you probably want
 * this" nudge rather than a hard misconfiguration.
 *
 * Network-free and defensive: if SchemaFeatures cannot be resolved / probed the
 * rule reports Ok (nothing to check) rather than throwing.
 */
final class ConnectWebhookSecretRule implements DoctorRule
{
    public function key(): string
    {
        return 'connect_webhook_secret';
    }

    public function run(DoctorContext $context): DoctorResult
    {
        try {
            $schema = $context->container->make(SchemaFeatures::class);
            $enabled = $schema->enabled('connected_accounts');
        } catch (\Throwable) {
            return DoctorResult::ok(
                $this->key(),
                'The connected_accounts module could not be probed; no Connect webhook secret required.',
            );
        }

        if (! $enabled) {
            return DoctorResult::ok(
                $this->key(),
                'The connected_accounts module is not enabled; no Connect webhook secret is required.',
            );
        }

        $secret = $context->config->get('payments.gateways.stripe.connect.webhook_secret');

        if (! is_string($secret) || $secret === '') {
            return DoctorResult::warning(
                $this->key(),
                'The connected_accounts module is enabled but payments.gateways.stripe.connect.webhook_secret is '.
                'empty; the /connect webhook route will not register and Stripe Connect account.* events cannot be '.
                'ingested.',
            );
        }

        return DoctorResult::ok($this->key(), 'The Connect webhook signing secret is set.');
    }
}
