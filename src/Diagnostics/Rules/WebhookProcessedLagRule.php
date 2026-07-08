<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics\Rules;

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorResult;
use Gulf\Payments\Diagnostics\DoctorRule;
use Gulf\Payments\Models\WebhookEvent;

/**
 * PROD, read-only: how long ago the most recently processed webhook event
 * was applied. A large lag while webhooks are enabled suggests ingestion has
 * stalled (misconfigured endpoint, signature failures, queue backlog, ...).
 * Threshold is config('payments.doctor.thresholds.webhook_lag_minutes', 60).
 */
final class WebhookProcessedLagRule implements DoctorRule
{
    public function key(): string
    {
        return 'webhook_processed_lag';
    }

    public function run(DoctorContext $context): DoctorResult
    {
        if (! (bool) $context->config->get('payments.webhooks.enabled', true)) {
            return DoctorResult::ok($this->key(), 'Webhooks are disabled; skipping.');
        }

        $model = new WebhookEvent;

        $connection = $context->config->get('payments.persistence.connection');

        if (is_string($connection) && $connection !== '') {
            $model->setConnection($connection);
        }

        /** @var WebhookEvent|null $latest */
        $latest = $model->newQuery()->latest('processed_at')->first();

        if ($latest === null || $latest->processed_at === null) {
            return DoctorResult::ok($this->key(), 'No webhook events have been processed yet.');
        }

        $lagMinutes = (int) $latest->processed_at->diffInMinutes(now());
        $thresholdMinutes = (int) $context->config->get('payments.doctor.thresholds.webhook_lag_minutes', 60);

        if ($lagMinutes > $thresholdMinutes) {
            return DoctorResult::warning(
                $this->key(),
                "The most recently processed webhook event is {$lagMinutes} minute(s) old (threshold {$thresholdMinutes}).",
                ['lag_minutes' => $lagMinutes],
            );
        }

        return DoctorResult::ok(
            $this->key(),
            "Webhook processing is current ({$lagMinutes} minute(s) since the last event).",
        );
    }
}
