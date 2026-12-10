<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use LaravelAwsOps\Aws\AwsApp;
use LaravelAwsOps\Ecs\EcsInventory;
use LaravelAwsOps\Ecs\HealthLevel;
use LaravelAwsOps\Ecs\NodeHealth;
use LaravelAwsOps\Ecs\NodeHealthReport;
use LaravelAwsOps\Ecs\TaskHealth;
use LaravelAwsOps\Ecs\TaskStatus;
use LaravelAwsOps\Ecs\TaskUsage;
use LaravelAwsOps\Support\ReadState;
use LaravelAwsOps\Tests\Support\AwsFixtures;
use LaravelAwsOps\Tests\Support\NodeHealthFixtures;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00:30', 'UTC'));
    $this->useAwsConfig(NodeHealthFixtures::awsConfig());
});

it('turns the Container Insights rows into usage per task: percentages, now, average and max', function (): void {
    $usage = NodeHealth::usageFromRows(array_map(
        fn (array $row): array => array_column($row, 'value', 'field'),
        [...NodeHealthFixtures::rows(), [['field' => 'TaskId', 'value' => ''], ['field' => 'minute', 'value' => '2026-11-29 11:59:00.000']], NodeHealthFixtures::row('zero', '11:59', 10, 10, cpuReserved: 0, memoryReserved: 0)],
    ));

    expect($usage)->toHaveKeys(['aaa111', 'aaa222', 'gone999', 'zero'])->not->toHaveKey('');

    $busy = $usage['aaa111'];

    expect(array_keys($busy->minutes))->toBe([
        CarbonImmutable::parse('2026-11-29 11:57:00', 'UTC')->getTimestamp(),
        CarbonImmutable::parse('2026-11-29 11:58:00', 'UTC')->getTimestamp(),
        CarbonImmutable::parse('2026-11-29 11:59:00', 'UTC')->getTimestamp(),
    ])
        ->and($busy->latestAt()->format('H:i'))->toBe('11:59')
        ->and($busy->cpuNow())->toEqualWithDelta(95.0, 0.001)
        ->and($busy->cpuAverage())->toEqualWithDelta((50 + 97.65625 + 95) / 3, 0.001)
        ->and($busy->cpuMax())->toEqualWithDelta(97.65625, 0.001)
        ->and($busy->memoryNow())->toEqualWithDelta(50.0, 0.001)
        ->and($busy->memoryMax())->toEqualWithDelta(50.0, 0.001)
        ->and($busy->cpuSeries())->toBe([50.0, 97.7, 95.0])
        ->and($busy->minuteLabels())->toBe(['11:57', '11:58', '11:59'])
        ->and($usage['aaa222']->memoryNow())->toEqualWithDelta(78.125, 0.001)
        ->and($usage['zero']->cpuNow())->toBeNull()
        ->and($usage['zero']->cpuAverage())->toBeNull();
});

it('computes a percentage only with both figures and something reserved', function (?float $used, ?float $reserved, ?float $percent): void {
    expect(TaskUsage::percent($used, $reserved))->toBe($percent);
})->with([
    'half' => [512.0, 1024.0, 50.0],
    'over' => [2048.0, 1024.0, 200.0],
    'nothing reserved' => [10.0, 0.0, null],
    'no reading' => [null, 1024.0, null],
]);

it('colours a task red from 90 %, amber from 75 %', function (?float $percent, HealthLevel $level, string $color): void {
    expect(HealthLevel::fromPercent($percent))->toBe($level)
        ->and($level->color())->toBe($color);
})->with([
    [null, HealthLevel::Unknown, 'gray'],
    [0.0, HealthLevel::Ok, 'success'],
    [74.99, HealthLevel::Ok, 'success'],
    [75.0, HealthLevel::Warning, 'warning'],
    [89.99, HealthLevel::Warning, 'warning'],
    [90.0, HealthLevel::Critical, 'danger'],
    [140.0, HealthLevel::Critical, 'danger'],
]);

it('rates a task by the worse of CPU and memory now', function (): void {
    expect(HealthLevel::worst(HealthLevel::Ok, HealthLevel::Warning))->toBe(HealthLevel::Warning)
        ->and(HealthLevel::worst(HealthLevel::Unknown, HealthLevel::Ok))->toBe(HealthLevel::Ok)
        ->and(HealthLevel::worst(HealthLevel::Unknown))->toBe(HealthLevel::Unknown)
        ->and(HealthLevel::worst())->toBe(HealthLevel::Unknown);
});

