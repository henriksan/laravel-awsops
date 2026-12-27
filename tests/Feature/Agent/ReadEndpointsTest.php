<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\NullQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LaravelAwsOps\Agent\AgentResponse;
use LaravelAwsOps\Agent\Readers\DatabaseReader;
use LaravelAwsOps\Agent\Readers\HorizonReader;
use LaravelAwsOps\Agent\Readers\ScheduleRuns;
use LaravelAwsOps\Models\AuditEntry;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Tests\Support\FakeDatabaseConnection;
use LaravelAwsOps\Tests\Support\InteractsWithAgent;

uses(InteractsWithAgent::class);

/** The failer reads nothing: the cases that are not about failed jobs. */
$noFailedJobs = ['queue.failed' => ['driver' => 'null']];

/** A failed_jobs table (uuid schema) on the test connection, used by queue.failer. */
$useFailedJobsTable = static function (): void {
    Schema::create('failed_jobs', static function (Blueprint $table): void {
        $table->id();
        $table->string('uuid')->unique();
        $table->text('connection');
        $table->text('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();
    });

    config()->set('queue.failed', ['driver' => 'database-uuids', 'database' => config('database.default'), 'table' => 'failed_jobs']);
    app()->forgetInstance('queue.failer');
};

/** A reader's outcome as the agent would answer it. */
$asJson = static fn (mixed $outcome): array => json_decode((string) AgentResponse::outcome($outcome)->getContent(), true);

it('lists queue depths', function () use ($noFailedJobs): void {
    $this->bootAgent(config: $noFailedJobs);
    Queue::fake();
    Queue::pushOn('default', 'App\Jobs\One');
    Queue::pushOn('default', 'App\Jobs\Two');

    $response = $this->agentGet('v1/queues');

    $response->assertOk()->assertJsonPath('state', 'ok')
        ->assertJsonPath('data.queues.0.name', 'default')
        ->assertJsonPath('data.queues.0.size', 2)
        ->assertJsonPath('data.queues.0.waiting', 2)
        ->assertJsonPath('data.queues.0.delayed', 0)
        ->assertJsonPath('data.queues.0.running', 0)
        ->assertJsonPath('data.failed', ['count' => 0, 'jobs' => []]);
    $this->assertAgentSigned($response);
});

it('reads the configured queue names', function () use ($noFailedJobs): void {
    $this->bootAgent(config: [...$noFailedJobs, 'ops.agent.queues.names' => ['high', '', 7, 'low']]);
    Queue::fake();
    Queue::pushOn('low', 'App\Jobs\One');

    $this->agentGet('v1/queues')->assertOk()
        ->assertJsonPath('data.queues.0.name', 'high')
        ->assertJsonPath('data.queues.0.size', 0)
        ->assertJsonPath('data.queues.1.name', 'low')
        ->assertJsonPath('data.queues.1.waiting', 1);
});

it('lists failed jobs newest first, class only', function () use ($useFailedJobsTable): void {
    $this->bootAgent();
    $useFailedJobsTable();
    $failer = app('queue.failer');

    Carbon::setTestNow('2026-12-01 10:00:00');
    $older = $failer->log('redis', 'default', json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'App\Jobs\Ship', 'data' => 'x']), new LogicException('plain'));
    Carbon::setTestNow('2026-12-02 10:00:00');
    $newer = $failer->log('redis', 'payments', json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'App\Jobs\Charge', 'data' => ['card' => SECRET]]), new RuntimeException('charge failed: '.SECRET));
    Carbon::setTestNow();

    $response = $this->agentGet('v1/queues');

    $response->assertOk()->assertJsonPath('state', 'ok')
        ->assertJsonPath('data.failed.count', 2)
        ->assertJsonPath('data.failed.jobs.0.id', $newer)
        ->assertJsonPath('data.failed.jobs.0.connection', 'redis')
        ->assertJsonPath('data.failed.jobs.0.queue', 'payments')
        ->assertJsonPath('data.failed.jobs.0.job', 'App\Jobs\Charge')
        ->assertJsonPath('data.failed.jobs.0.exception', 'RuntimeException')
        ->assertJsonPath('data.failed.jobs.1.id', $older)
        ->assertJsonPath('data.failed.jobs.1.exception', 'LogicException');

    expect($response->json('data.failed.jobs.0'))->toHaveKeys(['id', 'connection', 'queue', 'job', 'exception', 'failed_at'])
        ->and(array_keys($response->json('data.failed.jobs.0')))->toHaveCount(6)
        ->and(Carbon::parse($response->json('data.failed.jobs.0.failed_at'))->toDateString())->toBe('2026-12-02');

    $body = (string) $response->getContent();

    expect($body)->not->toContain(SECRET)
        ->not->toContain('payload')
        ->not->toContain('"message"')
        ->not->toContain('charge failed');
});

