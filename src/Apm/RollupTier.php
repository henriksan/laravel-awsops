<?php

declare(strict_types=1);

namespace LaravelAwsOps\Apm;

/**
 * NightOwl keeps each rollup three times: per minute (nightowl_x_rollups,
 * 90 days), per hour (_hourly_rollups, 366 days) and per day
 * (_daily_rollups, 1,100 days).
 */
enum RollupTier: string
{
    case Minute = 'minute';
    case Hourly = 'hourly';
    case Daily = 'daily';

    /** The tier's table of a rollup type: table('request') = nightowl_request_hourly_rollups. */
    public function table(string $type): string
    {
        return match ($this) {
            self::Minute => "nightowl_{$type}_rollups",
            self::Hourly => "nightowl_{$type}_hourly_rollups",
            self::Daily => "nightowl_{$type}_daily_rollups",
        };
    }
}
