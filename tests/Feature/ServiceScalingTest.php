<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use LaravelAwsOps\Ecs\ScalableTarget;
use LaravelAwsOps\Ecs\ScalingPolicy;
use LaravelAwsOps\Ecs\ServiceScaling;
use LaravelAwsOps\Support\ReadState;
use LaravelAwsOps\Tests\Support\AwsFixtures;
use LaravelAwsOps\Tests\Support\NodesFixtures;

beforeEach(fn () => $this->useTwoAwsApps());

it('reads each scaled service\'s target and policies, keyed by service key', function (): void {
    $aws = $this->routeAws(NodesFixtures::scalingRoutes());

    $outcome = (new ServiceScaling($this->awsClients()))->all();

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and(array_keys($outcome->data))->toBe(['rho', 'platform']);

    $rho = $outcome->data['rho'];

    expect($rho)->toBeInstanceOf(ScalableTarget::class)
        ->resourceId->toBe('service/rhoaws/rhoaws')
        ->min->toBe(2)
        ->max->toBe(8)
        ->and(array_map(fn (ScalingPolicy $policy): string => $policy->name, $rho->policies))->toBe(['rhoaws-cpu', 'rhoaws-requests'])
        ->and($outcome->data['platform'])->min->toBe(1)->max->toBe(4)->policies->toBe([])
        ->and($aws->calls('DescribeScalableTargets'))->toHaveCount(1)
        ->and($aws->calls('DescribeScalableTargets')[0])->toMatchArray([
            'ServiceNamespace' => 'ecs',
            'ScalableDimension' => 'ecs:service:DesiredCount',
            'ResourceIds' => ['service/rhoaws/rhoaws', 'service/rhoaws/rhoaws-platform', 'service/rhoaws/rhoaws-platform-ops', 'service/rhoaws/rhoaws-portal'],
        ])
        ->and($aws->calls('DescribeScalingPolicies'))->toHaveCount(1)
        ->and($aws->calls('DescribeScalingPolicies')[0])->toMatchArray(['ServiceNamespace' => 'ecs'])
        ->and($aws->calls('DescribeScalingPolicies')[0])->not->toHaveKey('ResourceId')
        ->and($aws->calls('DescribeScalingPolicies')[0])->not->toHaveKey('ScalableDimension');
});

it('drops policies of another dimension', function (): void {
    $this->routeAws(NodesFixtures::scalingRoutes([[
        'PolicyName' => 'rhoaws-custom', 'PolicyType' => 'TargetTrackingScaling', 'ServiceNamespace' => 'ecs', 'ResourceId' => 'service/rhoaws/rhoaws',
        'ScalableDimension' => 'custom-resource:ResourceType:Property',
        'TargetTrackingScalingConfiguration' => ['TargetValue' => 10.0],
    ]]));

    $rho = (new ServiceScaling($this->awsClients()))->all()->data['rho'];

    expect(array_map(fn (ScalingPolicy $policy): string => $policy->name, $rho->policies))->toBe(['rhoaws-cpu', 'rhoaws-requests'])
        ->and($rho->policy('rhoaws-custom'))->toBeNull();
});

it('reads one service now, before a write', function (): void {
    $aws = $this->routeAws(NodesFixtures::scalingRoutes());

    $outcome = (new ServiceScaling($this->awsClients()))->forService('rhoaws');

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($outcome->data)->toBeInstanceOf(ScalableTarget::class)
        ->and($outcome->data->resourceId)->toBe('service/rhoaws/rhoaws')
        ->and($outcome->data->min)->toBe(2)
        ->and($outcome->data->max)->toBe(8)
        ->and($outcome->data->policies)->toHaveCount(2)
        ->and($aws->calls('DescribeScalableTargets')[0]['ResourceIds'])->toBe(['service/rhoaws/rhoaws'])
        ->and($aws->calls('DescribeScalingPolicies'))->toHaveCount(1)
        ->and($aws->calls('DescribeScalingPolicies')[0])->toMatchArray([
            'ServiceNamespace' => 'ecs',
            'ResourceId' => 'service/rhoaws/rhoaws',
            'ScalableDimension' => 'ecs:service:DesiredCount',
        ]);
});

it('says a service has no target', function (): void {
    $aws = $this->routeAws(NodesFixtures::scalingRoutes());

    $outcome = (new ServiceScaling($this->awsClients()))->forService('rhoaws-platform-ops');

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($outcome->data)->toBeNull()
        ->and($aws->calls('DescribeScalableTargets'))->toHaveCount(1)
        ->and($aws->calls('DescribeScalingPolicies'))->toBe([]);
});