it('keeps the queue read alive when a size fails', function () use ($noFailedJobs): void {
    $this->bootAgent(config: [...$noFailedJobs, 'queue.connections.broken' => ['driver' => 'broken'], 'ops.agent.queues.connection' => 'broken']);

    app('queue')->extend('broken', static fn (): ConnectorInterface => new class implements ConnectorInterface
    {
        public function connect(array $config): QueueContract
        {
            return new class extends NullQueue
            {
                public function size($queue = null): int
                {
                    throw new RuntimeException(SECRET);
                }

                public function pendingSize($queue = null): int
                {
                    throw new RuntimeException(SECRET);
                }

                public function delayedSize($queue = null): int
                {
                    throw new RuntimeException(SECRET);
                }

                public function reservedSize($queue = null): int
                {
                    throw new RuntimeException(SECRET);
                }

                public function creationTimeOfOldestPendingJob($queue = null): ?int
                {
                    throw new RuntimeException(SECRET);
                }
            };
        }
    });

    $response = $this->agentGet('v1/queues');

    $response->assertOk()->assertJsonPath('state', 'ok')
        ->assertJsonPath('data.connection', 'broken')
        ->assertJsonPath('data.driver', 'broken')
        ->assertJsonPath('data.queues', [['name' => 'default', 'size' => null, 'waiting' => null, 'delayed' => null, 'running' => null, 'oldest_waiting_at' => null]]);
    expect($response->getContent())->not->toContain(SECRET);
});

it('splits a Redis queue into waiting, delayed and running', function () use ($noFailedJobs): void {
    $this->bootAgent(config: [...$noFailedJobs, 'ops.agent.queues.connection' => 'split']);

    app('queue')->extend('split', static fn (): ConnectorInterface => new class implements ConnectorInterface
    {
        public function connect(array $config): QueueContract
        {
            return new class extends NullQueue
            {
                public function size($queue = null): int
                {
                    return 9;
                }

                public function pendingSize($queue = null): int
                {
                    return 2;
                }

                public function delayedSize($queue = null): int
                {
                    return 6;
                }

                public function reservedSize($queue = null): int
                {
                    return 1;
                }

                public function creationTimeOfOldestPendingJob($queue = null): int
                {
                    return 1798797600;
                }
            };
        }
    });
    config(['queue.connections.split' => ['driver' => 'split']]);

    $this->agentGet('v1/queues')->assertOk()
        ->assertJsonPath('data.queues.0.size', 9)
        ->assertJsonPath('data.queues.0.waiting', 2)
        ->assertJsonPath('data.queues.0.delayed', 6)
        ->assertJsonPath('data.queues.0.running', 1)
        ->assertJsonPath('data.queues.0.oldest_waiting_at', '2027-01-01T10:00:00+00:00');
});

it('reads a non-Redis cache store', function (): void {
    $this->bootAgent(config: ['cache.default' => 'array']);

    $this->agentGet('v1/cache')->assertOk()
        ->assertExactJson(['state' => 'ok', 'data' => ['store' => 'array', 'driver' => 'array', 'redis' => null]]);
});

