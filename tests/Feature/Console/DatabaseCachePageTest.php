<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Console\ConsoleReads;
use LaravelAwsOps\Database\AuroraStatus;
use LaravelAwsOps\Filament\Pages\Cache;
use LaravelAwsOps\Filament\Pages\Database;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Tests\Support\AwsAppsFixture;
use LaravelAwsOps\Tests\Support\AwsFixtures;
use LaravelAwsOps\Tests\Support\CacheFixtures;
use LaravelAwsOps\Tests\Support\InteractsWithConsole;
use LaravelAwsOps\Tests\Support\IsolationFixtures;
use LaravelAwsOps\Tests\Support\MetricFixtures;
use Livewire\Livewire;

// The page half of the platform module's DatabaseCacheQueuesTest (the
// Database and Cache pages), on the current app.

uses(InteractsWithConsole::class);

beforeEach(function (): void {
    $this->bootConsole();
    $this->useTwoAwsApps();
    $this->actingAsVerifiedOperator();
    Filament::setCurrentPanel('ops');
});

it('shows the Aurora cluster, instances and metrics; says none is configured without calling RDS', function (): void {
    $aws = $this->fakeAws(
        ...MetricFixtures::aurora(withReader: true),
        ...[MetricFixtures::metricReply(['acu' => [2.5], 'cpu' => [91.0], 'connections' => [42.0], 'replica_lag' => [15.0]])],
    );

    Livewire::test(Database::class)
        ->assertSee(['Aurora', 'rhoaws-aurora', 'available', 'aurora-postgresql 17.4', 'Serverless v2 0.5–16 ACU'])
        ->assertSeeInOrder(['rhoaws-aurora-1', 'writer', 'db.serverless', 'eu-central-1a', 'rhoaws-aurora-2', 'reader'])
        ->assertSee(['Metrics (last hour)', 'Capacity', 'CPU', 'Connections', 'Replica lag']);

    expect($aws->count())->toBe(0);

    $config = AwsAppsFixture::twoApps();
    unset($config['apps']['platform']['aurora_cluster']);
    $this->useAwsConfig($config);
    $this->app->forgetInstance(ConsoleReads::class);
    $router = $this->routeAws([]);

    Livewire::test(Database::class)
        ->assertSee(AuroraStatus::NoCluster)
        ->assertDontSee('Metrics (last hour)');

    expect($router->sent)->toBe([]);
});

it('shows each Valkey group\'s nodes, memory warning at the configured percent and INFO sections', function (): void {
    $this->fakeAws(...CacheFixtures::valkey());
    $redis = $this->fakeRedis(CacheFixtures::redisInfo(800));

    Livewire::test(Cache::class)
        ->assertSee(['Valkey', 'rhoaws-redis', 'available', 'valkey', 'cache.t4g.small', 'failover on', 'multi-AZ on'])
        ->assertSeeInOrder(['rhoaws-redis-001', 'primary', 'rhoaws-redis-002', 'replica'])
        ->assertSee(['Valkey: memory 80 %', 'Above 75 %', 'writes fail'])
        ->assertSee(['Valkey: Redis INFO', 'Version', '7.2.4', 'noeviction', 'Memory used of max', '80 %', 'Keys (DBSIZE)', '1,234', 'db0', 'keys=1234'])
        ->assertSee(['Metrics (last hour)', 'Memory used', 'Replication lag']);

    expect(collect($redis->sent)->pluck(0)->unique()->values()->all())->toBe(['info', 'dbsize']);

    // The group's own memory_warning_percent decides.
    $config = AwsAppsFixture::twoApps();
    $config['apps']['platform']['redis_groups']['main']['memory_warning_percent'] = 85;
    $this->useAwsConfig($config);
    $this->app->forgetInstance(ConsoleReads::class);
    $this->fakeAws(...CacheFixtures::valkey());
    $this->fakeRedis(CacheFixtures::redisInfo(800));

    Livewire::test(Cache::class)
        ->assertSee('Valkey: Redis INFO')
        ->assertDontSee('writes fail');
});

it('audits view.database and view.cache once each', function (): void {
    $this->routeAws(IsolationFixtures::routes());
    $this->fakeRedis(CacheFixtures::redisInfo(400));

    $this->get('/ops/self/database')->assertOk()->assertSee('rhoaws-aurora-1');
    $this->get('/ops/self/cache')->assertOk()->assertSee('rhoaws-redis-001');

    expect(AuditEntry::query()->where('action', AuditAction::ViewDatabase->value)->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', AuditAction::ViewCache->value)->count())->toBe(1);

    // Polling renders again without mounting.
    Livewire::test(Database::class)->call('$refresh')->call('$refresh');

    expect(AuditEntry::query()->where('action', AuditAction::ViewDatabase->value)->count())->toBe(2);
});

it('shows a refused Database read as not permitted and still reads the metrics', function (): void {
    $this->fakeAws(AwsFixtures::denied('DescribeDBClusters'), MetricFixtures::metricReply(['connections' => [7.0]]));

    Livewire::test(Database::class)
        ->assertSee(['Not permitted', 'rds:DescribeDBClusters', 'Metrics (last hour)', 'Connections']);
});

it('shows this console\'s own database and cache store, read in-process, above the AWS mapping', function (): void {
    $this->routeAws(IsolationFixtures::routes());
    $this->fakeRedis(CacheFixtures::redisInfo(400));
    $driver = DB::connection()->getDriverName();
    $store = (string) config('cache.default');
    $cacheDriver = (string) config("cache.stores.{$store}.driver");

    $this->get('/ops/self/database')->assertOk()
        ->assertSeeInOrder(['data-ops-app-state="database"', 'Database of', 'driver', $driver, 'Server version', 'Size', 'Aurora', 'rhoaws-aurora-1'], false);

    $this->get('/ops/self/cache')->assertOk()
        ->assertSeeInOrder(['data-ops-app-state="cache"', 'Cache on', 'Store', $store, 'driver', $cacheDriver, 'rhoaws-redis-001'], false);
});
