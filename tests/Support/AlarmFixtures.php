<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Closure;

/**
 * CloudWatch DescribeAlarms and DescribeAlarmHistory replies.
 */
final class AlarmFixtures
{
    /**
     * @return array<string, mixed>
     */
    public static function metricAlarm(string $name, string $state, string $reason = 'Threshold Crossed: 1 datapoint [91.2] was greater than the threshold (80.0).'): array
    {
        return [
            'AlarmName' => $name,
            'AlarmDescription' => "Description of {$name}",
            'StateValue' => $state,
            'StateReason' => $reason,
            'StateUpdatedTimestamp' => '2026-11-26T11:40:00Z',
            'Namespace' => 'AWS/ElastiCache',
            'MetricName' => 'DatabaseMemoryUsagePercentage',
            'Statistic' => 'Average',
            'ComparisonOperator' => 'GreaterThanThreshold',
            'Threshold' => 80.0,
        ];
    }

    /**
     * A DescribeAlarms reply with the given name => state, checking the prefix.
     *
     * @param  array<string, string>  $states
     */
    public static function describeAlarms(array $states, string $prefix = 'rhoaws-ops-'): Closure
    {
        return AwsFixtures::expect(
            'DescribeAlarms',
            ['MetricAlarms' => array_map(fn (string $name, string $state): array => self::metricAlarm($name, $state), array_keys($states), array_values($states)), 'CompositeAlarms' => []],
            fn (array $args) => expect($args['AlarmNamePrefix'])->toBe($prefix),
        );
    }

    /**
     * One DescribeAlarmHistory StateUpdate item.
     *
     * @return array<string, mixed>
     */
    public static function historyItem(string $name, string $at, ?string $from, ?string $to, string $summary = 'Alarm updated'): array
    {
        $item = ['AlarmName' => $name, 'Timestamp' => $at, 'HistoryItemType' => 'StateUpdate', 'HistorySummary' => $summary];

        if ($from !== null || $to !== null) {
            $item['HistoryData'] = (string) json_encode(['oldState' => ['stateValue' => $from], 'newState' => ['stateValue' => $to]]);
        }

        return $item;
    }
}