it('reads Valkey through ReadOnlyRedis only', function (): void {
    $this->bootAgent(config: [
        'cache.default' => 'redis',
        'ops.agent.cache_store' => 'array',
        'cache.limiter' => 'array',
        'cache.stores.redis' => ['driver' => 'redis', 'connection' => 'cache', 'lock_connection' => 'default'],
    ]);
    $fake = $this->fakeRedisConnection('cache', [
        'info server' => ['redis_version' => '7.2.4', 'uptime_in_seconds' => '3600', 'executable' => '/usr/bin/valkey-server', 'config_file' => '/etc/valkey.conf'],
        'info memory' => ['used_memory' => '1048576', 'used_memory_peak' => '2097152', 'maxmemory' => '0', 'maxmemory_policy' => 'allkeys-lru'],
        'info stats' => ['keyspace_hits' => '90', 'keyspace_misses' => '10', 'evicted_keys' => '0', 'expired_keys' => '5'],
        'info clients' => ['connected_clients' => '3'],
        'dbsize' => 42,
    ]);

    $response = $this->agentGet('v1/cache');

    $response->assertOk()->assertExactJson(['state' => 'ok', 'data' => [
        'store' => 'redis',
        'driver' => 'redis',
        'redis' => [
            'redis_version' => '7.2.4',
            'uptime_in_seconds' => 3600,
            'used_memory' => 1048576,
            'used_memory_peak' => 2097152,
            'maxmemory' => 0,
            'maxmemory_policy' => 'allkeys-lru',
            'connected_clients' => 3,
            'keyspace_hits' => 90,
            'keyspace_misses' => 10,
            'evicted_keys' => 0,
            'expired_keys' => 5,
            'keys' => 42,
        ],
    ]]);

    expect($response->getContent())->not->toContain('executable')->not->toContain('config_file')->not->toContain('/etc/')
        ->and(array_values(array_unique(array_column($fake->sent, 0))))->toBe(['info', 'dbsize']);
});

it('reports unreachable Valkey as unavailable', function (): void {
    $this->bootAgent(config: [
        'cache.default' => 'redis',
        'ops.agent.cache_store' => 'array',
        'cache.limiter' => 'array',
        'cache.stores.redis' => ['driver' => 'redis', 'connection' => 'cache'],
    ]);
    $this->fakeRedisConnection('cache', null);

    $this->agentGet('v1/cache')->assertOk()
        ->assertExactJson(['state' => 'unavailable', 'message' => 'Redis did not answer on the cache store\'s connection.']);
});

it('reads SQLite size and no slow queries', function (): void {
    $this->bootAgent();

    $response = $this->agentGet('v1/database');

    $response->assertOk()->assertJsonPath('state', 'ok')
        ->assertJsonPath('data.driver', 'sqlite')
        ->assertJsonPath('data.slow_queries', null);

    expect($response->json('data.size_bytes'))->toBeInt()->toBeGreaterThan(0)
        ->and(array_keys($response->json('data')))->toBe(['connection', 'driver', 'server_version', 'size_bytes', 'slow_queries']);
});

it('reads MySQL size and slow queries without literals', function () use ($asJson): void {
    $long = 'select '.str_repeat('a, ', 300).'b from t';
    $slow = [
        ['statement' => "select * from users where email = 'a@b.c'", 'calls' => '12', 'avg_ms' => '15.25'],
        ['statement' => $long, 'calls' => 1, 'avg_ms' => 1.5],
        ...array_fill(0, 12, ['statement' => "update t set v = 'x\\'y' where id = 1", 'calls' => 1, 'avg_ms' => 1]),
    ];
    $connection = new FakeDatabaseConnection('mysql', [
        'information_schema.tables' => [['bytes' => '123456']],
        'events_statements_summary_by_digest' => $slow,
    ]);

    $json = $asJson((new DatabaseReader($connection))->read());

    expect($json['state'])->toBe('ok')
        ->and($json['data']['driver'])->toBe('mysql')
        ->and($json['data']['server_version'])->toBe('8.0.36-fake')
        ->and($json['data']['size_bytes'])->toBe(123456)
        ->and($json['data']['slow_queries'][0])->toBe(['statement' => "select * from users where email = '?'", 'calls' => 12, 'avg_ms' => 15.25])
        ->and(mb_strlen($json['data']['slow_queries'][1]['statement']))->toBe(500)
        ->and($json['data']['slow_queries'][2]['statement'])->toBe("update t set v = '?' where id = 1")
        ->and($json['data']['slow_queries'])->toHaveCount(10)
        ->and($json['data'])->not->toHaveKeys(['database', 'host', 'username', 'port']);

    expect(json_encode($json))->not->toContain('a@b.c');
});

