<?php

declare(strict_types=1);

use Gulf\Payments\Contracts\Metrics;
use Gulf\Payments\Support\NullMetrics;

/**
 * NullMetrics is the no-op default sink the engine falls back to; every method is
 * a safe no-op and it satisfies the Metrics contract.
 */
it('is a no-op that satisfies the Metrics contract', function (): void {
    $metrics = new NullMetrics;

    expect($metrics)->toBeInstanceOf(Metrics::class);

    // None of these do anything, but all must be callable without error.
    $metrics->increment('payments.test');
    $metrics->increment('payments.test', 5, ['reason' => 'x']);
    $metrics->gauge('payments.gauge', 1.5);
    $metrics->gauge('payments.gauge', 2.0, ['k' => 'v']);
    $metrics->timing('payments.timing', 12.3);
    $metrics->timing('payments.timing', 4.5, ['k' => 'v']);

    // Reaching here means every no-op call was safe.
    expect(true)->toBeTrue();
});
