<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Carbon\CarbonImmutable;
use Closure;
use LaravelAwsOps\Alarms\CloudWatchAlarms;
use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\Cache\ValkeyGroup;
use LaravelAwsOps\Cache\ValkeyStatus;
use LaravelAwsOps\Costs\CostExplorer;
use LaravelAwsOps\Costs\MonthlyCosts;
use LaravelAwsOps\Database\AuroraCluster;
use LaravelAwsOps\Database\AuroraStatus;
use LaravelAwsOps\Ecs\EcsInventory;
use LaravelAwsOps\Ecs\NodeHealth;
use LaravelAwsOps\Ecs\NodeHistory;
use LaravelAwsOps\Ecs\NodeRange;
use LaravelAwsOps\Ecs\ServiceScaling;
use LaravelAwsOps\Logs\LiveTail;
use LaravelAwsOps\Logs\LiveTailCursor;
use LaravelAwsOps\Logs\LogRedactor;
use LaravelAwsOps\Logs\LogsInsights;
use LaravelAwsOps\Logs\QueryTemplate;
use LaravelAwsOps\Queues\QueueDepths;

/**
 * AWS replies and a "read everything" run for the two-app isolation tests
 * (AwsAppsFixture::isolated()). Every reply answers from the request's
 * arguments, so it never invents another app's names; only the replies of
 * reads that are account-wide by design (alarm history, scaling policies
 * and activities) carry both apps' resources, to prove the collectors
 * filter them.
 *
 * Markers: every platform identifier contains "rhoaws", except its cost
 * tag and the platform_database_ prefix, which contain "platform"; every
 * shop identifier contains "shop". A fixture rename must update these.
 */
final class IsolationFixtures
{
    /** Substrings no shop request may carry. */
    public const array PlatformMarkers = ['rhoaws', 'platform'];

    /** The substring no platform request may carry. */
    public const string ShopMarker = 'shop';

    public const string ShopLoadBalancer = 'app/shop/0123456789abcdef';

    /** Alarm names in the account-wide DescribeAlarmHistory reply. */
    public const array HistoryAlarms = ['rhoaws-ops-a', 'shop-ops-b', 'shop-db-c', 'other-x'];

