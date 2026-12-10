<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

/**
 * A service's requests through the ALB over the Node health window
 * (AWS/ApplicationELB, its target group): request count, target response
 * time p95 and average (seconds), and 5xx answers from its tasks. The ALB
 * publishes the counts only when non-zero, so a missing count is 0.
 */
final readonly class ServiceTraffic
{
    public function __construct(
        public float $requests,
        public ?float $p95Seconds,
        public ?float $averageSeconds,
        public float $target5xx,
        public int $windowMinutes,
    ) {}

    public function requestsPerMinute(): float
    {
        return $this->windowMinutes > 0 ? $this->requests / $this->windowMinutes : 0.0;
    }
}
