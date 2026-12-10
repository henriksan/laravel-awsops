<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use LaravelAwsOps\Aws\AwsApp;
use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\Logs\InsightsRows;
use LaravelAwsOps\Logs\LogRedactor;
use LaravelAwsOps\Logs\LogsInsights;
use LaravelAwsOps\Support\AwsValue;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * The Node health section of the Nodes page: every running task of every
 * service with its CPU and memory over the last WindowMinutes, and per
 * service its ALB traffic and whether autoscaling is at its max. Reads,
 * each failing on its own:
 *
 * - ECS (EcsInventory): the tasks, their start, IP, AZ, size, revision;
 * - Container Insights: one Logs Insights stats query on the cluster's
 *   performance log group (Query), a row per task and minute;
 * - CloudWatch (LoadBalancerTraffic): requests, latency, 5xx;
 * - application-autoscaling (ServiceScaling): max, AlreadyAtMaxCapacity.
 *
 * Logs Insights bills per GB scanned, so the report is cached for
 * CacheSeconds for everyone (cached()); read() reads it again. A failed
 * ECS read is not cached (and runs no other read). Every read is built
 * from one app's clients, and the report is cached under that app's key
 * (cacheKey()), so a report never mixes or leaks between apps.
 */
final class NodeHealth
{
    public const int WindowMinutes = 60;

    public const int CacheSeconds = 60;

    /** Prefix of the per-app cache key (cacheKey()). */
    public const string CacheKey = 'ops:node-health';

    /**
     * Per task and minute: the CPU units and MiB used and reserved. One
     * task event a minute, so avg is that event's value; at most
     * 10,000 rows (166 tasks × 60 minutes).
     */
    public const string Query = <<<'INSIGHTS'
        filter Type = "Task"
        | stats avg(CpuUtilized) as cpuUtilized, max(CpuReserved) as cpuReserved, avg(MemoryUtilized) as memoryUtilized, max(MemoryReserved) as memoryReserved by TaskId, bin(1m) as minute
        | sort minute desc
        | limit 10000
        INSIGHTS;

    private readonly EcsInventory $inventory;

    private readonly ServiceScaling $scaling;

    private readonly LogsInsights $insights;

    private readonly LoadBalancerTraffic $traffic;

    /**
     * @param  (Closure(int): void)|null  $sleep  microseconds, for the Insights wait; tests pass a no-op
     */
    public function __construct(
        private readonly AwsAppClients $aws,
        ?Closure $sleep = null,
    ) {
        $this->inventory = new EcsInventory($aws);
        $this->scaling = new ServiceScaling($aws);
        $this->insights = new LogsInsights($aws, new LogRedactor, $sleep);
        $this->traffic = new LoadBalancerTraffic($aws);
    }

    /**
     * The app's report cache key: ops:node-health:<app id>.
     */
    public static function cacheKey(AwsApp $app): string
    {
        return self::CacheKey.':'.$app->id;
    }

    /**
     * Container Insights' performance log group of the app's cluster: the
     * configured one, else the cluster's default; null without either.
     */
    public static function logGroup(AwsApp $app): ?string
    {
        if ($app->nodeHealthLogGroup !== null) {
            return $app->nodeHealthLogGroup;
        }

        return $app->cluster === null ? null : '/aws/ecs/containerinsights/'.$app->cluster.'/performance';
    }

    /**
     * The cached report, read when there is none.
     *
     * @return ReadOutcome data: NodeHealthReport
     */
    public function cached(): ReadOutcome
    {
        $cached = Cache::get(self::cacheKey($this->aws->app));

        if ($cached instanceof NodeHealthReport) {
            return ReadOutcome::ok($cached);
        }

        return $this->read();
    }