    /**
     * A reply for every operation the collectors send, plus AssumeRole.
     *
     * @return array<string, mixed>
     */
    public static function routes(): array
    {
        $now = fn (): string => CarbonImmutable::now('UTC')->toIso8601ZuluString();

        return [
            'AssumeRole' => AwsFixtures::assumedRole(),

            // ECS
            'DescribeServices' => fn (array $args): array => ['services' => array_map(fn (string $name): array => [
                ...AwsFixtures::service($name, 1, 1, 7),
                'loadBalancers' => [['targetGroupArn' => "arn:aws:elasticloadbalancing:eu-central-1:123456789012:targetgroup/{$name}/0123456789abcdef"]],
            ], $args['services'])],
            'ListTasks' => fn (array $args): array => ['taskArns' => [
                "arn:aws:ecs:eu-central-1:123456789012:task/{$args['cluster']}/{$args['serviceName']}-t1",
            ]],
            'DescribeTasks' => fn (array $args): array => ['tasks' => array_map(function (string $arn): array {
                $family = (string) preg_replace('/-t1$/', '', NodeHealthFixtures::taskId($arn));

                return [...AwsFixtures::task($family, NodeHealthFixtures::taskId($arn), 7, 'app', NodeHealthFixtures::Digest), 'taskArn' => $arn, 'cpu' => '1024', 'memory' => '2048'];
            }, $args['tasks'])],

            // Application Auto Scaling
            'DescribeScalableTargets' => fn (array $args): array => ['ScalableTargets' => array_map(fn (string $resourceId): array => [
                'ServiceNamespace' => 'ecs', 'ResourceId' => $resourceId, 'ScalableDimension' => 'ecs:service:DesiredCount', 'MinCapacity' => 1, 'MaxCapacity' => 4,
            ], $args['ResourceIds'])],
            'DescribeScalingPolicies' => fn (array $args): array => ['ScalingPolicies' => array_values(array_filter(
                [self::policy('rhoaws-cpu', 'service/rhoaws/rhoaws'), self::policy('shop-web-cpu', 'service/shop/shop-web')],
                fn (array $policy): bool => ! isset($args['ResourceId']) || $policy['ResourceId'] === $args['ResourceId'],
            ))],
            'DescribeScalingActivities' => ['ScalingActivities' => [
                self::atMax('service/shop/shop-web', '2026-11-26T11:40:00Z'),
                self::atMax('service/rhoaws/rhoaws', '2026-11-26T11:30:00Z'),
            ]],

            // CloudWatch Logs
            'StartQuery' => fn (array $args): array => ['queryId' => 'q:'.implode(',', $args['logGroupNames'])],
            'GetQueryResults' => ['status' => 'Complete', 'statistics' => ['recordsScanned' => 0.0], 'results' => []],
            'FilterLogEvents' => fn (array $args): array => ['events' => [[
                'eventId' => 'e:'.$args['logGroupName'].':'.($args['logStreamNamePrefix'] ?? ''),
                'timestamp' => CarbonImmutable::now()->getTimestampMs() - 5_000,
                'logStreamName' => ($args['logStreamNamePrefix'] ?? '').'stream',
                'message' => 'hello',
            ]]],

            // CloudWatch
            'GetMetricData' => fn (array $args): array => ['MetricDataResults' => array_map(fn (array $query): array => [
                'Id' => $query['Id'],
                'StatusCode' => 'Complete',
                'Timestamps' => [$now()],
                'Values' => [1.0],
            ], $args['MetricDataQueries'])],
            'DescribeAlarms' => fn (array $args): array => [
                'MetricAlarms' => [AlarmFixtures::metricAlarm($args['AlarmNamePrefix'].'cpu', 'ALARM')],
                'CompositeAlarms' => [],
            ],
            'DescribeAlarmHistory' => ['AlarmHistoryItems' => array_map(
                fn (string $name, int $index): array => AlarmFixtures::historyItem($name, CarbonImmutable::now('UTC')->subMinutes(10 * ($index + 1))->toIso8601ZuluString(), 'OK', 'ALARM'),
                self::HistoryAlarms,
                array_keys(self::HistoryAlarms),
            )],

            // RDS
            'DescribeDBClusters' => fn (array $args): array => ['DBClusters' => [[
                'DBClusterIdentifier' => $args['DBClusterIdentifier'],
                'Status' => 'available',
                'Engine' => 'aurora-postgresql',
                'EngineVersion' => '17.4',
                'MultiAZ' => false,
                'DBClusterMembers' => [
                    ['DBInstanceIdentifier' => $args['DBClusterIdentifier'].'-1', 'IsClusterWriter' => true],
                    ['DBInstanceIdentifier' => $args['DBClusterIdentifier'].'-2', 'IsClusterWriter' => false],
                ],
            ]]],
            'DescribeDBInstances' => fn (array $args): array => ['DBInstances' => [[
                'DBInstanceIdentifier' => $args['DBInstanceIdentifier'],
                'DBInstanceStatus' => 'available',
                'DBInstanceClass' => 'db.serverless',
                'AvailabilityZone' => 'eu-central-1a',
            ]]],

            // ElastiCache
            'DescribeReplicationGroups' => fn (array $args): array => ['ReplicationGroups' => [[
                'ReplicationGroupId' => $args['ReplicationGroupId'],
                'Status' => 'available',
                'Engine' => 'valkey',
                'NodeGroups' => [['NodeGroupMembers' => [
                    ['CacheClusterId' => $args['ReplicationGroupId'].'-001', 'CurrentRole' => 'primary'],
                    ['CacheClusterId' => $args['ReplicationGroupId'].'-002', 'CurrentRole' => 'replica'],
                ]]],
            ]]],

            // Cost Explorer
            'GetCostAndUsage' => fn (array $args): array => isset($args['GroupBy'])
                ? CostFixtures::groups($args['TimePeriod']['Start'], $args['TimePeriod']['End'], ['Amazon Elastic Container Service' => '12.5'])
                : ['ResultsByTime' => [[
                    'TimePeriod' => ['Start' => $args['TimePeriod']['Start'], 'End' => $args['TimePeriod']['End']],
                    'Total' => ['UnblendedCost' => ['Amount' => '1.5', 'Unit' => 'USD']],
                ]]],
            'GetCostForecast' => ['Total' => ['Amount' => '40.00', 'Unit' => 'USD']],
        ];
    }

