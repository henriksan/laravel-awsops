<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

use Illuminate\Console\Scheduling\Schedule;

/**
 * What the NightOwl agent process ran on its own, on the host's scheduler:
 * maintenance every minute and retention once a day, each on one server.
 */
final class TelemetrySchedule
{
    public const string MaintainName = 'ops-telemetry-maintain';

    public static function register(Schedule $schedule, TelemetryConfig $config): void
    {
        $schedule->command('ops:telemetry:maintain')
            ->everyMinute()
            ->onOneServer()
            ->withoutOverlapping()
            ->name(self::MaintainName);

        $schedule->command('nightowl:prune')
            ->dailyAt($config->pruneAt)
            ->onOneServer()
            ->withoutOverlapping();
    }
}
