<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use LaravelAwsOps\Alarms\Alarm;
use LaravelAwsOps\Alarms\AlarmHistoryItem;
use LaravelAwsOps\Alarms\CloudWatchAlarms;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Cache\ValkeyStatus;
use LaravelAwsOps\Costs\CostExplorer;
use LaravelAwsOps\Costs\MonthlyCosts;
use LaravelAwsOps\Ecs\NodeHealth;
use LaravelAwsOps\Ecs\NodeHealthReport;
use LaravelAwsOps\Ecs\ScalableTarget;
use LaravelAwsOps\Ecs\ScalingPolicy;
use LaravelAwsOps\Ecs\ServiceStatus;
use LaravelAwsOps\Logs\LiveTail;
use LaravelAwsOps\Queues\QueueDepth;
use LaravelAwsOps\Queues\QueueDepths;
use LaravelAwsOps\Support\ReadOutcome;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;
use LaravelAwsOps\Tests\Support\AwsRouter;
use LaravelAwsOps\Tests\Support\IsolationFixtures;

/*
 * Two routers, one per app: routeAws() binds a new client factory, and
 * awsClients() builds the app's clients from the factory bound now. So each
 * app's clients are built right after its own routeAws(), and every request
 * an app sends lands on its own router.
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-26 12:00:00', 'UTC'));
    $this->useAwsConfig(AwsAppsFixture::isolated());

    $this->redis = [];

    foreach (['default', 'queue', 'shop-queue', 'shop-cache'] as $connection) {
        $this->redis[$connection] = $this->fakeRedisConnection($connection);
    }

    $this->sleep = function (int $microseconds): void {};
});

it('each app reads with its own clients and only its own identifiers', function (): void {
    $platformRouter = $this->routeAws(IsolationFixtures::routes());
    $platform = $this->awsClients('platform');
    $shopRouter = $this->routeAws(IsolationFixtures::routes());
    $shop = $this->awsClients('shop');

    $reads = [
        'platform' => IsolationFixtures::readEverything($platform, $this->sleep),
        'shop' => IsolationFixtures::readEverything($shop, $this->sleep),
    ];

    // Every read succeeded, so the checks below cover every request a collector sends.
    foreach ($reads as $id => $read) {
        foreach ($read as $name => $outcome) {
            if ($outcome instanceof ReadOutcome) {
                expect($outcome->isOk())->toBeTrue("{$id} {$name}: {$outcome->message}");
            }
        }

        expect($read['liveTail']->notices)->toBe([])
            ->and($read['liveTail']->lines)->not->toBeEmpty()
            ->and($read['costs']->report)->not->toBeNull()
            ->and($read['nodeHealth']->data->usageProblem)->toBeNull()
            ->and($read['nodeHealth']->data->trafficProblem)->toBeNull()
            ->and($read['nodeHealth']->data->scalingProblem)->toBeNull();
    }

    $strings = fn (AwsRouter $router): array => array_merge(...array_map(fn (array $sent): array => IsolationFixtures::strings($sent['args']), $router->sent));

    expect($platformRouter->sent)->not->toBeEmpty()
        ->and($shopRouter->sent)->not->toBeEmpty();

    foreach ($strings($platformRouter) as $value) {
        expect(str_contains($value, IsolationFixtures::ShopMarker))->toBeFalse("platform sent {$value}");
    }

    foreach ($strings($shopRouter) as $value) {
        foreach (IsolationFixtures::PlatformMarkers as $marker) {
            expect(str_contains($value, $marker))->toBeFalse("shop sent {$value}");
        }
    }

    // Services and clusters.
    expect(array_unique(array_column($platformRouter->calls('DescribeServices'), 'cluster')))->toBe(['rhoaws'])
        ->and(array_unique(array_column($shopRouter->calls('DescribeServices'), 'cluster')))->toBe(['shop']);

    // Log groups: each app's services' groups and its Container Insights group.
    foreach (['platform' => $platformRouter, 'shop' => $shopRouter] as $id => $router) {
        $app = app(AwsApps::class)->get($id);
        $allowed = [...array_column(LiveTail::sources($app), 'log_group'), NodeHealth::logGroup($app)];
        $groups = [
            ...array_merge(...array_column($router->calls('StartQuery'), 'logGroupNames')),
            ...array_column($router->calls('FilterLogEvents'), 'logGroupName'),
        ];

        expect($groups)->not->toBeEmpty()
            ->and(array_diff($groups, $allowed))->toBe([]);
    }

    // Alarm prefixes.
    expect(array_column($platformRouter->calls('DescribeAlarms'), 'AlarmNamePrefix'))->toBe(['rhoaws-ops-'])
        ->and(array_column($shopRouter->calls('DescribeAlarms'), 'AlarmNamePrefix'))->toBe(['shop-ops-', 'shop-db-']);

    // Data stores.
    expect(array_unique(array_column($platformRouter->calls('DescribeDBClusters'), 'DBClusterIdentifier')))->toBe(['rhoaws-aurora'])
        ->and(array_unique(array_column($shopRouter->calls('DescribeDBClusters'), 'DBClusterIdentifier')))->toBe(['shop-aurora'])
        ->and(array_unique(array_column($platformRouter->calls('DescribeReplicationGroups'), 'ReplicationGroupId')))->toBe(['rhoaws-redis'])
        ->and(array_unique(array_column($shopRouter->calls('DescribeReplicationGroups'), 'ReplicationGroupId')))->toBe(['shop-redis']);

    // Every metric dimension value names the app's own resource.
    foreach (['rhoaws' => $platformRouter, 'shop' => $shopRouter] as $marker => $router) {
        $values = [];

        foreach ($router->calls('GetMetricData') as $call) {
            foreach ($call['MetricDataQueries'] as $query) {
                array_push($values, ...array_column($query['MetricStat']['Metric']['Dimensions'], 'Value'));
            }
        }

        expect($values)->not->toBeEmpty();

        foreach ($values as $value) {
            expect($value)->toContain($marker);
        }
    }

    // Cost Explorer: each app's own tag filter on every request.
    foreach (['platform' => $platformRouter, 'shop' => $shopRouter] as $tag => $router) {
        $calls = [...$router->calls('GetCostAndUsage'), ...$router->calls('GetCostForecast')];

        expect($calls)->toHaveCount(4);

        foreach ($calls as $call) {
            expect($call['Filter']['Tags']['Key'])->toBe('Project')
                ->and($call['Filter']['Tags']['Values'])->toBe([$tag]);
        }
    }

    // Credentials: only shop assumes its role, once.
    expect($platformRouter->calls('AssumeRole'))->toBe([])
        ->and($shopRouter->calls('AssumeRole'))->toHaveCount(1)
        ->and($shopRouter->calls('AssumeRole')[0]['RoleSessionName'])->toBe('laravel-awsops-shop')
        ->and($shopRouter->calls('AssumeRole')[0]['RoleArn'])->toBe('arn:aws:iam::111111111111:role/shop-ops-read');
});

it('keeps each app\'s results to its own resources when an account-wide read returns both', function (): void {
    $this->routeAws(IsolationFixtures::routes());
    $platform = IsolationFixtures::readEverything($this->awsClients('platform'), $this->sleep);
    $this->routeAws(IsolationFixtures::routes());
    $shop = IsolationFixtures::readEverything($this->awsClients('shop'), $this->sleep);

    $names = function (ReadOutcome $history): array {
        $names = array_map(fn (AlarmHistoryItem $item): string => $item->alarmName, $history->data);
        sort($names);

        return $names;
    };

    expect($names($platform['history']))->toBe(['rhoaws-ops-a'])
        ->and($names($shop['history']))->toBe(['shop-db-c', 'shop-ops-b']);

    expect(array_keys($platform['atMax']->data))->toBe(['rho'])
        ->and(array_keys($shop['atMax']->data))->toBe(['web']);

    foreach (['rhoaws' => $platform, 'shop' => $shop] as $cluster => $read) {
        expect($read['scaling']->isOk())->toBeTrue()
            ->and($read['scaling']->data)->not->toBeEmpty();

        foreach ($read['scaling']->data as $target) {
            /** @var ScalableTarget $target */
            expect($target->resourceId)->toStartWith("service/{$cluster}/");

            foreach ($target->policies as $policy) {
                /** @var ScalingPolicy $policy */
                expect($policy->name)->toStartWith($cluster === 'rhoaws' ? 'rhoaws-' : 'shop-');
            }
        }
    }

    expect(array_keys($platform['scaling']->data['rho']->policies))->toBe([0])
        ->and($platform['scaling']->data['rho']->policies[0]->name)->toBe('rhoaws-cpu')
        ->and($shop['scaling']->data['web']->policies[0]->name)->toBe('shop-web-cpu');

    expect(array_map(fn (ServiceStatus $service): string => $service->key, $platform['services']->data))->toBe(['rho', 'platform', 'platform-ops', 'portal'])
        ->and(array_map(fn (ServiceStatus $service): string => $service->key, $shop['services']->data))->toBe(['web', 'worker']);
});

