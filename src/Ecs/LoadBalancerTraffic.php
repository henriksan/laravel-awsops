<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

use Carbon\CarbonImmutable;
use LaravelAwsOps\Aws\AwsApp;
use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\Aws\AwsRead;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * The services' ALB traffic over the last $minutes whole minutes, from one
 * CloudWatch GetMetricData read with a single period covering the window:
 * per target group RequestCount (Sum), TargetResponseTime (p95, Average)
 * and HTTPCode_Target_5XX_Count (Sum), and for the ALB as a whole
 * HTTPCode_ELB_5XX_Count (Sum; the ALB's own 5xx have no target group).
 * The target group metrics need both dimensions, LoadBalancer and
 * TargetGroup, so the app's ALB is configured
 * (ops.aws.apps.<id>.node_health.load_balancer).
 */
final class LoadBalancerTraffic
{
    public function __construct(private readonly AwsAppClients $aws) {}

    public static function loadBalancer(AwsApp $app): ?string
    {
        return $app->loadBalancer;
    }

    /**
     * @param  array<string, string>  $targetGroups  service key => target group ARN suffix
     * @return ReadOutcome data: array{services: array<string, ServiceTraffic>, elb5xx: float}
     */
    public function read(array $targetGroups, int $minutes, CarbonImmutable $now): ReadOutcome
    {
        $app = $this->aws->app;
        $loadBalancer = self::loadBalancer($app);

        if ($loadBalancer === null) {
            return ReadOutcome::unavailable("No ALB configured: set ops.aws.apps.{$app->id}.node_health.load_balancer to the ALB's ARN suffix (app/<name>/<id>) to see requests, latency and 5xx per service.");
        }

        return AwsRead::attempt('cloudwatch', function () use ($targetGroups, $minutes, $now, $loadBalancer): array {
            $end = CarbonImmutable::createFromTimestamp(intdiv($now->getTimestamp(), 60) * 60, 'UTC');
            $period = $minutes * 60;
            $queries = [self::query('elb', 'HTTPCode_ELB_5XX_Count', ['LoadBalancer' => $loadBalancer], 'Sum', $period)];
            $ids = [];
            $index = 0;

            foreach ($targetGroups as $key => $targetGroup) {
                $dimensions = ['LoadBalancer' => $loadBalancer, 'TargetGroup' => $targetGroup];
                $queries[] = self::query("r{$index}", 'RequestCount', $dimensions, 'Sum', $period);
                $queries[] = self::query("p{$index}", 'TargetResponseTime', $dimensions, 'p95', $period);
                $queries[] = self::query("a{$index}", 'TargetResponseTime', $dimensions, 'Average', $period);
                $queries[] = self::query("e{$index}", 'HTTPCode_Target_5XX_Count', $dimensions, 'Sum', $period);
                $ids[$key] = $index++;
            }

            $result = $this->aws->cloudWatch()->getMetricData([
                'StartTime' => $end->subMinutes($minutes),
                'EndTime' => $end,
                'MetricDataQueries' => $queries,
            ]);

            $values = [];

            foreach ($result['MetricDataResults'] ?? [] as $metric) {
                if (isset($metric['Values'][0])) {
                    $values[(string) $metric['Id']] = (float) $metric['Values'][0];
                }
            }

            $services = [];

            foreach ($ids as $key => $index) {
                $services[$key] = new ServiceTraffic(
                    requests: $values["r{$index}"] ?? 0.0,
                    p95Seconds: $values["p{$index}"] ?? null,
                    averageSeconds: $values["a{$index}"] ?? null,
                    target5xx: $values["e{$index}"] ?? 0.0,
                    windowMinutes: $minutes,
                );
            }

            return ['services' => $services, 'elb5xx' => $values['elb'] ?? 0.0];
        });
    }

    /**
     * @param  array<string, string>  $dimensions
     * @return array<string, mixed>
     */
    private static function query(string $id, string $metricName, array $dimensions, string $stat, int $period): array
    {
        return [
            'Id' => $id,
            'ReturnData' => true,
            'MetricStat' => [
                'Metric' => [
                    'Namespace' => 'AWS/ApplicationELB',
                    'MetricName' => $metricName,
                    'Dimensions' => array_map(fn (string $name, string $value): array => ['Name' => $name, 'Value' => $value], array_keys($dimensions), array_values($dimensions)),
                ],
                'Period' => $period,
                'Stat' => $stat,
            ],
        ];
    }
}
