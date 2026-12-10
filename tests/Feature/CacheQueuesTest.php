<?php

declare(strict_types=1);

use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Cache\ValkeyGroup;
use LaravelAwsOps\Cache\ValkeyStatus;
use LaravelAwsOps\Metrics\MetricReading;
use LaravelAwsOps\Queues\QueueDepth;
use LaravelAwsOps\Queues\QueueDepths;
use LaravelAwsOps\Redis\ReadOnlyRedis;
use LaravelAwsOps\Redis\ReadOnlyViolation;
use LaravelAwsOps\Support\ReadState;
use LaravelAwsOps\Tests\Support\AwsFixtures;
use LaravelAwsOps\Tests\Support\CacheFixtures;
use LaravelAwsOps\Tests\Support\MetricFixtures;

beforeEach(function (): void {
    $this->useTwoAwsApps();
});

it('reads the Valkey group, its metrics and Redis INFO', function (): void {
    $this->fakeAws(...CacheFixtures::valkey());
    $redis = $this->fakeRedis(CacheFixtures::redisInfo(400));

    $valkey = new ValkeyStatus($this->awsClients('platform'));
    $group = $valkey->group('main');

    expect($group->state)->toBe(ReadState::Ok)
        ->and($group->data->identifier)->toBe('rhoaws-redis')
        ->and($group->data->engine)->toBe('valkey')
        ->and($group->data->nodeType)->toBe('cache.t4g.small')
        ->and($group->data->automaticFailover)->toBeTrue()
        ->and($group->data->multiAz)->toBeTrue()
        ->and(array_map(fn (array $node): array => [$node['id'], $node['role']], $group->data->nodes))
        ->toBe([['rhoaws-redis-001', 'primary'], ['rhoaws-redis-002', 'replica']]);

    $metrics = $valkey->metrics('main', $group->data);
    $readings = collect($metrics->data)->keyBy(fn (MetricReading $reading): string => $reading->spec->id);

    expect($metrics->state)->toBe(ReadState::Ok)
        ->and($readings['memory']->spec->dimensions)->toBe(['CacheClusterId' => 'rhoaws-redis-001'])
        ->and($readings['replication_lag']->spec->dimensions)->toBe(['CacheClusterId' => 'rhoaws-redis-002'])
        ->and($readings['memory']->latestFormatted())->toBe('41.5 %')
        ->and($readings['connections']->latestFormatted())->toBe('120');

    $info = $valkey->info('main');

    expect($info->state)->toBe(ReadState::Ok)
        ->and($info->data['info']['maxmemory_policy'])->toBe('noeviction')
        ->and($info->data['info']['connected_clients'])->toBe(57)
        ->and($info->data['info']['instantaneous_ops_per_sec'])->toBe(812)
        ->and($info->data['info']['redis_version'])->toBe('7.2.4')
        ->and($info->data['info']['db0'])->toBe('keys=1234,expires=56,avg_ttl=0')
        ->and($info->data['dbsize'])->toBe(1234)
        ->and($info->data['memory_percent'])->toBe(40.0)
        ->and(collect($redis->sent)->pluck(0)->unique()->values()->all())->toBe(['info', 'dbsize']);
});

it('flags memory above the group\'s warning percent', function (string $source): void {
    $group = new ValkeyGroup('g', 'available', 'valkey', 'cache.t4g.small', true, true, [['id' => 'node-001', 'role' => 'primary', 'az' => null]]);
    $apps = $this->app->make(AwsApps::class);

    if ($source === 'from INFO') {
        $this->fakeRedis(CacheFixtures::redisInfo(800));
        $percent = (new ValkeyStatus($this->awsClients('platform')))->info('main')->data['memory_percent'];

        expect($percent)->toBe(80.0)
            ->and(ValkeyStatus::memoryWarningPercent($apps->get('platform'), 'main'))->toBe(75.0)
            ->and($percent > ValkeyStatus::memoryWarningPercent($apps->get('platform'), 'main'))->toBeTrue();

        return;
    }

    [$app, $key, $warning] = $source === 'from CloudWatch' ? ['platform', 'main', true] : ['shop', 'cache', false];

    $this->fakeAws(...[
        ...($app === 'shop' ? [AwsFixtures::expect('AssumeRole', AwsFixtures::assumedRole())] : []),
        MetricFixtures::metricReply(['memory' => [76.0]]),
    ]);
    $memory = (new ValkeyStatus($this->awsClients($app)))->metrics($key, $group)->data[0];

    expect($memory->spec->id)->toBe('memory')
        ->and($memory->latest)->toBe(76.0)
        ->and($memory->spec->warnAbove)->toBe(ValkeyStatus::memoryWarningPercent($apps->get($app), $key))
        ->and($memory->isWarning())->toBe($warning);
})->with(['from INFO', 'from CloudWatch', 'per group']);

it('fails soft on a refused ElastiCache read and an unreachable Redis', function (): void {
    $this->fakeAws(AwsFixtures::denied('DescribeReplicationGroups'));
    $this->fakeRedis(null);

    $valkey = new ValkeyStatus($this->awsClients('platform'));
    $group = $valkey->group('main');
    $info = $valkey->info('main');

    expect($group->state)->toBe(ReadState::NotPermitted)
        ->and($group->message)->toContain('elasticache:DescribeReplicationGroups')
        ->and($info->state)->toBe(ReadState::Unavailable)
        ->and($info->message)->toBe('Redis is not reachable: RuntimeException.');
});

