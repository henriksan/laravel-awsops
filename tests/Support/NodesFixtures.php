<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Closure;

/**
 * AWS replies for the ECS reads of the platform fixture app (cluster
 * rhoaws): the inventory, the history and the autoscaling.
 */
final class NodesFixtures
{
    public const string RhoDigest = 'sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public const string PlatformDigest = 'sha256:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /**
     * @return list<mixed> the AWS replies for one inventory read of both services
     */
    public static function bothServicesReplies(): array
    {
        return [
            AwsFixtures::expect('DescribeServices', ['services' => [
                AwsFixtures::service('rhoaws', 2, 2, 412),
                AwsFixtures::service('rhoaws-platform', 1, 1, 87),
                AwsFixtures::service('rhoaws-platform-ops', 1, 0, 12),
                AwsFixtures::service('rhoaws-portal', 0, 0, 3),
            ]], function (array $args): void {
                expect($args['cluster'])->toBe('rhoaws')
                    ->and($args['services'])->toBe(['rhoaws', 'rhoaws-platform', 'rhoaws-platform-ops', 'rhoaws-portal']);
            }),
            AwsFixtures::expect('ListTasks', ['taskArns' => ['arn:aws:ecs:eu-central-1:123456789012:task/rhoaws/aaa111', 'arn:aws:ecs:eu-central-1:123456789012:task/rhoaws/aaa222']],
                fn (array $args) => expect($args)->toMatchArray(['cluster' => 'rhoaws', 'serviceName' => 'rhoaws'])),
            AwsFixtures::expect('DescribeTasks', ['tasks' => [
                AwsFixtures::task('rhoaws', 'aaa111', 412, 'rho', self::RhoDigest),
                AwsFixtures::task('rhoaws', 'aaa222', 412, 'rho', self::RhoDigest, 'UNHEALTHY'),
            ]]),
            AwsFixtures::expect('ListTasks', ['taskArns' => ['arn:aws:ecs:eu-central-1:123456789012:task/rhoaws/ppp111']],
                fn (array $args) => expect($args['serviceName'])->toBe('rhoaws-platform')),
            AwsFixtures::expect('DescribeTasks', ['tasks' => [
                AwsFixtures::task('rhoaws-platform', 'ppp111', 87, 'platform', self::PlatformDigest),
            ]]),
            AwsFixtures::expect('ListTasks', ['taskArns' => []], fn (array $args) => expect($args['serviceName'])->toBe('rhoaws-platform-ops')),
            AwsFixtures::expect('ListTasks', ['taskArns' => []], fn (array $args) => expect($args['serviceName'])->toBe('rhoaws-portal')),
        ];
    }

    /**
     * A GetMetricData reply: task count and CPU per Nodes service (t0/c0 RHO,
     * t1/c1 platform, t2/c2 ops, t3/c3 portal), with the given points.
     *
     * @param  array<string, array<string, float>>  $points  query id => ISO time => value
     * @param  (Closure(array<string, mixed>): void)|null  $inspect
     */
    public static function nodeMetricReply(array $points, ?Closure $inspect = null): Closure
    {
        $results = [];

        foreach ($points as $id => $values) {
            $results[] = ['Id' => $id, 'Label' => $id, 'StatusCode' => 'Complete', 'Timestamps' => array_keys($values), 'Values' => array_values($values)];
        }

        return AwsFixtures::expect('GetMetricData', ['MetricDataResults' => $results], $inspect);
    }

    /**
     * @return array<string, array<string, float>>
     */
    public static function sampleNodeMetricPoints(): array
    {
        return [
            't0' => ['2026-11-26T11:00:00Z' => 2.0, '2026-11-26T11:30:00Z' => 4.0],
            'c0' => ['2026-11-26T11:00:00Z' => 35.5, '2026-11-26T11:59:00Z' => 61.25],
            't1' => ['2026-11-26T11:00:00Z' => 1.0],
            'c1' => ['2026-11-26T11:00:00Z' => 12.0],
            't2' => [],
            'c2' => [],
            't3' => [],
            'c3' => [],
        ];
    }

    /**
     * The rhoaws-cpu policy as DescribeScalingPolicies returns it.
     *
     * @return array<string, mixed>
     */
    public static function cpuPolicy(): array
    {
        return [
            'PolicyName' => 'rhoaws-cpu', 'PolicyType' => 'TargetTrackingScaling', 'ServiceNamespace' => 'ecs', 'ResourceId' => 'service/rhoaws/rhoaws', 'ScalableDimension' => 'ecs:service:DesiredCount',
            'TargetTrackingScalingConfiguration' => ['TargetValue' => 60.0, 'PredefinedMetricSpecification' => ['PredefinedMetricType' => 'ECSServiceAverageCPUUtilization'], 'ScaleOutCooldown' => 60, 'ScaleInCooldown' => 300],
        ];
    }

    /**
     * The rhoaws-requests policy as DescribeScalingPolicies returns it.
     *
     * @return array<string, mixed>
     */
    public static function requestsPolicy(): array
    {
        return [
            'PolicyName' => 'rhoaws-requests', 'PolicyType' => 'TargetTrackingScaling', 'ServiceNamespace' => 'ecs', 'ResourceId' => 'service/rhoaws/rhoaws', 'ScalableDimension' => 'ecs:service:DesiredCount',
            'TargetTrackingScalingConfiguration' => ['TargetValue' => 300.0, 'PredefinedMetricSpecification' => ['PredefinedMetricType' => 'ALBRequestCountPerTarget', 'ResourceLabel' => 'app/rhoaws/abc/targetgroup/rhoaws/def'], 'ScaleOutCooldown' => 60, 'ScaleInCooldown' => 300, 'DisableScaleIn' => false],
        ];
    }

    /**
     * Routes for the autoscaling reads: targets for rhoaws (2–8) and
     * rhoaws-platform (1–4), the rhoaws policies, each filtered as AWS does.
     *
     * @param  list<array<string, mixed>>  $extraPolicies
     * @return array<string, Closure(array<string, mixed>): array<string, mixed>>
     */
    public static function scalingRoutes(array $extraPolicies = []): array
    {
        $targets = [
            ['ServiceNamespace' => 'ecs', 'ResourceId' => 'service/rhoaws/rhoaws', 'ScalableDimension' => 'ecs:service:DesiredCount', 'MinCapacity' => 2, 'MaxCapacity' => 8],
            ['ServiceNamespace' => 'ecs', 'ResourceId' => 'service/rhoaws/rhoaws-platform', 'ScalableDimension' => 'ecs:service:DesiredCount', 'MinCapacity' => 1, 'MaxCapacity' => 4],
        ];
        $policies = [self::cpuPolicy(), self::requestsPolicy(), ...$extraPolicies];

        return [
            'DescribeScalableTargets' => fn (array $args): array => ['ScalableTargets' => array_values(array_filter($targets, fn (array $target): bool => in_array($target['ResourceId'], $args['ResourceIds'], true)))],
            'DescribeScalingPolicies' => fn (array $args): array => ['ScalingPolicies' => array_values(array_filter($policies, fn (array $policy): bool => ! isset($args['ResourceId']) || $policy['ResourceId'] === $args['ResourceId']))],
        ];
    }
}