it('caches alarms, alarm history, costs and node health per app', function (): void {
    $platformRouter = $this->routeAws(IsolationFixtures::routes());
    $platform = $this->awsClients('platform');
    $shopRouter = $this->routeAws(IsolationFixtures::routes());
    $shop = $this->awsClients('shop');

    $round = function () use ($platform, $shop): array {
        $data = [];

        foreach (['platform' => $platform, 'shop' => $shop] as $id => $clients) {
            $alarms = new CloudWatchAlarms($clients);
            $data[$id] = [
                'alarms' => $alarms->cachedAlarms(),
                'history' => $alarms->cachedHistory(),
                'costs' => (new MonthlyCosts(new CostExplorer($clients)))->read(CarbonImmutable::now()),
                'health' => (new NodeHealth($clients, $this->sleep))->cached(),
            ];
        }

        return $data;
    };

    $first = $round();

    // Platform's cache never answers shop: shop sends every read itself.
    expect($shopRouter->calls('DescribeAlarms'))->toHaveCount(2)
        ->and($shopRouter->calls('DescribeAlarmHistory'))->toHaveCount(1)
        ->and(count($shopRouter->calls('GetCostAndUsage')) + count($shopRouter->calls('GetCostForecast')))->toBe(4)
        ->and($shopRouter->calls('DescribeServices'))->toHaveCount(1)
        ->and($platformRouter->calls('DescribeAlarms'))->toHaveCount(1)
        ->and($platformRouter->calls('DescribeAlarmHistory'))->toHaveCount(1)
        ->and(count($platformRouter->calls('GetCostAndUsage')) + count($platformRouter->calls('GetCostForecast')))->toBe(4)
        ->and($platformRouter->calls('DescribeServices'))->toHaveCount(1);

    expect(array_map(fn (Alarm $alarm): string => $alarm->name, $first['shop']['alarms']->data))->toBe(['shop-db-cpu', 'shop-ops-cpu'])
        ->and(array_map(fn (Alarm $alarm): string => $alarm->name, $first['platform']['alarms']->data))->toBe(['rhoaws-ops-cpu'])
        ->and(array_map(fn (AlarmHistoryItem $item): string => $item->alarmName, $first['shop']['history']->data))->each->toStartWith('shop-')
        ->and($first['shop']['health']->data)->toBeInstanceOf(NodeHealthReport::class)
        ->and(array_map(fn ($service): string => $service->name, $first['shop']['health']->data->services))->toBe(['shop-web', 'shop-worker']);

    $sent = [count($platformRouter->sent), count($shopRouter->sent)];
    $second = $round();

    expect([count($platformRouter->sent), count($shopRouter->sent)])->toBe($sent)
        ->and($second['shop']['alarms']->data)->toEqual($first['shop']['alarms']->data)
        ->and($second['platform']['alarms']->data)->toEqual($first['platform']['alarms']->data);

    $apps = app(AwsApps::class);

    foreach (['platform', 'shop'] as $id) {
        $app = $apps->get($id);
        $filterKey = substr(hash('sha256', json_encode(CostExplorer::filter($app), JSON_THROW_ON_ERROR)), 0, 16);

        expect(Cache::get(CloudWatchAlarms::cacheKey($app)))->toBeInstanceOf(ReadOutcome::class)
            ->and(Cache::get(CloudWatchAlarms::historyCacheKey($app)))->toBeInstanceOf(ReadOutcome::class)
            ->and(Cache::get(NodeHealth::cacheKey($app)))->toBeInstanceOf(NodeHealthReport::class)
            ->and(Cache::get(CostExplorer::CacheKeyPrefix."{$id}:{$filterKey}:services:2026-11-01:2026-11-27"))->toBeArray()
            ->and(Cache::get(CostExplorer::CacheKeyPrefix."{$id}:{$filterKey}:forecast:2026-11-26:2026-12-01"))->toBeArray();
    }

    expect(Cache::has(CloudWatchAlarms::CacheKey))->toBeFalse()
        ->and(Cache::has(NodeHealth::CacheKey))->toBeFalse();
});