    /**
     * Reads everything now and caches a report.
     *
     * @return ReadOutcome data: NodeHealthReport
     */
    public function read(): ReadOutcome
    {
        $inventory = $this->inventory->services();

        if (! $inventory->isOk()) {
            return $inventory;
        }

        $now = CarbonImmutable::now('UTC');

        /** @var list<ServiceStatus> $services */
        $services = $inventory->data;

        $logGroup = self::logGroup($this->aws->app);
        $usage = $logGroup === null
            ? ReadOutcome::unavailable('No Container Insights log group for this app.')
            : $this->insights->statsRows($logGroup, self::Query, $now->subMinutes(self::WindowMinutes), $now);
        $usageByTask = $usage->isOk() && $usage->data instanceof InsightsRows ? self::usageFromRows($usage->data->rows) : [];

        $targetGroups = [];

        foreach ($services as $service) {
            if ($service->targetGroup !== null && ! $service->isMissing()) {
                $targetGroups[$service->key] = $service->targetGroup;
            }
        }

        $traffic = $targetGroups === [] ? ReadOutcome::ok(['services' => [], 'elb5xx' => null]) : $this->traffic->read($targetGroups, self::WindowMinutes, $now);
        $scaling = $this->scaling->all();
        $atMax = $scaling->isOk() ? $this->scaling->lastAtMaxCapacity() : $scaling;

        $health = [];

        foreach ($services as $service) {
            if ($service->isMissing()) {
                continue;
            }

            $target = $scaling->isOk() ? ($scaling->data[$service->key] ?? null) : null;

            $health[] = new ServiceHealth(
                key: $service->key,
                label: $service->label,
                name: $service->name,
                desired: $service->desired,
                running: $service->running,
                min: $target?->min,
                max: $target?->max,
                lastAtMaxCapacity: $atMax->isOk() ? ($atMax->data[$service->key] ?? null) : null,
                traffic: $traffic->isOk() ? ($traffic->data['services'][$service->key] ?? null) : null,
                tasks: array_values(array_map(
                    fn (TaskStatus $task): TaskHealth => new TaskHealth($task, $usageByTask[$task->id] ?? null),
                    array_filter($service->tasks, fn (TaskStatus $task): bool => $task->lastStatus === 'RUNNING'),
                )),
            );
        }

        $report = new NodeHealthReport(
            at: $now,
            windowMinutes: self::WindowMinutes,
            services: $health,
            usageProblem: $usage->isOk() ? null : $usage,
            trafficProblem: $traffic->isOk() ? null : $traffic,
            scalingProblem: $scaling->isOk() ? ($atMax->isOk() ? null : $atMax) : $scaling,
            loadBalancer5xx: $traffic->isOk() ? $traffic->data['elb5xx'] : null,
            usagePartial: $usage->isOk() && $usage->data instanceof InsightsRows && ! $usage->data->isComplete(),
        );

        Cache::put(self::cacheKey($this->aws->app), $report, self::CacheSeconds);

        return ReadOutcome::ok($report);
    }

    /**
     * The query's rows (TaskId, minute, cpuUtilized, cpuReserved,
     * memoryUtilized, memoryReserved; any order) as usage per task, its
     * minutes oldest first.
     *
     * @param  list<array<string, string>>  $rows
     * @return array<string, TaskUsage> task id => usage
     */
    public static function usageFromRows(array $rows): array
    {
        $minutes = [];

        foreach ($rows as $row) {
            $taskId = $row['TaskId'] ?? '';
            $minute = AwsValue::time(isset($row['minute']) && $row['minute'] !== '' ? $row['minute'].' UTC' : null);

            if ($taskId === '' || $minute === null) {
                continue;
            }

            $minutes[$taskId][$minute->getTimestamp()] = [
                'cpu' => TaskUsage::percent(self::number($row['cpuUtilized'] ?? null), self::number($row['cpuReserved'] ?? null)),
                'memory' => TaskUsage::percent(self::number($row['memoryUtilized'] ?? null), self::number($row['memoryReserved'] ?? null)),
            ];
        }

        $usage = [];

        foreach ($minutes as $taskId => $points) {
            ksort($points);
            $usage[(string) $taskId] = new TaskUsage((string) $taskId, $points);
        }

        return $usage;
    }

    private static function number(?string $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
