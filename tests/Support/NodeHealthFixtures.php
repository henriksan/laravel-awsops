<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

/**
 * AWS replies and configuration for the node-health reads of the platform
 * fixture app (cluster rhoaws): ECS, Container Insights, the ALB and the
 * autoscaling.
 */
final class NodeHealthFixtures
{
    public const string Alb = 'app/rhoaws/50dc6c495c0c9188';

    public const string RhoTg = 'targetgroup/rhoaws-app/73e2d6bc24d8a067';

    public const string PlatformTg = 'targetgroup/rhoaws-platform/0123456789abcdef';

    public const string Digest = 'sha256:cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    /**
     * Two apps, with platform's node_health set from the arguments.
     *
     * @return array{region: string, apps: array<string, array<string, mixed>>}
     */
    public static function awsConfig(?string $loadBalancer = self::Alb, ?string $logGroup = null): array
    {
        $config = AwsAppsFixture::twoApps();
        $config['apps']['platform']['node_health'] = ['load_balancer' => $loadBalancer, 'log_group' => $logGroup];

        return $config;
    }

    /**
     * A Container Insights stats row (NodeHealth::Query).
     *
     * @return list<array{field: string, value: string}>
     */
    public static function row(string $taskId, string $minute, float $cpuUsed, float $memoryUsed, float $cpuReserved = 1024, float $memoryReserved = 2048): array
    {
        return [
            ['field' => 'TaskId', 'value' => $taskId],
            ['field' => 'minute', 'value' => "2026-11-29 {$minute}:00.000"],
            ['field' => 'cpuUtilized', 'value' => (string) $cpuUsed],
            ['field' => 'cpuReserved', 'value' => (string) $cpuReserved],
            ['field' => 'memoryUtilized', 'value' => (string) $memoryUsed],
            ['field' => 'memoryReserved', 'value' => (string) $memoryReserved],
        ];
    }

    /**
     * aaa111 (RHO): CPU 50, 97.66, 95 %, memory 50 %. aaa222 (RHO): CPU 25 %,
     * memory 78.1 %. ppp111 (platform) has no record. Newest first, as the
     * query sorts.
     *
     * @return list<list<array{field: string, value: string}>>
     */
    public static function rows(): array
    {
        return [
            self::row('aaa111', '11:59', 972.8, 1024),
            self::row('aaa222', '11:59', 256, 1600),
            self::row('aaa111', '11:58', 1000, 1024),
            self::row('aaa111', '11:57', 512, 1024),
            self::row('gone999', '11:20', 10, 10),
        ];
    }

    /**
     * Every AWS read of the node health, by command.
     *
     * @param  array<string, mixed>  $overrides
     * @param  list<list<array{field: string, value: string}>>|null  $rows
     * @return array<string, mixed>
     */
    public static function routes(array $overrides = [], ?array $rows = null): array
    {
        $sized = fn (array $task): array => [...$task, 'cpu' => '1024', 'memory' => '2048'];

        return [
            'DescribeServices' => ['services' => [
                [...AwsFixtures::service('rhoaws', 2, 2, 412), 'loadBalancers' => [['targetGroupArn' => 'arn:aws:elasticloadbalancing:eu-central-1:123456789012:'.self::RhoTg, 'containerName' => 'rho', 'containerPort' => 8080]]],
                [...AwsFixtures::service('rhoaws-platform', 1, 1, 87), 'loadBalancers' => [['targetGroupArn' => 'arn:aws:elasticloadbalancing:eu-central-1:123456789012:'.self::PlatformTg]]],
                AwsFixtures::service('rhoaws-platform-ops', 1, 0, 12),
                AwsFixtures::service('rhoaws-portal', 0, 0, 3),
            ]],
            'ListTasks' => fn (array $args): array => ['taskArns' => match ($args['serviceName']) {
                'rhoaws' => ['arn:aws:ecs:eu-central-1:123456789012:task/rhoaws/aaa111', 'arn:aws:ecs:eu-central-1:123456789012:task/rhoaws/aaa222'],
                'rhoaws-platform' => ['arn:aws:ecs:eu-central-1:123456789012:task/rhoaws/ppp111'],
                default => [],
            }],
            'DescribeTasks' => fn (array $args): array => ['tasks' => array_map(fn (string $arn): array => $sized(match (self::taskId($arn)) {
                'ppp111' => AwsFixtures::task('rhoaws-platform', 'ppp111', 87, 'platform', self::Digest),
                'aaa222' => AwsFixtures::task('rhoaws', 'aaa222', 412, 'rho', self::Digest, 'UNHEALTHY'),
                default => AwsFixtures::task('rhoaws', self::taskId($arn), 412, 'rho', self::Digest),
            }), $args['tasks'])],
            'DescribeScalableTargets' => ['ScalableTargets' => [
                ['ResourceId' => 'service/rhoaws/rhoaws', 'MinCapacity' => 1, 'MaxCapacity' => 2],
                ['ResourceId' => 'service/rhoaws/rhoaws-platform', 'MinCapacity' => 1, 'MaxCapacity' => 4],
            ]],
            'DescribeScalingPolicies' => ['ScalingPolicies' => []],
            'DescribeScalingActivities' => ['ScalingActivities' => [
                ['ResourceId' => 'service/rhoaws/rhoaws', 'StartTime' => '2026-11-29T11:40:00Z', 'StatusCode' => 'Successful', 'NotScaledReasons' => [['Code' => 'AlreadyAtMaxCapacity', 'MaxCapacity' => 2]]],
                ['ResourceId' => 'service/rhoaws/rhoaws-platform', 'StartTime' => '2026-11-29T11:30:00Z', 'StatusCode' => 'Successful'],
                ['ResourceId' => 'service/rhoaws/rhoaws', 'StartTime' => '2026-11-29T03:00:00Z', 'StatusCode' => 'Successful', 'NotScaledReasons' => [['Code' => 'AlreadyAtMaxCapacity']]],
            ]],
            'StartQuery' => ['queryId' => 'q-health'],
            'GetQueryResults' => ['status' => 'Complete', 'statistics' => ['recordsScanned' => 600.0], 'results' => $rows ?? self::rows()],
            'GetMetricData' => ['MetricDataResults' => [
                ['Id' => 'elb', 'Timestamps' => ['2026-11-29T11:00:00Z'], 'Values' => [3]],
                ['Id' => 'r0', 'Timestamps' => ['2026-11-29T11:00:00Z'], 'Values' => [6000]],
                ['Id' => 'p0', 'Timestamps' => ['2026-11-29T11:00:00Z'], 'Values' => [0.25]],
                ['Id' => 'a0', 'Timestamps' => ['2026-11-29T11:00:00Z'], 'Values' => [0.08]],
                ['Id' => 'e0', 'Timestamps' => ['2026-11-29T11:00:00Z'], 'Values' => [12]],
                ['Id' => 'r1', 'Timestamps' => ['2026-11-29T11:00:00Z'], 'Values' => [600]],
                ['Id' => 'p1', 'Timestamps' => [], 'Values' => []],
            ]],
            ...$overrides,
        ];
    }

    public static function taskId(string $arn): string
    {
        return substr($arn, strrpos($arn, '/') + 1);
    }
}
