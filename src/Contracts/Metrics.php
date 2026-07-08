<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts;

/**
 * The metrics sink the engine emits operational counters/gauges/timings to.
 *
 * The package ships a no-op default (Support\NullMetrics); an app binds a real
 * driver (StatsD/Prometheus/etc.) to config('payments.metrics.driver'). All
 * methods MUST be cheap and side-effect-tolerant — the engine calls them on hot
 * paths and never depends on their return value. Tags are a flat string map.
 */
interface Metrics
{
    /**
     * @param  array<string, string>  $tags
     */
    public function increment(string $name, int $by = 1, array $tags = []): void;

    /**
     * @param  array<string, string>  $tags
     */
    public function gauge(string $name, float $value, array $tags = []): void;

    /**
     * @param  array<string, string>  $tags
     */
    public function timing(string $name, float $ms, array $tags = []): void;
}
