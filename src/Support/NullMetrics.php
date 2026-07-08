<?php

declare(strict_types=1);

namespace Gulf\Payments\Support;

use Gulf\Payments\Contracts\Metrics;

/**
 * The no-op default Metrics sink: every call is discarded.
 *
 * This is what the engine falls back to when no metrics driver is configured, so
 * instrumentation is always safe to call without a null check.
 */
final class NullMetrics implements Metrics
{
    /**
     * @param  array<string, string>  $tags
     */
    public function increment(string $name, int $by = 1, array $tags = []): void {}

    /**
     * @param  array<string, string>  $tags
     */
    public function gauge(string $name, float $value, array $tags = []): void {}

    /**
     * @param  array<string, string>  $tags
     */
    public function timing(string $name, float $ms, array $tags = []): void {}
}
