<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use LaravelAwsOps\Database\AuroraInstance;
use LaravelAwsOps\Database\AuroraStatus;
use LaravelAwsOps\Metrics\CloudWatchMetrics;
use LaravelAwsOps\Metrics\MetricFormat;
use LaravelAwsOps\Metrics\MetricReading;
use LaravelAwsOps\Metrics\MetricSpec;
use LaravelAwsOps\Support\ReadState;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;
use LaravelAwsOps\Tests\Support\AwsFixtures;
use LaravelAwsOps\Tests\Support\MetricFixtures;

beforeEach(function (): void {
    $this->useTwoAwsApps();
});

it('reads the Aurora cluster, its instances and metrics', function (): void {
    $this->fakeAws(...[
        ...MetricFixtures::aurora(withReader: true),
        MetricFixtures::metricReply(['acu' => [2.5, 4.0], 'cpu' => [91.0, 40.0], 'connections' => [42.0], 'freeable_memory' => [1073741824.0], 'deadlocks' => [0.0], 'acu_utilization' => [12.0], 'replica_lag' => [15.0]], function (array $args): void {
            $queries = collect($args['MetricDataQueries'])->keyBy('Id');

            expect($queries->keys()->all())->toBe(['acu', 'acu_utilization', 'connections', 'cpu', 'freeable_memory', 'deadlocks', 'replica_lag'])
                ->and($queries['acu']['MetricStat']['Metric'])->toBe(['Namespace' => 'AWS/RDS', 'MetricName' => 'ServerlessDatabaseCapacity', 'Dimensions' => [['Name' => 'DBClusterIdentifier', 'Value' => 'rhoaws-aurora']]])
                ->and($queries['replica_lag']['MetricStat']['Metric']['Dimensions'])->toBe([['Name' => 'DBInstanceIdentifier', 'Value' => 'rhoaws-aurora-2']]);
        }),
    ]);

    $aurora = new AuroraStatus($this->awsClients('platform'));
    $cluster = $aurora->cluster();

    expect($cluster->state)->toBe(ReadState::Ok)
        ->and($cluster->data->identifier)->toBe('rhoaws-aurora')
        ->and($cluster->data->status)->toBe('available')
        ->and($cluster->data->engine)->toBe('aurora-postgresql')
        ->and($cluster->data->engineVersion)->toBe('17.4')
        ->and($cluster->data->minAcu)->toBe(0.5)
        ->and($cluster->data->maxAcu)->toBe(16.0)
        ->and($cluster->data->multiAz)->toBeFalse()
        ->and(array_map(fn (AuroraInstance $instance): array => [$instance->identifier, $instance->isWriter], $cluster->data->instances))
        ->toBe([['rhoaws-aurora-1', true], ['rhoaws-aurora-2', false]]);

    $metrics = $aurora->metrics($cluster->data);

    expect($metrics->state)->toBe(ReadState::Ok);

    $readings = collect($metrics->data)->keyBy(fn (MetricReading $reading): string => $reading->spec->id);

    expect($readings['acu']->latestFormatted())->toBe('2.5 ACU')
        ->and($readings['acu']->maxFormatted())->toBe('4 ACU')
        ->and($readings['cpu']->latestFormatted())->toBe('91 %')
        ->and($readings['cpu']->isWarning())->toBeTrue()
        ->and($readings['connections']->latestFormatted())->toBe('42')
        ->and($readings['freeable_memory']->latestFormatted())->toBe('1 GB')
        ->and($readings['replica_lag']->latestFormatted())->toBe('15 ms');
});

it('asks for no replica lag without a reader', function (): void {
    $this->fakeAws(...[
        ...MetricFixtures::aurora(),
        MetricFixtures::metricReply([], fn (array $args) => expect(collect($args['MetricDataQueries'])->pluck('Id'))->not->toContain('replica_lag')),
    ]);

    $aurora = new AuroraStatus($this->awsClients('platform'));
    $cluster = $aurora->cluster();

    expect($cluster->data->reader())->toBeNull()
        ->and($aurora->metrics($cluster->data)->data[0]->latest)->toBeNull();
});

it('shows a refused cluster read as not permitted, and the metrics still read', function (): void {
    $this->fakeAws(AwsFixtures::denied('DescribeDBClusters'), MetricFixtures::metricReply(['connections' => [7.0]]));

    $aurora = new AuroraStatus($this->awsClients('platform'));
    $cluster = $aurora->cluster();
    $metrics = $aurora->metrics(null);

    expect($cluster->state)->toBe(ReadState::NotPermitted)
        ->and($cluster->message)->toContain('rds:DescribeDBClusters')
        ->and($metrics->state)->toBe(ReadState::Ok)
        ->and(collect($metrics->data)->firstWhere(fn (MetricReading $reading): bool => $reading->spec->id === 'connections')->latest)->toBe(7.0);

    $this->fakeAws(...[...MetricFixtures::aurora(), AwsFixtures::denied('GetMetricData')]);

    $aurora = new AuroraStatus($this->awsClients('platform'));
    $cluster = $aurora->cluster();
    $metrics = $aurora->metrics($cluster->data);

    expect($cluster->state)->toBe(ReadState::Ok)
        ->and(array_map(fn (AuroraInstance $instance): string => $instance->identifier, $cluster->data->instances))->toContain('rhoaws-aurora-1')
        ->and($metrics->state)->toBe(ReadState::NotPermitted)
        ->and($metrics->message)->toContain('cloudwatch:GetMetricData');
});