it('shows the uptime since the task started', function (string $startedAt, string $uptime): void {
    $task = new TaskHealth(new TaskStatus('a3f9c1d2e4b5a697', 'arn', 'RUNNING', 'RUNNING', 'HEALTHY', 'rhoaws:1', null, null, null, null, CarbonImmutable::parse($startedAt), false), null);

    expect($task->uptime(CarbonImmutable::parse('2026-11-29 12:00:30', 'UTC')))->toBe($uptime)
        ->and($task->shortId())->toBe('a3f9c1d2');
})->with([
    ['2026-11-29 11:48:00', '12 m'],
    ['2026-11-29 11:59:59', '0 m'],
    ['2026-11-29 09:55:00', '2 h 5 m'],
    ['2026-11-24 08:01:00', '5 d 3 h'],
]);

it('shows the task size in vCPU and GB', function (?string $cpu, ?string $memory, ?string $size): void {
    $task = new TaskStatus('t', 'arn', 'RUNNING', 'RUNNING', 'HEALTHY', null, null, null, null, null, null, false, $cpu, $memory);

    expect($task->size())->toBe($size);
})->with([
    ['1024', '2048', '1 vCPU / 2 GB'],
    ['256', '512', '0.25 vCPU / 512 MB'],
    ['4096', '12288', '4 vCPU / 12 GB'],
    [null, '2048', null],
]);

it('reads the tasks, their usage, the ALB traffic and the autoscaling into one report', function (): void {
    $router = $this->routeAws(NodeHealthFixtures::routes());

    $outcome = (new NodeHealth($this->awsClients(), fn (int $microseconds) => null))->read();

    expect($outcome->state)->toBe(ReadState::Ok);

    /** @var NodeHealthReport $report */
    $report = $outcome->data;
    [$rho, $platform, $ops, $portal] = $report->services;

    expect($report->usageProblem)->toBeNull()
        ->and($report->trafficProblem)->toBeNull()
        ->and($report->scalingProblem)->toBeNull()
        ->and($report->at->toIso8601String())->toBe('2026-11-29T12:00:30+00:00')
        ->and($report->loadBalancer5xx)->toBe(3.0)
        ->and($report->taskCount())->toBe(3)
        ->and($rho->key)->toBe('rho')
        ->and($rho->atMaxCapacity())->toBeTrue()
        ->and($rho->lastAtMaxCapacity?->toIso8601String())->toBe('2026-11-29T11:40:00+00:00')
        ->and($rho->traffic->requestsPerMinute())->toBe(100.0)
        ->and($rho->traffic->p95Seconds)->toBe(0.25)
        ->and($rho->traffic->target5xx)->toBe(12.0)
        ->and($rho->level())->toBe(HealthLevel::Critical)
        ->and($rho->tasks[0]->task->id)->toBe('aaa111')
        ->and($rho->tasks[0]->level())->toBe(HealthLevel::Critical)
        ->and($rho->tasks[1]->level())->toBe(HealthLevel::Warning)
        ->and($rho->tasks[0]->task->size())->toBe('1 vCPU / 2 GB')
        ->and($platform->atMaxCapacity())->toBeFalse()
        ->and($platform->max)->toBe(4)
        ->and($platform->lastAtMaxCapacity)->toBeNull()
        ->and($platform->traffic->requests)->toBe(600.0)
        ->and($platform->traffic->p95Seconds)->toBeNull()
        ->and($platform->traffic->target5xx)->toBe(0.0)
        ->and($platform->tasks[0]->usage)->toBeNull()
        ->and($platform->tasks[0]->level())->toBe(HealthLevel::Unknown)
        ->and($ops->max)->toBeNull()
        ->and($ops->traffic)->toBeNull()
        ->and($portal->tasks)->toBe([]);

    $query = $router->calls('StartQuery')[0];

    expect($query['logGroupNames'])->toBe(['/aws/ecs/containerinsights/rhoaws/performance'])
        ->and($query['queryString'])->toBe(NodeHealth::Query)
        ->and($query['queryString'])->toContain('filter Type = "Task"')
        ->and($query['endTime'] - $query['startTime'])->toBe(3600)
        ->and($query['limit'])->toBe(10_000);

    $metrics = $router->calls('GetMetricData')[0];
    $byId = array_column($metrics['MetricDataQueries'], null, 'Id');

    expect(array_keys($byId))->toBe(['elb', 'r0', 'p0', 'a0', 'e0', 'r1', 'p1', 'a1', 'e1'])
        ->and($byId['elb']['MetricStat']['Metric']['Dimensions'])->toBe([['Name' => 'LoadBalancer', 'Value' => NodeHealthFixtures::Alb]])
        ->and($byId['p0']['MetricStat']['Stat'])->toBe('p95')
        ->and($byId['p0']['MetricStat']['Period'])->toBe(3600)
        ->and($byId['r1']['MetricStat']['Metric']['Dimensions'])->toBe([['Name' => 'LoadBalancer', 'Value' => NodeHealthFixtures::Alb], ['Name' => 'TargetGroup', 'Value' => NodeHealthFixtures::PlatformTg]])
        ->and(CarbonImmutable::parse($metrics['EndTime'])->toIso8601String())->toBe('2026-11-29T12:00:00+00:00')
        ->and(CarbonImmutable::parse($metrics['StartTime'])->toIso8601String())->toBe('2026-11-29T11:00:00+00:00')
        ->and($router->calls('DescribeScalingActivities')[0])->toMatchArray(['ServiceNamespace' => 'ecs', 'IncludeNotScaledActivities' => true]);
});

