<?php

declare(strict_types=1);

namespace LaravelAwsOps\Logs;

enum TimeRange: string
{
    case Minutes15 = '15m';
    case Hour1 = '1h';
    case Hours6 = '6h';
    case Hours24 = '24h';

    public function minutes(): int
    {
        return match ($this) {
            self::Minutes15 => 15,
            self::Hour1 => 60,
            self::Hours6 => 360,
            self::Hours24 => 1440,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Minutes15 => 'Last 15 minutes',
            self::Hour1 => 'Last hour',
            self::Hours6 => 'Last 6 hours',
            self::Hours24 => 'Last 24 hours',
        };
    }
}
