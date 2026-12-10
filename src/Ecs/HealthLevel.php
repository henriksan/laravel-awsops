<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

/**
 * How loaded a task is, from a CPU or memory percentage: ≥ 90 % critical
 * (red), ≥ 75 % warning (amber), otherwise ok; unknown without a figure.
 */
enum HealthLevel: string
{
    case Ok = 'ok';
    case Warning = 'warning';
    case Critical = 'critical';
    case Unknown = 'unknown';

    public const float WarningPercent = 75.0;

    public const float CriticalPercent = 90.0;

    public static function fromPercent(?float $percent): self
    {
        return match (true) {
            $percent === null => self::Unknown,
            $percent >= self::CriticalPercent => self::Critical,
            $percent >= self::WarningPercent => self::Warning,
            default => self::Ok,
        };
    }

    /**
     * The worst of the levels; unknown only when every one is.
     */
    public static function worst(self ...$levels): self
    {
        foreach ([self::Critical, self::Warning, self::Ok] as $level) {
            if (in_array($level, $levels, true)) {
                return $level;
            }
        }

        return self::Unknown;
    }

    /** The Filament colour of its badge. */
    public function color(): string
    {
        return match ($this) {
            self::Ok => 'success',
            self::Warning => 'warning',
            self::Critical => 'danger',
            self::Unknown => 'gray',
        };
    }
}
