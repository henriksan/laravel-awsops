<?php

declare(strict_types=1);

namespace LaravelAwsOps\Metrics;

use Carbon\CarbonImmutable;
use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\Aws\AwsRead;
use LaravelAwsOps\Support\AwsValue;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * One GetMetricData call, on one app's clients, for a set of metrics: the
 * latest datapoint and the highest over the window, per metric.
 */
final class CloudWatchMetrics
{
    public const int WindowMinutes = 60;

    public const int PeriodSeconds = 300;

    public function __construct(private readonly AwsAppClients $aws) {}

    /**
     * @param  list<MetricSpec>  $specs
     * @return ReadOutcome data: list<MetricReading>
     */
    public function read(array $specs): ReadOutcome
    {
        if ($specs === []) {
            return ReadOutcome::ok([]);
        }

        return AwsRead::attempt('cloudwatch', function () use ($specs): array {
            $end = CarbonImmutable::now();

            $result = $this->aws->cloudWatch()->getMetricData([
                'StartTime' => $end->subMinutes(self::WindowMinutes),
                'EndTime' => $end,
                'ScanBy' => 'TimestampDescending',
                'MetricDataQueries' => array_map(fn (MetricSpec $spec): array => [
                    'Id' => $spec->id,
                    'Label' => $spec->label,
                    'ReturnData' => true,
                    'MetricStat' => [
                        'Metric' => [
                            'Namespace' => $spec->namespace,
                            'MetricName' => $spec->metricName,
                            'Dimensions' => array_map(
                                fn (string $name, string $value): array => ['Name' => $name, 'Value' => $value],
                                array_keys($spec->dimensions),
                                array_values($spec->dimensions),
                            ),
                        ],
                        'Period' => self::PeriodSeconds,
                        'Stat' => $spec->stat,
                    ],
                ], $specs),
            ]);

            $series = [];

            foreach ($result['MetricDataResults'] ?? [] as $metric) {
                $series[$metric['Id']] = $metric;
            }

            return array_map(function (MetricSpec $spec) use ($series): MetricReading {
                $values = array_map('floatval', $series[$spec->id]['Values'] ?? []);

                return new MetricReading(
                    spec: $spec,
                    latest: $values[0] ?? null,
                    max: $values === [] ? null : max($values),
                    at: AwsValue::time($series[$spec->id]['Timestamps'][0] ?? null),
                );
            }, $specs);
        });
    }
}