it('reads PostgreSQL slow queries', function () use ($asJson): void {
    $connection = new FakeDatabaseConnection('pgsql', [
        'pg_database_size' => [['bytes' => 2048]],
        'pg_stat_statements' => [['statement' => "select 1 from t where name = 'bob'", 'calls' => 3, 'avg_ms' => 2.5]],
    ]);

    $json = $asJson((new DatabaseReader($connection))->read());
    $sent = implode("\n", $connection->selects);

    expect($json['data']['size_bytes'])->toBe(2048)
        ->and($json['data']['slow_queries'])->toBe([['statement' => "select 1 from t where name = '?'", 'calls' => 3, 'avg_ms' => 2.5]])
        ->and($sent)->toContain('pg_stat_statements')
        ->and($sent)->toContain("query ~* '^\\s*(select|insert|update|delete|with)\\s'")
        ->and($sent)->toContain('current_database()');
});

it('says slow queries are not available when the select fails', function () use ($asJson): void {
    $json = $asJson((new DatabaseReader(new FakeDatabaseConnection('mysql', [], failSelects: true)))->read());

    expect($json['state'])->toBe('ok')
        ->and($json['data']['slow_queries'])->toBeNull()
        ->and($json['data']['size_bytes'])->toBeNull()
        ->and($json['data']['server_version'])->toBe('8.0.36-fake');
});

it('says Horizon is not installed', function (): void {
    $this->bootAgent();
    Requirements::detectHorizonUsing(static fn (): bool => false);

    $this->agentGet('v1/horizon')->assertOk()->assertExactJson(['state' => 'ok', 'data' => ['installed' => false]]);
});

it('reads Horizon by contract name', function (): void {
    $this->bootAgent();
    Requirements::detectHorizonUsing(static fn (): bool => true);

    $masters = new class
    {
        /** @var list<object> */
        public array $masters = [];

        /** @return list<object> */
        public function all(): array
        {
            return $this->masters;
        }
    };
    $masters->masters = [(object) ['name' => 'host-1', 'status' => 'running'], (object) ['name' => 'host-2', 'status' => 'paused']];

    app()->instance(HorizonReader::Masters, $masters);
    app()->instance(HorizonReader::Workload, new class
    {
        /** @return list<array<string, mixed>> */
        public function get(): array
        {
            return [['name' => 'redis:default', 'length' => 4, 'wait' => 2, 'processes' => 3, 'split_queues' => null]];
        }
    });
    app()->instance(HorizonReader::Jobs, new class
    {
        public function countRecent(): int
        {
            return 120;
        }

        public function countRecentlyFailed(): int
        {
            return 2;
        }

        // No countPending(): an older major. The answer says null.
    });

    $this->agentGet('v1/horizon')->assertOk()->assertExactJson(['state' => 'ok', 'data' => [
        'installed' => true,
        'status' => 'running',
        'masters' => 2,
        'workload' => [['name' => 'redis:default', 'length' => 4, 'wait' => 2, 'processes' => 3]],
        'jobs' => ['recent' => 120, 'failed_recent' => 2, 'pending' => null],
    ]]);

    $masters->masters = [(object) ['status' => 'paused'], (object) ['status' => 'paused']];
    $this->agentGet('v1/horizon')->assertJsonPath('data.status', 'paused');

    $masters->masters = [];
    $this->agentGet('v1/horizon')->assertJsonPath('data.status', 'inactive')->assertJsonPath('data.masters', 0);

    app()->instance(HorizonReader::Workload, new class
    {
        public function get(): array
        {
            throw new RuntimeException(SECRET);
        }
    });

    $response = $this->agentGet('v1/horizon');

    $response->assertOk()->assertExactJson(['state' => 'unavailable', 'message' => 'Horizon did not answer.']);
    expect($response->getContent())->not->toContain(SECRET);
});

