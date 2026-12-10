<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Connectors\ConnectorInterface as QueueConnector;
use Illuminate\Queue\NullQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use LaravelAwsOps\Exceptions\TelemetryWriteFailed;
use LaravelAwsOps\Support\Requirements;
use LaravelAwsOps\Telemetry\TelemetryCounter;
use LaravelAwsOps\Telemetry\TelemetryCounters;
use LaravelAwsOps\Tests\Support\InteractsWithTelemetry;

/*
 * ops:telemetry:status: whether telemetry is on and why, the queue, pending,
 * written, dropped and failed batches and the last write, never a secret.
 */

uses(InteractsWithTelemetry::class);

afterEach(fn () => $this->flushTelemetry());

it('says why telemetry is off', function (): void {
    $exit = Artisan::call('ops:telemetry:status');

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('Telemetry: off')
        ->toContain('OPS_TELEMETRY_ENABLED');
});

it('names the missing packages and how to add them', function (): void {
    Requirements::detectNightOwlUsing(static fn (): bool => false);
    $this->bootTelemetry();

    $exit = Artisan::call('ops:telemetry:status');

    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('Telemetry: off')
        ->toContain('nightowl/agent 2.4.8')
        ->toContain('composer require')
        ->toContain('https://github.com/henriksan/nightowl-agent');
});

it('shows queue, pending, counters and the last write when wired', function (): void {
    $this->bootTelemetry();
    $this->insertTelemetryRows(2);

    $counters = app(TelemetryCounters::class);
    $counters->bump(TelemetryCounter::DroppedBackpressure, 3);
    $counters->bump(TelemetryCounter::Failed);
    $counters->bump(TelemetryCounter::Ambiguous, 2);
    $counters->bump(TelemetryCounter::DroppedRecords, 5);
    $counters->bump(TelemetryCounter::SampledOut, 6);
    $counters->bump(TelemetryCounter::SelfExcluded, 7);
    $counters->bump(TelemetryCounter::IngestErrors, 8);
    $counters->bump(TelemetryCounter::DuplicatesSkipped, 9);

    Carbon::setTestNow(Carbon::parse('2026-12-03 10:20:30', 'UTC'));
    $counters->recordWrite(10);

    $exit = Artisan::call('ops:telemetry:status');
    Carbon::setTestNow();

    expect($exit)->toBe(0)
        ->and(Artisan::output())->toContain('Telemetry: on')
        ->toContain('database / ops-telemetry')
        ->toContain('Pending batches: 2 (limit 10000)')
        ->toContain('backpressure 3')
        ->toContain('failed 1')
        ->toContain('ambiguous 2')
        ->toContain('over the record cap 5 records')
        ->toContain('sampled out 6')
        ->toContain('own executions 7')
        ->toContain('ingest 8')
        ->toContain('duplicates skipped 9')
        ->toContain('Written: 1 batches, 10 records')
        ->toContain('2026-12-03 10:20:30 UTC')
        ->toContain('Last error: none');
});

it('shows pending as unavailable when the queue is down', function (): void {
    $this->bootTelemetry([
        'queue.connections.telemetry-down' => ['driver' => 'redis', 'connection' => 'not-configured', 'queue' => 'default'],
        'ops.telemetry.connection' => 'telemetry-down',
    ]);

    Artisan::call('ops:telemetry:status');
    $output = Artisan::output();

    expect($output)->toContain('Pending batches: unavailable ('.InvalidArgumentException::class.')')
        ->not->toContain('not-configured] not configured');
});

it('never prints secrets', function (): void {
    $this->bootTelemetry([
        'nightowl.database.password' => 'pg-secret-123',
        'database.redis.default.password' => 'redis-secret-456',
    ]);

    app(TelemetryCounters::class)->recordError(new RuntimeException('password=pg-secret-123'));

    Artisan::call('ops:telemetry:status');
    $output = Artisan::output();

    expect($output)->toContain('Last error: '.RuntimeException::class.' at ')
        ->not->toContain('pg-secret-123')
        ->not->toContain('redis-secret-456');
});

it('warns about a per-process claims store', function (): void {
    $this->bootTelemetry([
        'cache.stores.claims' => ['driver' => 'array'],
        'ops.telemetry.cache_store' => 'claims',
    ]);

    Artisan::call('ops:telemetry:status');

    expect(Artisan::output())->toContain('Claims store: claims (array)')
        ->toContain('claims do not survive the process: redelivered batches may be written twice');
});

it('does not warn with the database store', function (): void {
    $this->bootTelemetry([
        'cache.stores.claims' => ['driver' => 'database', 'connection' => 'testing', 'table' => 'cache'],
        'ops.telemetry.cache_store' => 'claims',
    ]);

    Schema::connection('testing')->create('cache', static function (Blueprint $table): void {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->integer('expiration');
    });

    app(TelemetryCounters::class)->bump(TelemetryCounter::Failed, 4);

    Artisan::call('ops:telemetry:status');

    expect(Artisan::output())->toContain('Claims store: claims (database)')
        ->toContain('failed 4')
        ->not->toContain('Warning')
        ->not->toContain('do not survive');
});

it('shows the last error as its class and SQLSTATE only', function (): void {
    $this->bootTelemetry();

    $previous = new PDOException('SQLSTATE[57P01]: terminating connection; host=db.internal password=SECRET');
    app(TelemetryCounters::class)->recordError(TelemetryWriteFailed::fromWriter($previous, true, '57P01', 'nightowl_requests'));

    Artisan::call('ops:telemetry:status');
    $output = Artisan::output();

    expect($output)->toContain('Last error: '.TelemetryWriteFailed::class.' (57P01) at ')
        ->not->toContain('SECRET')
        ->not->toContain('db.internal')
        ->not->toContain('terminating');
});

it('never prints a database secret or a queue error message', function (): void {
    $this->bootTelemetry([
        'nightowl.database.host' => 'db.internal',
        'nightowl.database.password' => 'SECRET',
        'queue.connections.exploding' => ['driver' => 'exploding', 'queue' => 'default'],
        'ops.telemetry.connection' => 'exploding',
    ]);

    app('queue')->addConnector('exploding', static fn (): QueueConnector => new class implements QueueConnector
    {
        public function connect(array $config): Queue
        {
            return new class extends NullQueue
            {
                public function size($queue = null): int
                {
                    throw new RuntimeException('size failed on redis://:SECRET@db.internal:6379');
                }
            };
        }
    });

    Artisan::call('ops:telemetry:status');
    $output = Artisan::output();

    expect($output)->toContain('Pending batches: unavailable ('.RuntimeException::class.')')
        ->toContain('exploding / ops-telemetry (driver exploding)')
        ->not->toContain('SECRET')
        ->not->toContain('db.internal');
});

it('works with both roles off', function (): void {
    $this->bootTelemetry();

    expect(config('ops.agent.enabled'))->toBeFalse()
        ->and(config('ops.console.enabled'))->toBeFalse()
        ->and(Artisan::all())->toHaveKey('ops:telemetry:status')
        ->and(Artisan::call('ops:telemetry:status'))->toBe(0)
        ->and(Artisan::output())->toContain('Telemetry: on');
});