it('reads nothing without an Aurora cluster', function (): void {
    $platform = AwsAppsFixture::platform();
    unset($platform['aurora_cluster']);
    $this->useAwsConfig(['region' => 'eu-central-1', 'apps' => ['platform' => $platform]]);
    $router = $this->routeAws([]);

    $aurora = new AuroraStatus($this->awsClients('platform'));
    $cluster = $aurora->cluster();
    $metrics = $aurora->metrics();

    expect($cluster->state)->toBe(ReadState::Unavailable)
        ->and($cluster->message)->toBe(AuroraStatus::NoCluster)
        ->and($metrics->state)->toBe(ReadState::Unavailable)
        ->and($metrics->message)->toBe(AuroraStatus::NoCluster)
        ->and($router->sent)->toBe([]);
});

it("reads the shop's cluster with the shop's identifier", function (): void {
    $router = $this->routeAws([
        'AssumeRole' => AwsFixtures::assumedRole(),
        'DescribeDBClusters' => fn (array $args): array => ['DBClusters' => [[
            'DBClusterIdentifier' => $args['DBClusterIdentifier'],
            'Status' => 'available',
            'Engine' => 'aurora-postgresql',
            'EngineVersion' => '17.4',
            'DBClusterMembers' => [['DBInstanceIdentifier' => 'shop-aurora-1', 'IsClusterWriter' => true], ['DBInstanceIdentifier' => 'shop-aurora-2', 'IsClusterWriter' => false]],
        ]]],
        'DescribeDBInstances' => fn (array $args): array => ['DBInstances' => [['DBInstanceIdentifier' => $args['DBInstanceIdentifier'], 'DBInstanceStatus' => 'available']]],
        'GetMetricData' => ['MetricDataResults' => []],
    ]);

    $aurora = new AuroraStatus($this->awsClients('shop'));
    $cluster = $aurora->cluster();
    $metrics = $aurora->metrics($cluster->data);

    $dimensions = collect($router->calls('GetMetricData')[0]['MetricDataQueries'])
        ->map(fn (array $query): array => $query['MetricStat']['Metric']['Dimensions'][0])
        ->keyBy('Name')->map(fn (array $dimension): string => $dimension['Value']);

    expect($cluster->data->identifier)->toBe('shop-aurora')
        ->and($metrics->state)->toBe(ReadState::Ok)
        ->and($router->calls('DescribeDBClusters'))->toBe([['DBClusterIdentifier' => 'shop-aurora']])
        ->and(array_column($router->calls('DescribeDBInstances'), 'DBInstanceIdentifier'))->toBe(['shop-aurora-1', 'shop-aurora-2'])
        ->and($dimensions->all())->toBe(['DBClusterIdentifier' => 'shop-aurora', 'DBInstanceIdentifier' => 'shop-aurora-2'])
        ->and(json_encode($router->sent))->not->toContain('rhoaws');
});

it('reads nothing without metric specs', function (): void {
    $handler = $this->fakeAws();

    $outcome = (new CloudWatchMetrics($this->awsClients('platform')))->read([]);

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($outcome->data)->toBe([])
        ->and($handler->getLastCommand())->toBeNull();
});

it('sends one GetMetricData over the last hour', function (): void {
    $now = CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC');
    $this->travelTo($now);

    $handler = $this->fakeAws(MetricFixtures::metricReply(['cpu' => [55.0, 70.0, 20.0]], function (array $args) use ($now): void {
        expect(CarbonImmutable::instance($args['StartTime'])->equalTo($now->subMinutes(60)))->toBeTrue()
            ->and(CarbonImmutable::instance($args['EndTime'])->equalTo($now))->toBeTrue()
            ->and($args['ScanBy'])->toBe('TimestampDescending')
            ->and(array_map(fn (array $query): array => [$query['Id'], $query['MetricStat']['Period'], $query['MetricStat']['Stat']], $args['MetricDataQueries']))
            ->toBe([['cpu', 300, 'Average'], ['memory', 300, 'Maximum']]);
    }));

    $outcome = (new CloudWatchMetrics($this->awsClients('platform')))->read([
        new MetricSpec('cpu', 'CPU', 'AWS/ECS', 'CPUUtilization', ['ClusterName' => 'rhoaws'], format: MetricFormat::Percent),
        new MetricSpec('memory', 'Memory', 'AWS/ECS', 'MemoryUtilization', ['ClusterName' => 'rhoaws'], 'Maximum', MetricFormat::Percent),
    ]);

    expect($outcome->state)->toBe(ReadState::Ok)
        ->and($handler->count())->toBe(0);

    [$cpu, $memory] = $outcome->data;

    expect($cpu->latest)->toBe(55.0)
        ->and($cpu->max)->toBe(70.0)
        ->and($cpu->at?->equalTo($now))->toBeTrue()
        ->and($memory->latest)->toBeNull()
        ->and($memory->max)->toBeNull()
        ->and($memory->at)->toBeNull();
});