it('takes the target group of a service from ECS', function (): void {
    expect(EcsInventory::targetGroupSuffix('arn:aws:elasticloadbalancing:eu-central-1:123456789012:'.NodeHealthFixtures::RhoTg))->toBe(NodeHealthFixtures::RhoTg)
        ->and(EcsInventory::targetGroupSuffix(null))->toBeNull()
        ->and(EcsInventory::targetGroupSuffix('arn:aws:something-else'))->toBeNull();
});

it('does not keep a failed ECS read, and runs no other read after one', function (): void {
    $router = $this->routeAws(NodeHealthFixtures::routes(['DescribeServices' => AwsFixtures::denied('DescribeServices')]));
    $clients = $this->awsClients();

    $outcome = (new NodeHealth($clients, fn (int $microseconds) => null))->cached();

    expect($outcome->state)->toBe(ReadState::NotPermitted)
        ->and(Cache::has(NodeHealth::cacheKey($clients->app)))->toBeFalse()
        ->and($router->calls('StartQuery'))->toBe([]);
});

it('keeps the report for a minute for everyone, then reads it again', function (): void {
    $router = $this->routeAws(NodeHealthFixtures::routes());
    $clients = $this->awsClients();

    (new NodeHealth($clients, fn (int $microseconds) => null))->cached();
    (new NodeHealth($clients, fn (int $microseconds) => null))->cached();

    expect($router->calls('StartQuery'))->toHaveCount(1)
        ->and($router->calls('GetMetricData'))->toHaveCount(1)
        ->and(Cache::get(NodeHealth::cacheKey($clients->app)))->toBeInstanceOf(NodeHealthReport::class);

    $this->travel(61)->seconds();
    (new NodeHealth($clients, fn (int $microseconds) => null))->cached();

    expect($router->calls('StartQuery'))->toHaveCount(2);
});

it('still reports the tasks and traffic when Logs Insights is refused', function (): void {
    $this->routeAws(NodeHealthFixtures::routes(['StartQuery' => AwsFixtures::denied('StartQuery')]));

    $outcome = (new NodeHealth($this->awsClients(), fn (int $microseconds) => null))->read();

    expect($outcome->state)->toBe(ReadState::Ok);

    /** @var NodeHealthReport $report */
    $report = $outcome->data;
    [$rho] = $report->services;

    expect($report->usageProblem->state)->toBe(ReadState::NotPermitted)
        ->and($report->usageProblem->message)->toContain('logs:StartQuery')
        ->and($report->trafficProblem)->toBeNull()
        ->and($rho->traffic->p95Seconds)->toBe(0.25)
        ->and($rho->tasks[0]->task->id)->toBe('aaa111')
        ->and($rho->atMaxCapacity())->toBeTrue()
        ->and($report->hasNoUsage())->toBeFalse();
});

it('reports no usage when Container Insights has no records yet', function (): void {
    $this->routeAws(NodeHealthFixtures::routes(rows: []));

    /** @var NodeHealthReport $report */
    $report = (new NodeHealth($this->awsClients(), fn (int $microseconds) => null))->read()->data;

    expect($report->usageProblem)->toBeNull()
        ->and($report->hasNoUsage())->toBeTrue()
        ->and($report->taskCount())->toBe(3);

    foreach ($report->services as $service) {
        foreach ($service->tasks as $task) {
            expect($task->usage)->toBeNull()
                ->and($task->level())->toBe(HealthLevel::Unknown);
        }
    }
});