it('finds the last time autoscaling was held at max', function (): void {
    $atMax = [['Code' => 'AlreadyAtMaxCapacity', 'MaxCapacity' => 8]];
    $activities = [
        ['ResourceId' => 'service/rhoaws/rhoaws', 'StartTime' => '2026-11-26T11:40:00Z', 'NotScaledReasons' => $atMax],
        ['ResourceId' => 'service/rhoaws/rhoaws-platform', 'StartTime' => '2026-11-26T11:50:00Z'],
        ['ResourceId' => 'service/rhoaws/rhoaws-portal', 'NotScaledReasons' => $atMax],
        ['ResourceId' => 'service/rhoaws/rhoaws', 'StartTime' => '2026-11-26T03:00:00Z', 'NotScaledReasons' => $atMax],
    ];
    // Filtered by ResourceId, as AWS does.
    $aws = $this->routeAws(['DescribeScalingActivities' => fn (array $args): array => ['ScalingActivities' => array_values(array_filter(
        $activities,
        fn (array $activity): bool => $activity['ResourceId'] === $args['ResourceId'],
    ))]]);

    $outcome = (new ServiceScaling($this->awsClients()))->lastAtMaxCapacity();

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and(array_keys($outcome->data))->toBe(['rho'])
        ->and($outcome->data['rho'])->toBeInstanceOf(CarbonImmutable::class)
        ->and($outcome->data['rho']->toIso8601ZuluString())->toBe('2026-11-26T11:40:00Z');
});

it('reads scaling activities per service, each by its ResourceId', function (): void {
    $atMax = [['Code' => 'AlreadyAtMaxCapacity']];
    // Another app's (and another cluster's) service at max; on an account-wide
    // page of 50 it could crowd out this app's own activities.
    $foreign = array_fill(0, 50, ['ResourceId' => 'service/shop/shop-web', 'StartTime' => '2026-11-26T11:55:00Z', 'NotScaledReasons' => $atMax]);
    $aws = $this->routeAws(['DescribeScalingActivities' => fn (array $args): array => ['ScalingActivities' => match ($args['ResourceId'] ?? null) {
        'service/rhoaws/rhoaws-platform' => [['ResourceId' => 'service/rhoaws/rhoaws-platform', 'StartTime' => '2026-11-26T10:00:00Z', 'NotScaledReasons' => $atMax]],
        // A reply that still carries another app's activity is ignored.
        'service/rhoaws/rhoaws' => [$foreign[0]],
        null => $foreign,
        default => [],
    }]]);

    $outcome = (new ServiceScaling($this->awsClients()))->lastAtMaxCapacity();

    $resourceIds = ['service/rhoaws/rhoaws', 'service/rhoaws/rhoaws-platform', 'service/rhoaws/rhoaws-platform-ops', 'service/rhoaws/rhoaws-portal'];

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and(array_keys($outcome->data))->toBe(['platform'])
        ->and($outcome->data['platform']->toIso8601ZuluString())->toBe('2026-11-26T10:00:00Z')
        ->and($aws->calls('DescribeScalingActivities'))->toBe(array_map(fn (string $resourceId): array => [
            'ServiceNamespace' => 'ecs',
            'ResourceId' => $resourceId,
            'ScalableDimension' => 'ecs:service:DesiredCount',
            'IncludeNotScaledActivities' => true,
            'MaxResults' => 50,
        ], $resourceIds));
});

it('shows "not permitted" when DescribeScalableTargets is refused', function (Closure $read): void {
    $aws = $this->routeAws(['DescribeScalableTargets' => AwsFixtures::denied('DescribeScalableTargets')]);

    $outcome = $read(new ServiceScaling($this->awsClients()));

    expect($outcome->state)->toBe(ReadState::NotPermitted)
        ->and($outcome->message)->toContain('Not permitted')
        ->and($outcome->message)->toContain('application-autoscaling:DescribeScalableTargets')
        ->and($aws->calls('DescribeScalingPolicies'))->toBe([]);
})->with([
    'all' => [fn (ServiceScaling $scaling) => $scaling->all()],
    'one service' => [fn (ServiceScaling $scaling) => $scaling->forService('rhoaws')],
]);

it('shows "unavailable" when DescribeScalableTargets is throttled', function (): void {
    $this->routeAws(['DescribeScalableTargets' => AwsFixtures::error('DescribeScalableTargets', 'ThrottlingException')]);

    $outcome = (new ServiceScaling($this->awsClients()))->all();

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toContain('application-autoscaling:DescribeScalableTargets failed: ThrottlingException.');
});

it('builds resource ids on the app\'s own cluster', function (): void {
    $aws = $this->routeAws([
        'AssumeRole' => AwsFixtures::assumedRole(),
        'DescribeScalableTargets' => ['ScalableTargets' => []],
        'DescribeScalingPolicies' => ['ScalingPolicies' => []],
    ]);

    $outcome = (new ServiceScaling($this->awsClients('shop')))->all();

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($outcome->data)->toBe([])
        ->and($aws->calls('DescribeScalableTargets')[0]['ResourceIds'])->toBe(['service/shop/shop-web', 'service/shop/shop-worker']);
});
