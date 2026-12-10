<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

/**
 * The time ranges of the Nodes page's history charts. Container Insights
 * and the AWS/ECS service metrics are one-minute metrics; each range reads
 * 60–96 points.
 */
enum NodeRange: string
{
    case Hour = '1h';
    case SixHours = '6h';
    case Day = '24h';

    public function label(): string
    {
        return match ($this) {
            self::Hour => 'Last hour',
            self::SixHours => 'Last 6 hours',
            self::Day => 'Last 24 hours',
        };
    }

    public function seconds(): int
    {
        return match ($this) {
            self::Hour => 3_600,
            self::SixHours => 21_600,
            self::Day => 86_400,
        };
    }

    /** The GetMetricData period: one chart point. */
    public function periodSeconds(): int
    {
        return match ($this) {
            self::Hour => 60,
            self::SixHours => 300,
            self::Day => 900,
        };
    }

    /** An unknown value (a hand-edited query string) falls back to the hour. */
    public static function fromInput(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::Hour;
    }
}