it('reads each app\'s queues and Valkey INFO on its own connections with its own prefixes', function (): void {
    $this->routeAws(IsolationFixtures::routes());
    $platform = $this->awsClients('platform');
    $this->routeAws(IsolationFixtures::routes());
    $shop = $this->awsClients('shop');

    $platformDepths = (new QueueDepths($platform->app))->read();
    $shopDepths = (new QueueDepths($shop->app))->read();
    $platformInfo = (new ValkeyStatus($platform))->info('main');
    $shopInfo = (new ValkeyStatus($shop))->info('cache');

    expect($platformDepths->isOk())->toBeTrue()
        ->and($shopDepths->isOk())->toBeTrue()
        ->and($platformInfo->isOk())->toBeTrue()
        ->and($shopInfo->isOk())->toBeTrue();

    $commands = fn (string $connection): array => array_values(array_unique(array_column($this->redis[$connection]->sent, 0)));
    $keys = fn (string $connection): array => array_merge(...array_column($this->redis[$connection]->sent, 1));
    $keyed = fn (string $connection): array => array_values(array_filter($keys($connection), fn (string $key): bool => ! in_array($key, ValkeyStatus::InfoSections, true)));

    expect($keyed('default'))->not->toBeEmpty()->each->toStartWith('rho_database_')
        ->and($commands('default'))->toBe(['llen', 'zcard', 'info', 'dbsize'])
        ->and($keyed('queue'))->not->toBeEmpty()->each->toStartWith('platform_database_')
        ->and($commands('queue'))->toBe(['llen', 'zcard'])
        ->and($keyed('shop-queue'))->not->toBeEmpty()->each->toStartWith('shop_database_')
        ->and($commands('shop-queue'))->toBe(['llen', 'zcard'])
        ->and($keyed('shop-cache'))->toBe([])
        ->and($commands('shop-cache'))->toBe(['info', 'dbsize']);

    $rows = fn (ReadOutcome $depths): array => array_map(fn (QueueDepth $depth): array => [$depth->service, $depth->label, $depth->queue], $depths->data);

    expect($rows($platformDepths))->toBe([['rho', 'RHO', 'default'], ['platform', 'Platform', 'default']])
        ->and($rows($shopDepths))->toBe([['web', 'Web', 'default'], ['web', 'Web', 'emails']]);
});

