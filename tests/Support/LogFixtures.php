<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Carbon\CarbonImmutable;
use Closure;

/**
 * Logs Insights results and live-tail events for the Logs tests. The values
 * are those of the platform module's tests, so the ported assertions stay
 * unchanged.
 */
final class LogFixtures
{
    public const string LiveNow = '2026-11-26 12:00:00';

    public const string RhoStream = 'rho/rho/a3f9c1d2e4b5a6978877665544332211';

    public const string WebStream = 'platform/platform/b1b2b3b4b5b6b7b8b9b0b1b2b3b4b5b6';

    public const string OpsStream = 'ops/platform/c1c2c3c4c5c6c7c8c9c0c1c2c3c4c5c6';

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $lines  [timestamp, stream, message]
     * @return array<string, mixed>
     */
    public static function insightsResults(array $lines, string $status = 'Complete'): array
    {
        return [
            'status' => $status,
            'statistics' => ['recordsScanned' => 1234.0],
            'results' => array_map(fn (array $line): array => [
                ['field' => '@timestamp', 'value' => $line[0]],
                ['field' => '@logStream', 'value' => $line[1]],
                ['field' => '@message', 'value' => $line[2]],
                ['field' => '@ptr', 'value' => 'CmAKJwoj...'],
            ], $lines),
        ];
    }

    /**
     * An event $secondsAgo before LiveNow (fractions give milliseconds).
     *
     * @return array{eventId: string, timestamp: int, logStreamName: string, message: string}
     */
    public static function liveEvent(string $id, float $secondsAgo, string $stream, string $message): array
    {
        return [
            'eventId' => $id,
            'timestamp' => CarbonImmutable::parse(self::LiveNow)->getTimestampMs() - (int) round($secondsAgo * 1000),
            'logStreamName' => $stream,
            'message' => $message,
        ];
    }

    /**
     * Answers FilterLogEvents per group and stream prefix.
     *
     * @param  array<string, list<array<string, mixed>>>  $events  "group|prefix" => events
     * @return Closure(array<string, mixed>): array<string, mixed>
     */
    public static function filterReplies(array $events): Closure
    {
        return fn (array $args): array => ['events' => array_values(array_filter(
            $events[$args['logGroupName'].'|'.($args['logStreamNamePrefix'] ?? '')] ?? [],
            fn (array $event): bool => $event['timestamp'] >= $args['startTime'],
        ))];
    }
}
