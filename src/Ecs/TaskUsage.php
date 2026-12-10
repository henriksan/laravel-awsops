<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

use Carbon\CarbonImmutable;

/**
 * One task's CPU and memory over the Node health window, a point a minute
 * from its Container Insights task events: CPU % = CpuUtilized / CpuReserved
 * × 100 (CPU units, 1024 a vCPU), memory % = MemoryUtilized /
 * MemoryReserved × 100 (MiB). "Now" is the newest minute Container Insights
 * has written (usually one or two minutes back).
 */
final readonly class TaskUsage
{
    /**
     * @param  array<int, array{cpu: ?float, memory: ?float}>  $minutes  minute start (Unix time) => percentages, oldest first
     */
    public function __construct(
        public string $taskId,
        public array $minutes,
    ) {}

    /**
     * $used / $reserved × 100; null without both or with nothing reserved.
     */
    public static function percent(?float $used, ?float $reserved): ?float
    {
        if ($used === null || $reserved === null || $reserved <= 0) {
            return null;
        }

        return $used / $reserved * 100;
    }

    public function latestAt(): ?CarbonImmutable
    {
        $minute = array_key_last($this->minutes);

        return $minute === null ? null : CarbonImmutable::createFromTimestamp($minute, 'UTC');
    }

    public function cpuNow(): ?float
    {
        return $this->latest('cpu');
    }

    public function memoryNow(): ?float
    {
        return $this->latest('memory');
    }

    public function cpuAverage(): ?float
    {
        $values = $this->values('cpu');

        return $values === [] ? null : array_sum($values) / count($values);
    }

    public function cpuMax(): ?float
    {
        $values = $this->values('cpu');

        return $values === [] ? null : max($values);
    }

    public function memoryMax(): ?float
    {
        $values = $this->values('memory');

        return $values === [] ? null : max($values);
    }

    /**
     * CPU % a minute, oldest first, for the sparkline.
     *
     * @return list<?float>
     */
    public function cpuSeries(): array
    {
        return array_values(array_map(fn (array $minute): ?float => $minute['cpu'] === null ? null : round($minute['cpu'], 1), $this->minutes));
    }

    /**
     * @return list<string> "H:i" of each minute, oldest first
     */
    public function minuteLabels(): array
    {
        return array_map(fn (int $minute): string => CarbonImmutable::createFromTimestamp($minute, 'UTC')->format('H:i'), array_keys($this->minutes));
    }

    /**
     * @param  'cpu'|'memory'  $metric
     */
    private function latest(string $metric): ?float
    {
        $minute = array_key_last($this->minutes);

        return $minute === null ? null : $this->minutes[$minute][$metric];
    }

    /**
     * @param  'cpu'|'memory'  $metric
     * @return list<float>
     */
    private function values(string $metric): array
    {
        return array_values(array_filter(array_map(fn (array $minute): ?float => $minute[$metric], $this->minutes), fn (?float $value): bool => $value !== null));
    }
}
