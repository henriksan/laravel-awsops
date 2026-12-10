<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

use Carbon\CarbonImmutable;

/**
 * One service on the Node health list: its running tasks with their usage,
 * its ALB traffic (null without a target group or when CloudWatch could
 * not be read) and its autoscaling bounds (null without a scalable target).
 */
final readonly class ServiceHealth
{
    /**
     * @param  list<TaskHealth>  $tasks
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $name,
        public int $desired,
        public int $running,
        public ?int $min,
        public ?int $max,
        public ?CarbonImmutable $lastAtMaxCapacity,
        public ?ServiceTraffic $traffic,
        public array $tasks,
    ) {}

    /**
     * Autoscaling cannot add a task: the desired count is at its max.
     */
    public function atMaxCapacity(): bool
    {
        return $this->max !== null && $this->max > 0 && $this->desired >= $this->max;
    }

    /** The worst task of the service. */
    public function level(): HealthLevel
    {
        return HealthLevel::worst(...array_map(fn (TaskHealth $task): HealthLevel => $task->level(), $this->tasks));
    }
}
