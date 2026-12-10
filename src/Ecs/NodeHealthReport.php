<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

use Carbon\CarbonImmutable;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * What the Node health section shows, read at $at. The ECS inventory read
 * worked (the report exists); each other source failed on its own and says
 * why in its *Problem (a not-permitted or unavailable ReadOutcome), with
 * the rest still shown.
 */
final readonly class NodeHealthReport
{
    /**
     * @param  list<ServiceHealth>  $services
     */
    public function __construct(
        public CarbonImmutable $at,
        public int $windowMinutes,
        public array $services,
        public ?ReadOutcome $usageProblem,
        public ?ReadOutcome $trafficProblem,
        public ?ReadOutcome $scalingProblem,
        public ?float $loadBalancer5xx,
        public bool $usagePartial = false,
    ) {}

    /** Container Insights was read but had no record of any running task. */
    public function hasNoUsage(): bool
    {
        if ($this->usageProblem !== null) {
            return false;
        }

        foreach ($this->services as $service) {
            foreach ($service->tasks as $task) {
                if ($task->usage !== null) {
                    return false;
                }
            }
        }

        return true;
    }

    public function taskCount(): int
    {
        return array_sum(array_map(fn (ServiceHealth $service): int => count($service->tasks), $this->services));
    }
}
