<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

use Carbon\CarbonImmutable;

/**
 * A running task on the Node health list: what ECS says of it and its
 * Container Insights usage (null when Container Insights has no record of
 * it in the window yet).
 */
final readonly class TaskHealth
{
    public function __construct(
        public TaskStatus $task,
        public ?TaskUsage $usage,
    ) {}

    /** The first 8 characters of the task id, as the ECS console shortens it. */
    public function shortId(): string
    {
        return substr($this->task->id, 0, 8);
    }

    /**
     * The worse of CPU and memory now.
     */
    public function level(): HealthLevel
    {
        return HealthLevel::worst(
            HealthLevel::fromPercent($this->usage?->cpuNow()),
            HealthLevel::fromPercent($this->usage?->memoryNow()),
        );
    }

    /**
     * Time since ECS started the task: "3 d 4 h", "2 h 5 m", "12 m".
     */
    public function uptime(CarbonImmutable $now): ?string
    {
        if ($this->task->startedAt === null) {
            return null;
        }

        $minutes = max(0, intdiv($now->getTimestamp() - $this->task->startedAt->getTimestamp(), 60));
        $days = intdiv($minutes, 1440);
        $hours = intdiv($minutes % 1440, 60);

        return match (true) {
            $days > 0 => "{$days} d {$hours} h",
            $hours > 0 => "{$hours} h ".($minutes % 60).' m',
            default => "{$minutes} m",
        };
    }
}
