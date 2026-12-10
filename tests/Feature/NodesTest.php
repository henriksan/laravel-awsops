<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Ecs\EcsInventory;
use LaravelAwsOps\Ecs\NodeHistory;
use LaravelAwsOps\Ecs\NodeHistorySeries;
use LaravelAwsOps\Ecs\NodeRange;
use LaravelAwsOps\Ecs\ServiceScaling;
use LaravelAwsOps\Support\ReadOutcome;
use LaravelAwsOps\Support\ReadState;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;
use LaravelAwsOps\Tests\Support\AwsFixtures;
use LaravelAwsOps\Tests\Support\NodesFixtures;

beforeEach(fn () => $this->useTwoAwsApps());

it('lists the services with their tasks, health, revision and image digest', function (): void {
    $aws = $this->fakeAws(...NodesFixtures::bothServicesReplies());

    $outcome = (new EcsInventory($this->awsClients()))->services();

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($aws->count())->toBe(0);

    [$rho, $platform, $ops, $portal] = $outcome->data;

    expect($rho)
        ->key->toBe('rho')
        ->name->toBe('rhoaws')
        ->running->toBe(2)
        ->and($rho->primaryDeployment())
        ->revision->toBe('rhoaws:412')
        ->rolloutState->toBe('COMPLETED')
        ->and($rho->tasks)->toHaveCount(2)
        ->and($rho->tasks[0])
        ->id->toBe('aaa111')
        ->healthStatus->toBe('HEALTHY')
        ->revision->toBe('rhoaws:412')
        ->imageDigest->toBe(NodesFixtures::RhoDigest)
        ->privateIp->toBe('10.0.1.23')
        ->and($rho->tasks[1]->healthStatus)->toBe('UNHEALTHY')
        ->and($platform->tasks[0])
        ->revision->toBe('rhoaws-platform:87')
        ->imageDigest->toBe(NodesFixtures::PlatformDigest)
        ->and($ops)->key->toBe('platform-ops')->label->toBe('Platform ops')->tasks->toBe([])
        ->and($portal)->key->toBe('portal')->name->toBe('rhoaws-portal');
});

it('shows a service AWS does not know as missing, without asking for its tasks', function (): void {
    $aws = $this->fakeAws(
        AwsFixtures::expect('DescribeServices', ['services' => [AwsFixtures::service('rhoaws', 2, 2, 412)], 'failures' => [['arn' => 'rhoaws-platform', 'reason' => 'MISSING']]]),
        AwsFixtures::expect('ListTasks', ['taskArns' => []]),
    );

    $outcome = (new EcsInventory($this->awsClients()))->services();

    expect($outcome->data[1]->isMissing())->toBeTrue()
        ->and($outcome->data[0]->tasks)->toBe([])
        ->and($aws->count())->toBe(0)
        ->and($aws->getLastCommand()->getName())->toBe('ListTasks');
});

it('shows "not permitted" instead of failing when the task role lacks a right', function (string $command, array $before): void {
    $this->fakeAws(...[...$before, AwsFixtures::denied($command)]);

    $outcome = (new EcsInventory($this->awsClients()))->services();

    expect($outcome->state)->toBe(ReadState::NotPermitted)
        ->and($outcome->message)->toContain("ecs:{$command}");
})->with([
    'DescribeServices' => ['DescribeServices', []],
    'ListTasks' => ['ListTasks', [AwsFixtures::expect('DescribeServices', ['services' => [AwsFixtures::service('rhoaws', 2, 2, 412)]])]],
]);

