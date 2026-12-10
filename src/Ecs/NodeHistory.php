<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

use Carbon\CarbonImmutable;
use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\Aws\AwsRead;
use LaravelAwsOps\Support\AwsValue;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * An app's ECS services over time, from one CloudWatch GetMetricData read:
 * running tasks (ECS/ContainerInsights RunningTaskCount, Maximum; needs
 * Container Insights on the cluster) and CPU (AWS/ECS CPUUtilization,
 * Average), per service, dimensions ClusterName and ServiceName. An app
 * without a cluster reads nothing.
 */
final class NodeHistory
{
    public function __construct(private readonly AwsAppClients $aws) {}

    /**
     * @return ReadOutcome data: NodeHistorySeries
     */
    public function read(NodeRange $range): ReadOutcome
    {
        $cluster = $this->aws->app->cluster;

        if ($cluster === null) {
            return ReadOutcome::unavailable(EcsInventory::NoCluster);
        }

        return AwsRead::attempt('cloudwatch', function () use ($cluster, $range): NodeHistorySeries {
            $services = EcsInventory::configured($this->aws->app);
            $period = $range->periodSeconds();

            $end = CarbonImmutable::now('UTC');
            $start = CarbonImmutable::createFromTimestamp(intdiv($end->getTimestamp() - $range->seconds(), $period) * $period, 'UTC');

            $queries = [];
            $index = 0;

            foreach ($services as $service) {
                $dimensions = [
                    ['Name' => 'ClusterName', 'Value' => $cluster],
                    ['Name' => 'ServiceName', 'Value' => $service['service']],
                ];
                $queries[] = self::query("t{$index}", 'ECS/ContainerInsights', 'RunningTaskCount', $dimensions, 'Maximum', $period);
                $queries[] = self::query("c{$index}", 'AWS/ECS', 'CPUUtilization', $dimensions, 'Average', $period);
                $index++;
            }

            $points = $this->points($start, $end, $queries);

            $buckets = [];

            for ($at = $start->getTimestamp(); $at < $end->getTimestamp(); $at += $period) {
                $buckets[$at] = CarbonImmutable::createFromTimestamp($at, 'UTC');
            }

            $labels = [];
            $tasks = [];
            $cpu = [];
            $index = 0;

            foreach ($services as $key => $service) {
                $labels[$key] = $service['label'];
                $tasks[$key] = self::onBuckets($points["t{$index}"] ?? [], array_keys($buckets), $period);
                $cpu[$key] = self::onBuckets($points["c{$index}"] ?? [], array_keys($buckets), $period);
                $index++;
            }

            return new NodeHistorySeries($range, array_values($buckets), $labels, $tasks, $cpu);
        });
    }

    /**
     * @param  list<array<string, mixed>>  $queries
     * @return array<string, array<int, float>> query id => timestamp => value
     */
    private function points(CarbonImmutable $start, CarbonImmutable $end, array $queries): array
    {
        $points = [];
        $nextToken = null;

        do {
            $result = $this->aws->cloudWatch()->getMetricData(array_filter([
                'StartTime' => $start,
                'EndTime' => $end,
                'ScanBy' => 'TimestampAscending',
                'MetricDataQueries' => $queries,
                'NextToken' => $nextToken,
            ], fn (mixed $value): bool => $value !== null));

            foreach ($result['MetricDataResults'] ?? [] as $metric) {
                foreach ($metric['Timestamps'] ?? [] as $position => $timestamp) {
                    $at = AwsValue::time($timestamp);

                    if ($at !== null && isset($metric['Values'][$position])) {
                        $points[(string) $metric['Id']][$at->getTimestamp()] = (float) $metric['Values'][$position];
                    }
                }
            }

            $nextToken = $result['NextToken'] ?? null;
        } while (is_string($nextToken) && $nextToken !== '');

        return $points;
    }

    /**
     * @param  array<int, float>  $points  timestamp => value
     * @param  list<int>  $buckets  bucket starts
     * @return list<?float>
     */
    private static function onBuckets(array $points, array $buckets, int $period): array
    {
        $byBucket = [];

        foreach ($points as $at => $value) {
            $byBucket[intdiv($at, $period) * $period] = $value;
        }

        return array_map(fn (int $bucket): ?float => $byBucket[$bucket] ?? null, $buckets);
    }

    /**
     * @param  list<array{Name: string, Value: string}>  $dimensions
     * @return array<string, mixed>
     */
    private static function query(string $id, string $namespace, string $metricName, array $dimensions, string $stat, int $period): array
    {
        return [
            'Id' => $id,
            'ReturnData' => true,
            'MetricStat' => [
                'Metric' => ['Namespace' => $namespace, 'MetricName' => $metricName, 'Dimensions' => $dimensions],
                'Period' => $period,
                'Stat' => $stat,
            ],
        ];
    }
}
