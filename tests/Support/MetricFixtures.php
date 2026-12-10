<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Carbon\CarbonImmutable;
use Closure;

/**
 * CloudWatch GetMetricData and Aurora replies for the platform fixture app
 * (cluster rhoaws-aurora).
 */
final class MetricFixtures
{
    /**
     * A GetMetricData reply: one series per query id, datapoints five
     * minutes apart from now.
     *
     * @param  array<string, list<float>>  $values  query id => values, newest first
     * @param  (Closure(array<string, mixed>): void)|null  $inspect
     */
    public static function metricReply(array $values, ?Closure $inspect = null): Closure
    {
        return AwsFixtures::expect('GetMetricData', ['MetricDataResults' => array_map(fn (string $id, array $series): array => [
            'Id' => $id,
            'Values' => $series,
            'Timestamps' => array_map(fn (int $index): string => CarbonImmutable::now()->subMinutes(5 * $index)->toIso8601String(), array_keys($series)),
            'StatusCode' => 'Complete',
        ], array_keys($values), array_values($values))], $inspect);
    }

    /**
     * DescribeDBClusters for rhoaws-aurora, then DescribeDBInstances per
     * member: the writer rhoaws-aurora-1 and, with a reader, rhoaws-aurora-2.
     *
     * @return list<Closure>
     */
    public static function aurora(bool $withReader = false): array
    {
        $members = [['DBInstanceIdentifier' => 'rhoaws-aurora-1', 'IsClusterWriter' => true]];

        if ($withReader) {
            $members[] = ['DBInstanceIdentifier' => 'rhoaws-aurora-2', 'IsClusterWriter' => false];
        }

        $replies = [
            AwsFixtures::expect('DescribeDBClusters', ['DBClusters' => [[
                'DBClusterIdentifier' => 'rhoaws-aurora',
                'Status' => 'available',
                'Engine' => 'aurora-postgresql',
                'EngineVersion' => '17.4',
                'MultiAZ' => false,
                'ServerlessV2ScalingConfiguration' => ['MinCapacity' => 0.5, 'MaxCapacity' => 16.0],
                'DBClusterMembers' => $members,
            ]]], fn (array $args) => expect($args['DBClusterIdentifier'])->toBe('rhoaws-aurora')),
        ];

        foreach ($members as $index => $member) {
            $replies[] = AwsFixtures::expect('DescribeDBInstances', ['DBInstances' => [[
                'DBInstanceIdentifier' => $member['DBInstanceIdentifier'],
                'DBInstanceStatus' => 'available',
                'DBInstanceClass' => 'db.serverless',
                'AvailabilityZone' => 'eu-central-1'.['a', 'b'][$index],
            ]]], fn (array $args) => expect($args['DBInstanceIdentifier'])->toBe($member['DBInstanceIdentifier']));
        }

        return $replies;
    }
}
