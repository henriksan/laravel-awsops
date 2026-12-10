<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Closure;

/**
 * ElastiCache and Redis replies for the platform fixture app's Redis group
 * 'main' (replication group rhoaws-redis).
 */
final class CacheFixtures
{
    /**
     * DescribeReplicationGroups for rhoaws-redis (primary -001, replica
     * -002), then GetMetricData checking the nodes' dimensions.
     *
     * @return list<Closure>
     */
    public static function valkey(): array
    {
        return [
            AwsFixtures::expect('DescribeReplicationGroups', ['ReplicationGroups' => [[
                'ReplicationGroupId' => 'rhoaws-redis',
                'Status' => 'available',
                'Engine' => 'valkey',
                'CacheNodeType' => 'cache.t4g.small',
                'AutomaticFailover' => 'enabled',
                'MultiAZ' => 'enabled',
                'NodeGroups' => [['NodeGroupMembers' => [
                    ['CacheClusterId' => 'rhoaws-redis-002', 'CurrentRole' => 'replica', 'PreferredAvailabilityZone' => 'eu-central-1b'],
                    ['CacheClusterId' => 'rhoaws-redis-001', 'CurrentRole' => 'primary', 'PreferredAvailabilityZone' => 'eu-central-1a'],
                ]]],
            ]]], fn (array $args) => expect($args['ReplicationGroupId'])->toBe('rhoaws-redis')),
            MetricFixtures::metricReply(['memory' => [41.5, 50.0], 'connections' => [120.0], 'engine_cpu' => [3.0], 'evictions' => [0.0], 'replication_lag' => [0.01]], function (array $args): void {
                $queries = collect($args['MetricDataQueries'])->keyBy('Id');

                expect($queries['memory']['MetricStat']['Metric']['Dimensions'])->toBe([['Name' => 'CacheClusterId', 'Value' => 'rhoaws-redis-001']])
                    ->and($queries['replication_lag']['MetricStat']['Metric']['Dimensions'])->toBe([['Name' => 'CacheClusterId', 'Value' => 'rhoaws-redis-002']]);
            }),
        ];
    }

    /**
     * Replies for INFO's five sections and DBSIZE.
     *
     * @return array<string, mixed>
     */
    public static function redisInfo(int $usedMemory, int $maxMemory = 1000): array
    {
        return [
            'info memory' => ['used_memory' => $usedMemory, 'used_memory_human' => "{$usedMemory}B", 'maxmemory' => $maxMemory, 'maxmemory_human' => "{$maxMemory}B", 'maxmemory_policy' => 'noeviction'],
            'info clients' => ['connected_clients' => 57],
            'info stats' => ['instantaneous_ops_per_sec' => 812, 'evicted_keys' => 0],
            'info keyspace' => ['db0' => 'keys=1234,expires=56,avg_ttl=0'],
            'info server' => ['redis_version' => '7.2.4'],
            'dbsize' => 1234,
        ];
    }
}
