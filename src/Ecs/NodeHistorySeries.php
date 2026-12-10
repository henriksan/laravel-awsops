<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

use Carbon\CarbonImmutable;

/**
 * Task count and CPU of each Nodes service over a range, on one time axis.
 * A bucket without a datapoint is null (a gap in the chart).
 */
final readonly class NodeHistorySeries
{
    /**
     * @param  list<CarbonImmutable>  $buckets  the start of each point, oldest first (UTC)
     * @param  array<string, string>  $labels  service key => label
     * @param  array<string, list<?float>>  $tasks  service key => running tasks (highest in the bucket)
     * @param  array<string, list<?float>>  $cpu  service key => CPU % of the service (average)
     */
    public function __construct(
        public NodeRange $range,
        public array $buckets,
        public array $labels,
        public array $tasks,
        public array $cpu,
    ) {}

    /** False when no service has a task count: Container Insights is off for the cluster (or it has no data yet). */
    public function hasTaskCounts(): bool
    {
        return self::hasData($this->tasks);
    }

    public function hasCpu(): bool
    {
        return self::hasData($this->cpu);
    }

    /**
     * @param  array<string, list<?float>>  $series
     */
    private static function hasData(array $series): bool
    {
        foreach ($series as $values) {
            foreach ($values as $value) {
                if ($value !== null) {
                    return true;
                }
            }
        }

        return false;
    }
}