it('two apps on one Redis connection still read only their own prefixes', function (): void {
    $config = AwsAppsFixture::isolated();
    $config['apps']['shop']['queues']['web']['redis_connection'] = 'default';
    $this->useAwsConfig($config);

    $apps = app(AwsApps::class);
    $default = $this->redis['default'];

    (new QueueDepths($apps->get('platform')))->read();
    $platformSlice = $default->sent;
    (new QueueDepths($apps->get('shop')))->read();
    $shopSlice = array_slice($default->sent, count($platformSlice));

    $platformKeys = array_merge(...array_column($platformSlice, 1));
    $shopKeys = array_merge(...array_column($shopSlice, 1));

    expect($platformKeys)->not->toBeEmpty()
        ->and(array_filter($platformKeys, fn (string $key): bool => str_contains($key, 'shop_database_')))->toBe([])
        ->and($shopKeys)->toHaveCount(6)->each->toStartWith('shop_database_')
        ->and($this->redis['shop-queue']->sent)->toBe([]);
});

it('an untagged app reads the whole account, as documented', function (): void {
    $this->useAwsConfig(AwsAppsFixture::twoApps());

    $platformRouter = $this->routeAws(IsolationFixtures::routes());
    (new MonthlyCosts(new CostExplorer($this->awsClients('platform'))))->read(CarbonImmutable::now());
    $shopRouter = $this->routeAws(IsolationFixtures::routes());
    (new MonthlyCosts(new CostExplorer($this->awsClients('shop'))))->read(CarbonImmutable::now());

    $platformCalls = [...$platformRouter->calls('GetCostAndUsage'), ...$platformRouter->calls('GetCostForecast')];
    $shopCalls = [...$shopRouter->calls('GetCostAndUsage'), ...$shopRouter->calls('GetCostForecast')];

    expect($platformCalls)->toHaveCount(4)
        ->and($shopCalls)->toHaveCount(4);

    foreach ($platformCalls as $call) {
        expect($call)->not->toHaveKey('Filter');
    }

    foreach ($shopCalls as $call) {
        expect($call['Filter'])->toBe(['Tags' => ['Key' => 'Project', 'Values' => ['shop'], 'MatchOptions' => ['EQUALS']]]);
    }
});