it('reads an unconfigured Redis connection as unavailable, never a crash', function (): void {
    $this->useAwsConfig(['region' => 'eu-central-1', 'apps' => ['lonely' => [
        'queues' => ['jobs' => ['redis_connection' => 'nowhere', 'redis_prefix' => 'lonely_']],
    ]]]);

    $depths = (new QueueDepths($this->app->make(AwsApps::class)->get('lonely')))->read();

    expect($depths->state)->toBe(ReadState::Unavailable)
        ->and($depths->message)->toStartWith('Redis is not reachable: ');
});

it('rethrows a read-only violation', function (): void {
    $this->app->instance(ReadOnlyRedis::bindingFor('default'), new ReadOnlyRedis(fn () => throw new ReadOnlyViolation('x')));

    $apps = $this->app->make(AwsApps::class);

    expect(fn () => (new ValkeyStatus($this->awsClients('platform')))->info('main'))->toThrow(ReadOnlyViolation::class, 'x')
        ->and(fn () => (new QueueDepths($apps->get('platform')))->read())->toThrow(ReadOnlyViolation::class, 'x');
});

it('reads nothing for an unknown Redis group', function (): void {
    $handler = $this->fakeAws(AwsFixtures::expect('DescribeReplicationGroups'));
    $redis = $this->fakeRedis(CacheFixtures::redisInfo(400));

    $valkey = new ValkeyStatus($this->awsClients('platform'));
    $group = new ValkeyGroup('g', 'available', 'valkey', null, false, false, [['id' => 'node-001', 'role' => 'primary', 'az' => null]]);

    foreach ([$valkey->group('nope'), $valkey->metrics('nope', $group), $valkey->info('nope')] as $outcome) {
        expect($outcome->state)->toBe(ReadState::Unavailable)
            ->and($outcome->message)->toBe('Unknown Redis group nope.');
    }

    expect($handler->count())->toBe(1)
        ->and($redis->sent)->toBe([]);
});

it('counts waiting, delayed and reserved jobs of every queue under its prefix', function (): void {
    $redis = $this->fakeRedis([
        'llen rho_database_queues:default' => 12,
        'zcard rho_database_queues:default:delayed' => 3,
        'zcard rho_database_queues:default:reserved' => 2,
        'llen platform_database_queues:default' => 5,
        'zcard platform_database_queues:default:delayed' => 0,
        'zcard platform_database_queues:default:reserved' => 1,
    ]);

    $depths = (new QueueDepths($this->app->make(AwsApps::class)->get('platform')))->read();

    expect($depths->state)->toBe(ReadState::Ok)
        ->and(collect($depths->data)->map(fn (QueueDepth $depth): array => [$depth->service, $depth->queue, $depth->pending, $depth->delayed, $depth->reserved])->all())
        ->toBe([['rho', 'default', 12, 3, 2], ['platform', 'default', 5, 0, 1]])
        ->and(collect($redis->sent)->pluck(0)->unique()->values()->all())->toBe(['llen', 'zcard']);
});

it('reads each queue group on its own Redis connection', function (): void {
    $shared = $this->fakeRedis(['llen rho_database_queues:default' => 7]);
    $queueRedis = $this->fakeRedisConnection('queue', ['llen platform_database_queues:default' => 4]);

    $depths = (new QueueDepths($this->app->make(AwsApps::class)->get('platform')))->read();

    expect(collect($depths->data)->map(fn (QueueDepth $depth): array => [$depth->service, $depth->pending])->all())
        ->toBe([['rho', 7], ['platform', 4]])
        ->and(collect($shared->sent)->pluck(1)->flatten()->unique()->values()->all())->toBe(['rho_database_queues:default', 'rho_database_queues:default:delayed', 'rho_database_queues:default:reserved'])
        ->and(collect($queueRedis->sent)->pluck(1)->flatten()->unique()->values()->all())->toBe(['platform_database_queues:default', 'platform_database_queues:default:delayed', 'platform_database_queues:default:reserved']);
});

it('reads every queue of a group', function (): void {
    $others = $this->fakeRedis([]);
    $shopQueue = $this->fakeRedisConnection('shop-queue', ['llen shop_database_queues:default' => 2, 'llen shop_database_queues:emails' => 9]);

    $depths = (new QueueDepths($this->app->make(AwsApps::class)->get('shop')))->read();

    expect(collect($depths->data)->map(fn (QueueDepth $depth): array => [$depth->service, $depth->label, $depth->queue, $depth->pending])->all())
        ->toBe([['web', 'Web', 'default', 2], ['web', 'Web', 'emails', 9]])
        ->and(collect($shopQueue->sent)->pluck(1)->flatten()->unique()->values()->all())->toBe([
            'shop_database_queues:default', 'shop_database_queues:default:delayed', 'shop_database_queues:default:reserved',
            'shop_database_queues:emails', 'shop_database_queues:emails:delayed', 'shop_database_queues:emails:reserved',
        ])
        ->and($others->sent)->toBe([]);
});

it('reads no Redis without queues', function (): void {
    $this->useAwsConfig(['region' => 'eu-central-1', 'apps' => ['bare' => []]]);
    $redis = $this->fakeRedisConnection('default', ['llen queues:default' => 3]);

    $depths = (new QueueDepths($this->app->make(AwsApps::class)->get('bare')))->read();

    expect($depths->state)->toBe(ReadState::Ok)
        ->and($depths->data)->toBe([])
        ->and($redis->sent)->toBe([]);
});

it('keeps one instance per Redis connection', function (): void {
    $a = ReadOnlyRedis::forConnection('a');

    expect(ReadOnlyRedis::forConnection('a'))->toBe($a)
        ->and(ReadOnlyRedis::forConnection('b'))->not->toBe($a)
        ->and($this->app->bound(ReadOnlyRedis::bindingFor('a')))->toBeTrue()
        ->and($this->app->bound(ReadOnlyRedis::class))->toBeFalse();
});