it('shows "unavailable" for any other AWS failure', function (): void {
    $this->fakeAws(AwsFixtures::error('DescribeServices', 'ThrottlingException'));

    $outcome = (new EcsInventory($this->awsClients()))->services();

    expect($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toContain('ecs:DescribeServices failed: ThrottlingException.');
});

it('shows the last 20 service events with their times', function (): void {
    $service = AwsFixtures::service('rhoaws', 2, 2, 412);
    $service['events'] = array_map(fn (int $minutes): array => [
        'createdAt' => CarbonImmutable::parse('2026-11-26T10:00:00Z')->subMinutes($minutes)->toIso8601ZuluString(),
        'message' => sprintf('(service rhoaws) event number %02d.', $minutes),
    ], range(0, 24));

    $this->fakeAws(
        AwsFixtures::expect('DescribeServices', ['services' => [$service]]),
        AwsFixtures::expect('ListTasks', ['taskArns' => []]),
    );

    $events = (new EcsInventory($this->awsClients()))->services()->data[0]->events;

    expect($events)->toHaveCount(20)
        ->and($events[0]['message'])->toBe('(service rhoaws) event number 00.')
        ->and($events[0]['at']->format('Y-m-d H:i:s'))->toBe('2026-11-26 10:00:00')
        ->and($events[19]['message'])->toBe('(service rhoaws) event number 19.')
        ->and($events[19]['at']->format('Y-m-d H:i:s'))->toBe('2026-11-26 09:41:00');
});

it('reads task count and CPU of every Nodes service in one GetMetricData call', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-26T12:00:30Z'));

    $aws = $this->fakeAws(NodesFixtures::nodeMetricReply(NodesFixtures::sampleNodeMetricPoints(), function (array $args): void {
        $metrics = array_column(array_column($args['MetricDataQueries'], 'MetricStat'), 'Metric');

        expect($args['StartTime']->format(DATE_ATOM))->toBe('2026-11-26T11:00:00+00:00')
            ->and($args['MetricDataQueries'])->toHaveCount(8)
            ->and($args['MetricDataQueries'][0]['MetricStat'])->toBe([
                'Metric' => ['Namespace' => 'ECS/ContainerInsights', 'MetricName' => 'RunningTaskCount', 'Dimensions' => [
                    ['Name' => 'ClusterName', 'Value' => 'rhoaws'],
                    ['Name' => 'ServiceName', 'Value' => 'rhoaws'],
                ]],
                'Period' => 60,
                'Stat' => 'Maximum',
            ])
            ->and($metrics[1]['Namespace'])->toBe('AWS/ECS')
            ->and($metrics[1]['MetricName'])->toBe('CPUUtilization')
            ->and($args['MetricDataQueries'][1]['MetricStat']['Stat'])->toBe('Average')
            ->and(array_map(fn (array $metric): string => $metric['Dimensions'][1]['Value'], $metrics))
            ->toBe(['rhoaws', 'rhoaws', 'rhoaws-platform', 'rhoaws-platform', 'rhoaws-platform-ops', 'rhoaws-platform-ops', 'rhoaws-portal', 'rhoaws-portal']);
    }));

    $outcome = (new NodeHistory($this->awsClients()))->read(NodeRange::Hour);

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($aws->count())->toBe(0);

    $series = $outcome->data;

    expect($series)->toBeInstanceOf(NodeHistorySeries::class)
        ->and($series->buckets)->toHaveCount(61)
        ->and($series->buckets[0]->format('H:i'))->toBe('11:00')
        ->and($series->labels)->toBe(['rho' => 'RHO', 'platform' => 'Platform', 'platform-ops' => 'Platform ops', 'portal' => 'Portal'])
        ->and($series->tasks['rho'][0])->toBe(2.0)
        ->and($series->tasks['rho'][1])->toBeNull()
        ->and($series->tasks['rho'][30])->toBe(4.0)
        ->and($series->cpu['rho'][59])->toBe(61.25)
        ->and($series->tasks['portal'])->each->toBeNull()
        ->and($series->hasTaskCounts())->toBeTrue()
        ->and($series->hasCpu())->toBeTrue();
});

it('reads 5-minute points for 6 hours and 15-minute points for 24 hours', function (string $range, int $period, int $buckets): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-26T12:00:00Z'));
    $this->fakeAws(NodesFixtures::nodeMetricReply([], fn (array $args) => expect($args['MetricDataQueries'][0]['MetricStat']['Period'])->toBe($period)));

    expect((new NodeHistory($this->awsClients()))->read(NodeRange::from($range))->data->buckets)->toHaveCount($buckets);
})->with([
    '6h' => ['6h', 300, 72],
    '24h' => ['24h', 900, 96],
]);

it('shows "not permitted" or "unavailable" for the history', function (Closure $failure, ReadState $state, string $shown): void {
    $this->fakeAws($failure());

    $outcome = (new NodeHistory($this->awsClients()))->read(NodeRange::Hour);

    expect($outcome->state)->toBe($state)
        ->and($outcome->message)->toContain($shown);
})->with([
    'denied' => [fn () => AwsFixtures::denied('GetMetricData'), ReadState::NotPermitted, 'cloudwatch:GetMetricData'],
    'throttled' => [fn () => AwsFixtures::error('GetMetricData', 'ThrottlingException'), ReadState::Unavailable, 'cloudwatch:GetMetricData failed: ThrottlingException'],
]);

