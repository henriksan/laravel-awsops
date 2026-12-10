<?php

declare(strict_types=1);

namespace LaravelAwsOps\Database;

use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\Aws\AwsRead;
use LaravelAwsOps\Metrics\CloudWatchMetrics;
use LaravelAwsOps\Metrics\MetricFormat;
use LaravelAwsOps\Metrics\MetricReading;
use LaravelAwsOps\Metrics\MetricSpec;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * The app's Aurora cluster: its state from the RDS API and its metrics from
 * CloudWatch. No SQL: the console never logs in to the database.
 *
 * An app without an Aurora cluster reads nothing.
 */
final class AuroraStatus
{
    public const string NoCluster = 'No Aurora cluster is configured for this app.';

    private readonly CloudWatchMetrics $metrics;

    public function __construct(private readonly AwsAppClients $aws)
    {
        $this->metrics = new CloudWatchMetrics($aws);
    }

    /**
     * @return ReadOutcome data: AuroraCluster
     */
    public function cluster(): ReadOutcome
    {
        $identifier = $this->aws->app->auroraCluster;

        if ($identifier === null) {
            return ReadOutcome::unavailable(self::NoCluster);
        }

        return AwsRead::attempt('rds', function () use ($identifier): AuroraCluster {
            $rds = $this->aws->rds();
            $cluster = $rds->describeDBClusters(['DBClusterIdentifier' => $identifier])['DBClusters'][0];

            $instances = [];

            foreach ($cluster['DBClusterMembers'] ?? [] as $member) {
                $instance = $rds->describeDBInstances(['DBInstanceIdentifier' => $member['DBInstanceIdentifier']])['DBInstances'][0] ?? [];

                $instances[] = new AuroraInstance(
                    identifier: (string) $member['DBInstanceIdentifier'],
                    isWriter: (bool) ($member['IsClusterWriter'] ?? false),
                    status: $instance['DBInstanceStatus'] ?? null,
                    instanceClass: $instance['DBInstanceClass'] ?? null,
                    availabilityZone: $instance['AvailabilityZone'] ?? null,
                );
            }

            usort($instances, fn (AuroraInstance $a, AuroraInstance $b): int => [$b->isWriter, $a->identifier] <=> [$a->isWriter, $b->identifier]);

            return new AuroraCluster(
                identifier: (string) $cluster['DBClusterIdentifier'],
                status: (string) ($cluster['Status'] ?? ''),
                engine: (string) ($cluster['Engine'] ?? ''),
                engineVersion: (string) ($cluster['EngineVersion'] ?? ''),
                minAcu: isset($cluster['ServerlessV2ScalingConfiguration']['MinCapacity']) ? (float) $cluster['ServerlessV2ScalingConfiguration']['MinCapacity'] : null,
                maxAcu: isset($cluster['ServerlessV2ScalingConfiguration']['MaxCapacity']) ? (float) $cluster['ServerlessV2ScalingConfiguration']['MaxCapacity'] : null,
                multiAz: (bool) ($cluster['MultiAZ'] ?? false),
                instances: $instances,
            );
        });
    }

    /**
     * @return ReadOutcome data: list<MetricReading>
     */
    public function metrics(?AuroraCluster $cluster = null): ReadOutcome
    {
        $identifier = $this->aws->app->auroraCluster;

        if ($identifier === null) {
            return ReadOutcome::unavailable(self::NoCluster);
        }

        $dimensions = ['DBClusterIdentifier' => $identifier];

        $specs = [
            new MetricSpec('acu', 'Capacity', 'AWS/RDS', 'ServerlessDatabaseCapacity', $dimensions, format: MetricFormat::Acu),
            new MetricSpec('acu_utilization', 'ACU utilization', 'AWS/RDS', 'ACUUtilization', $dimensions, format: MetricFormat::Percent, warnAbove: 80),
            new MetricSpec('connections', 'Connections', 'AWS/RDS', 'DatabaseConnections', $dimensions),
            new MetricSpec('cpu', 'CPU', 'AWS/RDS', 'CPUUtilization', $dimensions, format: MetricFormat::Percent, warnAbove: 80),
            new MetricSpec('freeable_memory', 'Freeable memory', 'AWS/RDS', 'FreeableMemory', $dimensions, 'Minimum', MetricFormat::Bytes),
            new MetricSpec('deadlocks', 'Deadlocks', 'AWS/RDS', 'Deadlocks', $dimensions, 'Sum', warnAbove: 0),
        ];

        if (($reader = $cluster?->reader()) !== null) {
            $specs[] = new MetricSpec('replica_lag', 'Replica lag', 'AWS/RDS', 'AuroraReplicaLag', ['DBInstanceIdentifier' => $reader->identifier], 'Maximum', MetricFormat::Milliseconds, warnAbove: 1000);
        }

        return $this->metrics->read($specs);
    }
}
