<?php

declare(strict_types=1);

namespace LaravelAwsOps\Aws;

use Aws\ApplicationAutoScaling\ApplicationAutoScalingClient;
use Aws\AwsClient;
use Aws\CloudWatch\CloudWatchClient;
use Aws\CloudWatchLogs\CloudWatchLogsClient;
use Aws\CostExplorer\CostExplorerClient;
use Aws\Ecs\EcsClient;
use Aws\ElastiCache\ElastiCacheClient;
use Aws\Rds\RdsClient;

/**
 * One app's AWS read clients, built on first use and kept. `$app` is the
 * app's configuration. There is no Secrets Manager, SSM or STS client here.
 *
 * Cost Explorer answers in us-east-1 only, whatever the app's region, so
 * its client is built for that region.
 */
final class AwsAppClients
{
    /**
     * The only operations the read layer sends, per client; tests enforce it
     * (ReadOnlyTest). No write is on it, and none may be added here: a later
     * write path gets its own, audited client instead. The list is exact on
     * purpose, so any change shows in review.
     *
     * @var array<class-string<AwsClient>, list<string>>
     */
    public const array ReadOperations = [
        EcsClient::class => ['DescribeServices', 'ListTasks', 'DescribeTasks'],
        ApplicationAutoScalingClient::class => ['DescribeScalableTargets', 'DescribeScalingPolicies', 'DescribeScalingActivities'],
        CloudWatchLogsClient::class => ['StartQuery', 'GetQueryResults', 'StopQuery', 'FilterLogEvents'],
        CloudWatchClient::class => ['GetMetricData', 'DescribeAlarms', 'DescribeAlarmHistory'],
        RdsClient::class => ['DescribeDBClusters', 'DescribeDBInstances'],
        ElastiCacheClient::class => ['DescribeReplicationGroups'],
        CostExplorerClient::class => ['GetCostAndUsage', 'GetCostForecast'],
    ];

    /** @var array<class-string<AwsClient>, AwsClient> */
    private array $clients = [];

    /**
     * @param  array<string, mixed>  $arguments  the shared SDK client arguments, without region
     */
    public function __construct(
        public readonly AwsApp $app,
        private readonly array $arguments,
    ) {}

    public function ecs(): EcsClient
    {
        return $this->client(EcsClient::class);
    }

    public function applicationAutoScaling(): ApplicationAutoScalingClient
    {
        return $this->client(ApplicationAutoScalingClient::class);
    }

    public function cloudWatchLogs(): CloudWatchLogsClient
    {
        return $this->client(CloudWatchLogsClient::class);
    }

    public function cloudWatch(): CloudWatchClient
    {
        return $this->client(CloudWatchClient::class);
    }

    public function rds(): RdsClient
    {
        return $this->client(RdsClient::class);
    }

    public function elastiCache(): ElastiCacheClient
    {
        return $this->client(ElastiCacheClient::class);
    }

    public function costExplorer(): CostExplorerClient
    {
        return $this->client(CostExplorerClient::class, AwsClientFactory::CostExplorerRegion);
    }

    /**
     * @template T of AwsClient
     *
     * @param  class-string<T>  $class
     * @param  string|null  $region  null: the app's region
     * @return T
     */
    private function client(string $class, ?string $region = null): AwsClient
    {
        /** @var T */
        return $this->clients[$class] ??= new $class(['region' => $region ?? $this->app->region] + $this->arguments);
    }
}