it('reads the cluster and services of the app it was built for', function (): void {
    $aws = $this->routeAws([
        'AssumeRole' => AwsFixtures::assumedRole(),
        'DescribeServices' => ['services' => []],
    ]);

    $outcome = (new EcsInventory($this->awsClients('shop')))->services();

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($aws->calls('DescribeServices'))->toHaveCount(1)
        ->and($aws->calls('DescribeServices')[0]['cluster'])->toBe('shop')
        ->and($aws->calls('DescribeServices')[0]['services'])->toBe(['shop-web', 'shop-worker'])
        ->and(array_map(fn ($status) => $status->key, $outcome->data))->toBe(['web', 'worker']);
});

it('lists a service\'s task ids across ListTasks pages', function (): void {
    $aws = $this->fakeAws(
        AwsFixtures::expect('ListTasks', [
            'taskArns' => ['arn:aws:ecs:eu-central-1:123456789012:task/rhoaws/aaa111', 'arn:aws:ecs:eu-central-1:123456789012:task/rhoaws/aaa222'],
            'nextToken' => 'page-2',
        ], fn (array $args) => expect($args)->toMatchArray(['cluster' => 'rhoaws', 'serviceName' => 'rhoaws'])),
        AwsFixtures::expect('ListTasks', [
            'taskArns' => ['arn:aws:ecs:eu-central-1:123456789012:task/rhoaws/aaa333'],
        ], fn (array $args) => expect($args)->toMatchArray(['cluster' => 'rhoaws', 'serviceName' => 'rhoaws', 'nextToken' => 'page-2'])),
    );

    $outcome = (new EcsInventory($this->awsClients()))->taskIds('rhoaws');

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($outcome->data)->toBe(['aaa111', 'aaa222', 'aaa333'])
        ->and($aws->count())->toBe(0);
});

it('reads nothing for an app without a cluster', function (Closure $read): void {
    $this->useAwsConfig(['region' => 'eu-central-1', 'apps' => ['solo' => [
        'services' => ['web' => ['service' => 'solo-web', 'container' => 'web']],
    ]]]);
    $aws = $this->fakeAws();

    $outcome = $read($this->awsClients('solo'));

    expect($outcome)->toBeInstanceOf(ReadOutcome::class)
        ->and($outcome->state)->toBe(ReadState::Unavailable)
        ->and($outcome->message)->toBe(EcsInventory::NoCluster)
        ->and($aws->count())->toBe(0)
        ->and($aws->getLastCommand())->toBeNull();
})->with([
    'inventory services' => [fn ($clients) => (new EcsInventory($clients))->services()],
    'inventory task ids' => [fn ($clients) => (new EcsInventory($clients))->taskIds('x')],
    'history' => [fn ($clients) => (new NodeHistory($clients))->read(NodeRange::Hour)],
    'scaling all' => [fn ($clients) => (new ServiceScaling($clients))->all()],
    'scaling for a service' => [fn ($clients) => (new ServiceScaling($clients))->forService('x')],
    'scaling last at max' => [fn ($clients) => (new ServiceScaling($clients))->lastAtMaxCapacity()],
]);

it('lists the configured services of an app', function (): void {
    $configured = EcsInventory::configured(app(AwsApps::class)->get('platform'));

    expect(array_keys($configured))->toBe(['rho', 'platform', 'platform-ops', 'portal'])
        ->and($configured['platform-ops'])->toBe(['label' => 'Platform ops', 'service' => 'rhoaws-platform-ops', 'container' => 'platform']);

    foreach ($configured as $service) {
        expect(array_keys($service))->toBe(['label', 'service', 'container']);
    }
});

it('knows the service the console runs on', function (): void {
    $apps = app(AwsApps::class);
    $platform = $apps->get('platform');
    $shop = $apps->get('shop');

    expect(EcsInventory::isSelf($platform, 'platform-ops'))->toBeTrue()
        ->and(EcsInventory::isSelf($platform, 'platform'))->toBeFalse()
        ->and(EcsInventory::isSelf($platform, 'nope'))->toBeFalse()
        ->and(EcsInventory::isSelf($shop, 'web'))->toBeFalse()
        ->and(EcsInventory::isSelf($shop, 'worker'))->toBeFalse();

    $withAlias = AwsAppsFixture::platform();
    $withAlias['services']['ops-alias'] = ['label' => 'Ops alias', 'service' => 'rhoaws-platform-ops', 'container' => 'platform'];
    $this->useAwsConfig(['region' => 'eu-central-1', 'apps' => ['platform' => $withAlias]]);

    expect(EcsInventory::isSelf(app(AwsApps::class)->get('platform'), 'ops-alias'))->toBeTrue();
});