    /**
     * Runs every collector for one app and returns each outcome by name.
     *
     * @param  Closure(int): void  $sleep
     * @return array<string, mixed>
     */
    public static function readEverything(AwsAppClients $clients, Closure $sleep): array
    {
        $app = $clients->app;
        $now = CarbonImmutable::now();
        $read = [];

        $inventory = new EcsInventory($clients);
        $read['services'] = $inventory->services();

        foreach (EcsInventory::configured($app) as $key => $service) {
            $read["taskIds.{$key}"] = $inventory->taskIds($service['service']);
        }

        $read['nodeHistory'] = (new NodeHistory($clients))->read(NodeRange::Hour);

        $scaling = new ServiceScaling($clients);
        $read['scaling'] = $scaling->all();
        $read['atMax'] = $scaling->lastAtMaxCapacity();

        foreach (EcsInventory::configured($app) as $key => $service) {
            $read["forService.{$key}"] = $scaling->forService($service['service']);
        }

        $insights = new LogsInsights($clients, new LogRedactor, $sleep);

        foreach ($app->services as $key => $service) {
            if ($service['log_group'] !== null) {
                $read["logs.{$key}"] = $insights->query((string) $key, QueryTemplate::Recent, $now->subMinutes(15), $now);
            }
        }

        $read['liveTail'] = (new LiveTail($clients, new LogRedactor))->poll(array_map('strval', array_keys(LiveTail::sources($app))), '', new LiveTailCursor);
        $read['nodeHealth'] = (new NodeHealth($clients, $sleep))->read();

        $aurora = new AuroraStatus($clients);
        $read['aurora'] = $aurora->cluster();
        $read['auroraMetrics'] = $aurora->metrics($read['aurora']->data instanceof AuroraCluster ? $read['aurora']->data : null);

        $valkey = new ValkeyStatus($clients);

        foreach (array_keys($app->redisGroups) as $key) {
            $key = (string) $key;
            $read["valkey.{$key}"] = $valkey->group($key);

            if ($read["valkey.{$key}"]->data instanceof ValkeyGroup) {
                $read["valkeyMetrics.{$key}"] = $valkey->metrics($key, $read["valkey.{$key}"]->data);
            }

            $read["valkeyInfo.{$key}"] = $valkey->info($key);
        }

        $read['queues'] = (new QueueDepths($app))->read();

        $alarms = new CloudWatchAlarms($clients);
        $read['alarms'] = $alarms->alarms();
        $read['history'] = $alarms->history();

        $read['costs'] = (new MonthlyCosts(new CostExplorer($clients)))->read(CarbonImmutable::now());

        return $read;
    }

    /**
     * Every string leaf of a request's arguments (DateTimes are objects, so skipped).
     *
     * @param  array<mixed>  $args
     * @return list<string>
     */
    public static function strings(array $args): array
    {
        $strings = [];

        array_walk_recursive($args, function (mixed $value) use (&$strings): void {
            if (is_string($value)) {
                $strings[] = $value;
            }
        });

        return $strings;
    }

    /**
     * @return array<string, mixed>
     */
    private static function policy(string $name, string $resourceId): array
    {
        return [
            'PolicyName' => $name, 'PolicyType' => 'TargetTrackingScaling', 'ServiceNamespace' => 'ecs', 'ResourceId' => $resourceId, 'ScalableDimension' => 'ecs:service:DesiredCount',
            'TargetTrackingScalingConfiguration' => ['TargetValue' => 60.0, 'PredefinedMetricSpecification' => ['PredefinedMetricType' => 'ECSServiceAverageCPUUtilization']],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function atMax(string $resourceId, string $at): array
    {
        return ['ResourceId' => $resourceId, 'StartTime' => $at, 'StatusCode' => 'Successful', 'NotScaledReasons' => [['Code' => 'AlreadyAtMaxCapacity']]];
    }
}
