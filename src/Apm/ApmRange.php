<?php

declare(strict_types=1);

namespace LaravelAwsOps\Apm;

/**
 * The time ranges the Application pages offer. Each reads the coarsest
 * rollup tier that still gives its chart buckets: minute rows up to a day,
 * hourly up to 30 days.
 */
enum ApmRange: string
{
    case Hour = '1h';
    case SixHours = '6h';
    case Day = '24h';
    case Week = '7d';
    case Fortnight = '14d';
    case Month = '30d';

    public function label(): string
    {
        return match ($this) {
            self::Hour => 'Last hour',
            self::SixHours => 'Last 6 hours',
            self::Day => 'Last 24 hours',
            self::Week => 'Last 7 days',
            self::Fortnight => 'Last 14 days',
            self::Month => 'Last 30 days',
        };
    }

    /** The range switch's button text. */
    public function shortLabel(): string
    {
        return strtoupper($this->value);
    }

    public function seconds(): int
    {
        return match ($this) {
            self::Hour => 3_600,
            self::SixHours => 21_600,
            self::Day => 86_400,
            self::Week => 604_800,
            self::Fortnight => 1_209_600,
            self::Month => 2_592_000,
        };
    }

    public function tier(): RollupTier
    {
        return match ($this) {
            self::Hour, self::SixHours, self::Day => RollupTier::Minute,
            self::Week, self::Fortnight, self::Month => RollupTier::Hourly,
        };
    }

    /** The width of one chart bucket: 60 buckets an hour, otherwise 48–180 per range. */
    public function bucketSeconds(): int
    {
        return match ($this) {
            self::Hour => 60,
            self::SixHours => 300,
            self::Day => 900,
            self::Week => 3_600,
            self::Fortnight => 7_200,
            self::Month => 14_400,
        };
    }

    /** @return array<string, string> value => label */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $range) {
            $options[$range->value] = $range->label();
        }

        return $options;
    }
}