it('says the ALB is not configured instead of reading its metrics', function (): void {
    $this->useAwsConfig(NodeHealthFixtures::awsConfig(loadBalancer: null));
    $router = $this->routeAws(NodeHealthFixtures::routes());

    /** @var NodeHealthReport $report */
    $report = (new NodeHealth($this->awsClients(), fn (int $microseconds) => null))->read()->data;

    expect($report->trafficProblem->state)->toBe(ReadState::Unavailable)
        ->and($report->trafficProblem->message)->toContain('No ALB configured')
        ->and($report->trafficProblem->message)->toContain('ops.aws.apps.platform.node_health.load_balancer')
        ->and($report->trafficProblem->message)->not->toContain('INFRA_OPS')
        ->and($report->loadBalancer5xx)->toBeNull()
        ->and($router->calls('GetMetricData'))->toBe([])
        ->and($report->services[0]->tasks[0]->usage)->not->toBeNull()
        ->and($report->services[0]->tasks[0]->level())->toBe(HealthLevel::Critical);
});

it('reports refused traffic and scaling activities on their own', function (): void {
    $this->routeAws(NodeHealthFixtures::routes([
        'GetMetricData' => AwsFixtures::denied('GetMetricData'),
        'DescribeScalingActivities' => AwsFixtures::denied('DescribeScalingActivities'),
    ]));

    /** @var NodeHealthReport $report */
    $report = (new NodeHealth($this->awsClients(), fn (int $microseconds) => null))->read()->data;
    [$rho] = $report->services;

    expect($report->trafficProblem->message)->toContain('cloudwatch:GetMetricData')
        ->and($report->scalingProblem->message)->toContain('application-autoscaling:DescribeScalingActivities')
        ->and($report->usageProblem)->toBeNull()
        ->and($rho->tasks[0]->usage->cpuNow())->toEqualWithDelta(95.0, 0.001)
        ->and($rho->atMaxCapacity())->toBeTrue()
        ->and($rho->lastAtMaxCapacity)->toBeNull();
});

it('reads the configured Container Insights group', function (): void {
    $this->useAwsConfig(NodeHealthFixtures::awsConfig(logGroup: '/custom/perf'));
    $router = $this->routeAws(NodeHealthFixtures::routes());

    (new NodeHealth($this->awsClients(), fn (int $microseconds) => null))->read();

    expect($router->calls('StartQuery')[0]['logGroupNames'])->toBe(['/custom/perf'])
        ->and(NodeHealth::logGroup($this->awsClients('shop')->app))->toBe('/aws/ecs/containerinsights/shop/performance')
        ->and(NodeHealth::logGroup(AwsApp::fromArray('solo', 'eu-central-1', [])))->toBeNull();
});

it('keeps each app\'s report under its own key', function (): void {
    $this->routeAws(NodeHealthFixtures::routes());
    $platform = $this->awsClients();
    $shopApp = $this->awsClients('shop')->app;

    expect(NodeHealth::cacheKey($platform->app))->toBe('ops:node-health:platform')
        ->and(NodeHealth::cacheKey($platform->app))->not->toBe(NodeHealth::cacheKey($shopApp));

    $platformOutcome = (new NodeHealth($platform, fn (int $microseconds) => null))->read();

    expect(Cache::has(NodeHealth::cacheKey($platform->app)))->toBeTrue()
        ->and(Cache::has(NodeHealth::cacheKey($shopApp)))->toBeFalse();

    $this->useAwsConfig(NodeHealthFixtures::awsConfig());
    $router = $this->routeAws([
        'AssumeRole' => AwsFixtures::assumedRole(),
        'DescribeServices' => AwsFixtures::denied('DescribeServices'),
    ]);

    $shopOutcome = (new NodeHealth($this->awsClients('shop'), fn (int $microseconds) => null))->cached();

    expect($shopOutcome->state)->toBe(ReadState::NotPermitted)
        ->and($shopOutcome->data)->not->toBe($platformOutcome->data)
        ->and($router->calls('DescribeServices')[0]['cluster'])->toBe('shop')
        ->and(Cache::has(NodeHealth::cacheKey($shopApp)))->toBeFalse();
});
