<?php

declare(strict_types=1);

use LaravelAwsOps\Ecs\ScalableTarget;
use LaravelAwsOps\Ecs\ScalingPolicy;
use LaravelAwsOps\Tests\Support\NodesFixtures;

it('parses a target tracking policy as DescribeScalingPolicies returns it', function (): void {
    $aws = NodesFixtures::cpuPolicy();
    $policy = ScalingPolicy::fromAws($aws);

    expect($policy)
        ->name->toBe('rhoaws-cpu')
        ->type->toBe('TargetTrackingScaling')
        ->configuration->toBe($aws['TargetTrackingScalingConfiguration'])
        ->and($policy->isTargetTracking())->toBeTrue()
        ->and($policy->metricType())->toBe('ECSServiceAverageCPUUtilization')
        ->and($policy->targetValue())->toBe(60.0)
        ->and($policy->scaleOutCooldown())->toBe(60)
        ->and($policy->scaleInCooldown())->toBe(300)
        ->and($policy->disablesScaleIn())->toBeFalse();
});

it('reads the ALB request-count policy', function (): void {
    $policy = ScalingPolicy::fromAws(NodesFixtures::requestsPolicy());

    expect($policy->metricType())->toBe('ALBRequestCountPerTarget')
        ->and($policy->targetValue())->toBe(300.0)
        ->and($policy->disablesScaleIn())->toBeFalse();
});

it('calls a customised metric "custom", and none null', function (): void {
    $custom = new ScalingPolicy('c', ScalingPolicy::TargetTracking, ['TargetValue' => 5, 'CustomizedMetricSpecification' => ['MetricName' => 'Depth']]);
    $none = new ScalingPolicy('n', ScalingPolicy::TargetTracking, ['TargetValue' => 5]);

    expect($custom->metricType())->toBe('custom')
        ->and($none->metricType())->toBeNull();
});

it('reads non-numeric values as unknown', function (): void {
    $policy = new ScalingPolicy('p', ScalingPolicy::TargetTracking, ['TargetValue' => 'abc', 'ScaleOutCooldown' => '120']);

    expect($policy->targetValue())->toBeNull()
        ->and($policy->scaleInCooldown())->toBeNull()
        ->and($policy->scaleOutCooldown())->toBe(120);
});

it('says when scale-in is disabled', function (): void {
    expect((new ScalingPolicy('p', ScalingPolicy::TargetTracking, ['TargetValue' => 1, 'DisableScaleIn' => true]))->disablesScaleIn())->toBeTrue()
        ->and((new ScalingPolicy('p', ScalingPolicy::TargetTracking, ['TargetValue' => 1]))->disablesScaleIn())->toBeFalse();
});

it('is target tracking only with a configuration', function (array $aws): void {
    expect(ScalingPolicy::fromAws($aws)->isTargetTracking())->toBeFalse();
})->with([
    'step scaling' => [['PolicyName' => 's', 'PolicyType' => 'StepScaling', 'TargetTrackingScalingConfiguration' => ['TargetValue' => 1.0]]],
    'no configuration' => [['PolicyName' => 't', 'PolicyType' => 'TargetTrackingScaling']],
]);

it('survives a malformed entry', function (): void {
    expect(ScalingPolicy::fromAws([]))
        ->name->toBe('')
        ->type->toBe('')
        ->configuration->toBe([])
        ->and(ScalingPolicy::fromAws(['PolicyName' => 'x', 'TargetTrackingScalingConfiguration' => 'x'])->configuration)->toBe([]);
});

it('names a service\'s scalable target and finds its policies', function (): void {
    $cpu = ScalingPolicy::fromAws(NodesFixtures::cpuPolicy());
    $target = new ScalableTarget('service/rhoaws/rhoaws', 2, 8, [$cpu, ScalingPolicy::fromAws(NodesFixtures::requestsPolicy())]);

    expect(ScalableTarget::resourceId('rhoaws', 'rhoaws-platform'))->toBe('service/rhoaws/rhoaws-platform')
        ->and($target->policy('rhoaws-cpu'))->toBe($cpu)
        ->and($target->policy('nope'))->toBeNull();
});
