<?php

declare(strict_types=1);

namespace LaravelAwsOps\Cache;

use LaravelAwsOps\Aws\AwsApp;
use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\Aws\AwsRead;
use LaravelAwsOps\Metrics\CloudWatchMetrics;
use LaravelAwsOps\Metrics\MetricFormat;
use LaravelAwsOps\Metrics\MetricReading;
use LaravelAwsOps\Metrics\MetricSpec;
use LaravelAwsOps\Redis\ReadOnlyRedis;
use LaravelAwsOps\Redis\ReadOnlyViolation;
use LaravelAwsOps\Support\ReadOutcome;
use Throwable;

/**
 * One app's Redis groups (ElastiCache / Valkey replication groups, keyed in
 * ops.aws.apps.<id>.redis_groups): ElastiCache state, CloudWatch metrics and
 * Redis INFO. With maxmemory-policy noeviction a full cache refuses writes,
 * so memory above the group's memory_warning_percent is flagged.
 *
 * A group key the app does not configure reads nothing.
 */
final class ValkeyStatus
{
    /** @var list<string> */
    public const array InfoSections = ['memory', 'clients', 'stats', 'keyspace', 'server'];

    private readonly CloudWatchMetrics $metrics;

    public function __construct(private readonly AwsAppClients $aws)
    {
        $this->metrics = new CloudWatchMetrics($aws);
    }

    public static function memoryWarningPercent(AwsApp $app, string $key): float
    {
        return (float) ($app->redisGroups[$key]['memory_warning_percent'] ?? 75);
    }

    /**
     * @return ReadOutcome data: ValkeyGroup
     */
    public function group(string $key): ReadOutcome
    {
        $config = $this->aws->app->redisGroups[$key] ?? null;

        if ($config === null) {
            return self::unknown($key);
        }

        return AwsRead::attempt('elasticache', function () use ($config): ValkeyGroup {
            $group = $this->aws->elastiCache()->describeReplicationGroups([
                'ReplicationGroupId' => $config['replication_group'],
            ])['ReplicationGroups'][0];

            $nodes = [];

            foreach ($group['NodeGroups'] ?? [] as $nodeGroup) {
                foreach ($nodeGroup['NodeGroupMembers'] ?? [] as $member) {
                    $nodes[] = [
                        'id' => (string) $member['CacheClusterId'],
                        'role' => $member['CurrentRole'] ?? null,
                        'az' => $member['PreferredAvailabilityZone'] ?? null,
                    ];
                }
            }

            usort($nodes, fn (array $a, array $b): int => [$a['role'] !== 'primary', $a['id']] <=> [$b['role'] !== 'primary', $b['id']]);

            return new ValkeyGroup(
                identifier: (string) $group['ReplicationGroupId'],
                status: (string) ($group['Status'] ?? ''),
                engine: $group['Engine'] ?? null,
                nodeType: $group['CacheNodeType'] ?? null,
                automaticFailover: ($group['AutomaticFailover'] ?? '') === 'enabled',
                multiAz: ($group['MultiAZ'] ?? '') === 'enabled',
                nodes: $nodes,
            );
        });
    }

    /**
     * @return ReadOutcome data: list<MetricReading>
     */
    public function metrics(string $key, ValkeyGroup $group): ReadOutcome
    {
        if (! array_key_exists($key, $this->aws->app->redisGroups)) {
            return self::unknown($key);
        }

        $primary = $group->primaryNode();

        if ($primary === null) {
            return ReadOutcome::ok([]);
        }

        $dimensions = ['CacheClusterId' => $primary];

        $specs = [
            new MetricSpec('memory', 'Memory used', 'AWS/ElastiCache', 'DatabaseMemoryUsagePercentage', $dimensions, 'Maximum', MetricFormat::Percent, self::memoryWarningPercent($this->aws->app, $key)),
            new MetricSpec('connections', 'Connections', 'AWS/ElastiCache', 'CurrConnections', $dimensions, 'Maximum'),
            new MetricSpec('engine_cpu', 'Engine CPU', 'AWS/ElastiCache', 'EngineCPUUtilization', $dimensions, format: MetricFormat::Percent, warnAbove: 80),
            new MetricSpec('evictions', 'Evictions', 'AWS/ElastiCache', 'Evictions', $dimensions, 'Sum', warnAbove: 0),
        ];

        if (($replica = $group->firstReplica()) !== null) {
            $specs[] = new MetricSpec('replication_lag', 'Replication lag', 'AWS/ElastiCache', 'ReplicationLag', ['CacheClusterId' => $replica], 'Maximum', MetricFormat::Seconds, warnAbove: 1);
        }

        return $this->metrics->read($specs);
    }

    /**
     * Redis INFO (memory, clients, stats, keyspace, server) and DBSIZE, on
     * the group's redis_connection.
     *
     * @return ReadOutcome data: array{info: array<string, mixed>, dbsize: int, memory_percent: ?float}
     */
    public function info(string $key): ReadOutcome
    {
        $config = $this->aws->app->redisGroups[$key] ?? null;

        if ($config === null) {
            return self::unknown($key);
        }

        try {
            $redis = ReadOnlyRedis::forConnection($config['redis_connection']);
            $info = [];

            foreach (self::InfoSections as $section) {
                $info += $redis->info($section);
            }

            $used = (float) ($info['used_memory'] ?? 0);
            $max = (float) ($info['maxmemory'] ?? 0);

            return ReadOutcome::ok([
                'info' => $info,
                'dbsize' => $redis->dbsize(),
                'memory_percent' => $max > 0 ? round(100 * $used / $max, 1) : null,
            ]);
        } catch (ReadOnlyViolation $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            return ReadOutcome::unavailable('Redis is not reachable: '.class_basename($exception).'.');
        }
    }

    private static function unknown(string $key): ReadOutcome
    {
        return ReadOutcome::unavailable("Unknown Redis group {$key}.");
    }
}
