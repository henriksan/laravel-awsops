<?php

declare(strict_types=1);

namespace LaravelAwsOps\Ecs;

use Carbon\CarbonImmutable;
use LaravelAwsOps\Aws\AwsAppClients;
use LaravelAwsOps\Aws\AwsRead;
use LaravelAwsOps\Support\AwsValue;
use LaravelAwsOps\Support\ReadOutcome;

/**
 * The autoscaling of the Nodes services: their scalable targets (min, max)
 * and scaling policies, in the app's cluster. Reads application-autoscaling
 * DescribeScalableTargets, DescribeScalingPolicies and
 * DescribeScalingActivities only; the writes are
 * EcsOperations'. A service without a target (the ops service) has none.
 * An app without a cluster reads nothing.
 */
final class ServiceScaling
{
    /** Scaling activities read for lastAtMaxCapacity (newest first; 50 is the API's page maximum). */
    public const int ActivityLookback = 50;

    public function __construct(private readonly AwsAppClients $aws) {}

    /**
     * @return ReadOutcome data: array<string, ScalableTarget> keyed by service key, only the services with a target
     */
    public function all(): ReadOutcome
    {
        $cluster = $this->aws->app->cluster;

        if ($cluster === null) {
            return ReadOutcome::unavailable(EcsInventory::NoCluster);
        }

        $keys = $this->resourceKeys($cluster);

        return AwsRead::attempt('application-autoscaling', function () use ($keys): array {
            $targets = $this->targets(array_keys($keys));
            $policies = $this->policies(null);
            $scaling = [];

            foreach ($keys as $resourceId => $key) {
                if (isset($targets[$resourceId])) {
                    $scaling[$key] = new ScalableTarget($resourceId, $targets[$resourceId]['min'], $targets[$resourceId]['max'], $policies[$resourceId] ?? []);
                }
            }

            return $scaling;
        });
    }

    /**
     * One service's target and policies, read now (before a write).
     *
     * @return ReadOutcome data: ScalableTarget|null
     */
    public function forService(string $serviceName): ReadOutcome
    {
        $cluster = $this->aws->app->cluster;

        if ($cluster === null) {
            return ReadOutcome::unavailable(EcsInventory::NoCluster);
        }

        $resourceId = ScalableTarget::resourceId($cluster, $serviceName);

        return AwsRead::attempt('application-autoscaling', function () use ($resourceId): ?ScalableTarget {
            $target = $this->targets([$resourceId])[$resourceId] ?? null;

            if ($target === null) {
                return null;
            }

            return new ScalableTarget($resourceId, $target['min'], $target['max'], $this->policies($resourceId)[$resourceId] ?? []);
        });
    }

    /**
     * When autoscaling last wanted more tasks than max allowed, per service
     * key: the newest scaling activity it did not carry out with reason
     * AlreadyAtMaxCapacity, from the latest ActivityLookback activities of
     * each service (DescribeScalingActivities, one page per service, filtered
     * by its ResourceId so another app's activity never crowds this one out).
     *
     * @return ReadOutcome data: array<string, CarbonImmutable> service key => start of that activity
     */
    public function lastAtMaxCapacity(): ReadOutcome
    {
        $cluster = $this->aws->app->cluster;

        if ($cluster === null) {
            return ReadOutcome::unavailable(EcsInventory::NoCluster);
        }

        $keys = $this->resourceKeys($cluster);

        return AwsRead::attempt('application-autoscaling', function () use ($keys): array {
            $activities = [];

            foreach (array_keys($keys) as $resourceId) {
                $result = $this->aws->applicationAutoScaling()->describeScalingActivities([
                    'ServiceNamespace' => ScalableTarget::Namespace,
                    'ResourceId' => $resourceId,
                    'ScalableDimension' => ScalableTarget::Dimension,
                    'IncludeNotScaledActivities' => true,
                    'MaxResults' => self::ActivityLookback,
                ]);

                array_push($activities, ...($result['ScalingActivities'] ?? []));
            }

            $atMax = [];

            foreach ($activities as $activity) {
                $key = $keys[(string) ($activity['ResourceId'] ?? '')] ?? null;
                $codes = array_map(fn (array $reason): string => (string) ($reason['Code'] ?? ''), $activity['NotScaledReasons'] ?? []);
                $at = AwsValue::time($activity['StartTime'] ?? null);

                if ($key === null || $at === null || ! in_array('AlreadyAtMaxCapacity', $codes, true)) {
                    continue;
                }

                if (! isset($atMax[$key]) || $at->greaterThan($atMax[$key])) {
                    $atMax[$key] = $at;
                }
            }

            return $atMax;
        });
    }

    /**
     * @return array<string, string> resource id => service key
     */
    private function resourceKeys(string $cluster): array
    {
        $keys = [];

        foreach (EcsInventory::configured($this->aws->app) as $key => $service) {
            $keys[ScalableTarget::resourceId($cluster, $service['service'])] = $key;
        }

        return $keys;
    }

    /**
     * @param  list<string>  $resourceIds
     * @return array<string, array{min: int, max: int}>
     */
    private function targets(array $resourceIds): array
    {
        $targets = [];
        $pages = $this->aws->applicationAutoScaling()->getPaginator('DescribeScalableTargets', [
            'ServiceNamespace' => ScalableTarget::Namespace,
            'ResourceIds' => $resourceIds,
            'ScalableDimension' => ScalableTarget::Dimension,
        ]);

        foreach ($pages as $page) {
            foreach ($page['ScalableTargets'] ?? [] as $target) {
                $targets[(string) $target['ResourceId']] = ['min' => (int) ($target['MinCapacity'] ?? 0), 'max' => (int) ($target['MaxCapacity'] ?? 0)];
            }
        }

        return $targets;
    }

    /**
     * @return array<string, list<ScalingPolicy>> keyed by resource id
     */
    private function policies(?string $resourceId): array
    {
        $policies = [];
        $pages = $this->aws->applicationAutoScaling()->getPaginator('DescribeScalingPolicies', array_filter([
            'ServiceNamespace' => ScalableTarget::Namespace,
            'ResourceId' => $resourceId,
            'ScalableDimension' => $resourceId === null ? null : ScalableTarget::Dimension,
        ]));

        foreach ($pages as $page) {
            foreach ($page['ScalingPolicies'] ?? [] as $policy) {
                if (($policy['ScalableDimension'] ?? ScalableTarget::Dimension) === ScalableTarget::Dimension) {
                    $policies[(string) $policy['ResourceId']][] = ScalingPolicy::fromAws($policy);
                }
            }
        }

        return $policies;
    }
}