it('records schedule runs and labels them safely', function (): void {
    $this->bootAgent();
    $mutex = new CacheEventMutex(app('cache'));

    $inspire = new ScheduledEvent($mutex, "'php' 'artisan' inspire");
    $inspire->exitCode = 0;
    $report = (new ScheduledEvent($mutex, "'php' 'artisan' report:build --secret=".SECRET))->description('nightly-report');
    $report->exitCode = 0;
    $curl = new ScheduledEvent($mutex, 'curl https://user:'.SECRET.'@host');
    $curl->exitCode = 7;
    $closure = new CallbackEvent($mutex, static fn (): bool => true);

    event(new ScheduledTaskFinished($inspire, 1.234));
    event(new ScheduledTaskFinished($report, 0.5));
    event(new ScheduledTaskFailed($curl, new RuntimeException(SECRET)));
    event(new ScheduledTaskSkipped($closure));

    $response = $this->agentGet('v1/schedule');

    $response->assertOk()->assertJsonPath('state', 'ok');
    $runs = collect($response->json('data.runs'))->keyBy('task');

    expect($runs->keys()->all())->toBe(['closure', 'command', 'inspire', 'nightly-report'])
        ->and($runs['inspire'])->toMatchArray(['status' => 'succeeded', 'exit_code' => 0, 'runtime_ms' => 1234, 'expression' => '* * * * *'])
        ->and($runs['nightly-report'])->toMatchArray(['status' => 'succeeded', 'runtime_ms' => 500])
        ->and($runs['command'])->toMatchArray(['status' => 'failed', 'exit_code' => 7, 'runtime_ms' => null])
        ->and($runs['closure'])->toMatchArray(['status' => 'skipped'])
        ->and(array_keys($runs['inspire']))->toBe(['task', 'expression', 'status', 'exit_code', 'runtime_ms', 'finished_at']);

    expect($response->getContent())->not->toContain(SECRET)->not->toContain('curl')->not->toContain('report:build');
});

it('fails open when recording a schedule run', function (): void {
    $this->bootAgent(config: ['cache.stores.broken' => ['driver' => 'locks-broken'], 'ops.agent.cache_store' => 'broken']);

    Cache::extend('locks-broken', static fn () => Cache::repository(new class extends ArrayStore
    {
        public function lock($name, $seconds = 0, $owner = null): never
        {
            throw new RuntimeException('no locks here');
        }
    }));

    $event = new ScheduledEvent(new CacheEventMutex(app('cache')), "'php' 'artisan' inspire");

    expect(static fn () => event(new ScheduledTaskFinished($event, 0.1)))->not->toThrow(Throwable::class)
        ->and(ScheduleRuns::all())->toBe([]);
});

it('registers the schedule listeners only with the agent on', function (): void {
    $this->rebootWith();

    expect(app('events')->getRawListeners()[ScheduledTaskFinished::class] ?? [])->not->toContain([ScheduleRuns::class, 'finished']);

    $this->bootAgent();
    $raw = app('events')->getRawListeners();

    expect($raw[ScheduledTaskFinished::class] ?? [])->toContain([ScheduleRuns::class, 'finished'])
        ->and($raw[ScheduledBackgroundTaskFinished::class] ?? [])->toContain([ScheduleRuns::class, 'backgroundFinished'])
        ->and($raw[ScheduledTaskFailed::class] ?? [])->toContain([ScheduleRuns::class, 'failed'])
        ->and($raw[ScheduledTaskSkipped::class] ?? [])->toContain([ScheduleRuns::class, 'skipped']);
});

it('describes the app without env values', function (): void {
    $this->bootAgent(config: ['ops.agent.deploy_commit' => 'ABCDEF1']);

    $response = $this->agentGet('v1/app');

    $response->assertOk()->assertJsonPath('state', 'ok')
        ->assertJsonPath('data.env', app()->environment())
        ->assertJsonPath('data.laravel', app()->version())
        ->assertJsonPath('data.php', PHP_VERSION)
        ->assertJsonPath('data.deploy_commit', 'abcdef1');

    expect(array_keys($response->json('data')))->toBe(['env', 'laravel', 'php', 'package', 'deploy_commit']);

    config()->set('ops.agent.deploy_commit', SECRET);

    $response = $this->agentGet('v1/app');

    $response->assertJsonPath('data.deploy_commit', null);
    expect($response->getContent())->not->toContain(SECRET);
});

it('needs the read scope, from the grant and from the cap', function (string $route) use ($noFailedJobs): void {
    $this->bootAgent(grants: ['apm'], config: $noFailedJobs);
    $response = $this->agentGet("v1/{$route}");
    $response->assertStatus(403)->assertJsonPath('state', 'refused');
    $this->assertAgentSigned($response);

    $this->bootAgent(cap: ['apm', 'act:queues', 'act:cache', 'act:artisan'], config: $noFailedJobs);
    $this->agentGet("v1/{$route}")->assertStatus(403)->assertJsonPath('state', 'refused');
    expect(AuditEntry::query()->count())->toBe(0);

    $this->bootAgent(cap: ['read', 'apm'], grants: ['read'], config: $noFailedJobs);
    $this->agentGet("v1/{$route}")->assertOk();
})->with(['health', 'queues', 'cache', 'database', 'schedule', 'horizon', 'app']);
