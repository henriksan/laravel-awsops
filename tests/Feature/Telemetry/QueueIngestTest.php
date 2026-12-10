<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Event;
use LaravelAwsOps\Telemetry\QueueIngest;
use LaravelAwsOps\Telemetry\TelemetryConfig;
use LaravelAwsOps\Telemetry\TelemetryCounter;
use LaravelAwsOps\Telemetry\TelemetryCounters;
use LaravelAwsOps\Telemetry\TelemetrySampler;
use LaravelAwsOps\Telemetry\WriteTelemetryBatch;
use LaravelAwsOps\Tests\Support\InteractsWithTelemetry;

uses(InteractsWithTelemetry::class);

afterEach(fn () => $this->flushTelemetry());

it('buffers until digest and pushes one batch', function (): void {
    $this->bootTelemetry(nightwatch: false);
    $records = [$this->telemetryRecord('request'), $this->telemetryRecord('query'), $this->telemetryRecord('query')];

    foreach ($records as $record) {
        app(QueueIngest::class)->write($record);
    }

    expect($this->telemetryRows())->toHaveCount(0);

    app(QueueIngest::class)->digest();

    $rows = $this->telemetryRows();
    $payload = json_decode((string) $rows[0]->payload, true);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->queue)->toBe('ops-telemetry')
        ->and($payload['displayName'])->toBe(WriteTelemetryBatch::class)
        ->and($this->pushedBatches()[0])->toBe($records)
        ->and(app(QueueIngest::class)->pending())->toBe(0);
});

it('never digests when Nightwatch says the buffer is full', function (): void {
    $this->bootTelemetry(nightwatch: false);
    app(QueueIngest::class)->shouldDigestWhenBufferIsFull(true);

    for ($i = 0; $i < 1200; $i++) {
        app(QueueIngest::class)->write($this->telemetryRecord('query'));
    }

    expect($this->telemetryRows())->toHaveCount(0);

    app(QueueIngest::class)->digest();

    expect($this->telemetryRows())->toHaveCount(1)
        ->and($this->pushedBatches()[0])->toHaveCount(1200);
});

it('discards on flush', function (): void {
    $this->bootTelemetry(nightwatch: false);

    app(QueueIngest::class)->write($this->telemetryRecord('query'));
    app(QueueIngest::class)->flush();
    app(QueueIngest::class)->digest();

    expect($this->telemetryRows())->toHaveCount(0);

    foreach (TelemetryCounter::cases() as $counter) {
        expect($this->counter($counter))->toBe(0, $counter->value);
    }
});

it('pushes nothing for an empty execution', function (): void {
    $this->bootTelemetry(nightwatch: false);

    app(QueueIngest::class)->digest();

    expect($this->telemetryRows())->toHaveCount(0);
});

it('keeps writeNow in the same batch', function (): void {
    $this->bootTelemetry(nightwatch: false);
    $request = $this->telemetryRecord('request');
    $exception = $this->telemetryRecord('exception');

    app(QueueIngest::class)->write($request);
    app(QueueIngest::class)->writeNow($exception);

    expect($this->telemetryRows())->toHaveCount(0);

    app(QueueIngest::class)->digest();

    expect($this->telemetryRows())->toHaveCount(1)
        ->and($this->pushedBatches()[0])->toBe([$request, $exception]);
});

it('pushes an undigested urgent record at shutdown, and nothing else', function (): void {
    $this->bootTelemetry(nightwatch: false);
    $exception = $this->telemetryRecord('exception');

    app(QueueIngest::class)->writeNow($exception);
    app(QueueIngest::class)->pushLeftovers();

    expect($this->telemetryRows())->toHaveCount(1)
        ->and($this->pushedBatches()[0])->toBe([$exception]);

    $fresh = QueueIngest::fromContainer(app());
    $fresh->write($this->telemetryRecord('query'));
    $fresh->pushLeftovers();

    expect($this->telemetryRows())->toHaveCount(1)
        ->and($fresh->pending())->toBe(1);
});

it('caps the batch without splitting it', function (): void {
    $this->bootTelemetry(['ops.telemetry.max_batch_records' => 100], nightwatch: false);

    for ($i = 0; $i < 150; $i++) {
        app(QueueIngest::class)->write($this->telemetryRecord('query'));
    }
    app(QueueIngest::class)->write($request = $this->telemetryRecord('request'));
    app(QueueIngest::class)->write($exception = $this->telemetryRecord('exception'));
    app(QueueIngest::class)->digest();

    $batch = $this->pushedBatches()[0];
    $types = array_count_values(array_column($batch, 't'));

    expect($this->telemetryRows())->toHaveCount(1)
        ->and($batch)->toHaveCount(102)
        ->and($types)->toBe(['query' => 100, 'request' => 1, 'exception' => 1])
        ->and($batch)->toContain($request)
        ->and($batch)->toContain($exception)
        ->and($this->counter(TelemetryCounter::DroppedRecords))->toBe(50);
});

it('drops and counts when the queue holds more than max_pending', function (): void {
    $this->bootTelemetry(['ops.telemetry.max_pending' => 3], nightwatch: false);
    $this->insertTelemetryRows(3);

    app(QueueIngest::class)->write($this->telemetryRecord('query'));
    app(QueueIngest::class)->digest();

    expect($this->telemetryRows())->toHaveCount(4)
        ->and($this->counter(TelemetryCounter::DroppedBackpressure))->toBe(0);

    app(QueueIngest::class)->write($this->telemetryRecord('query'));
    app(QueueIngest::class)->digest();

    expect($this->telemetryRows())->toHaveCount(4)
        ->and($this->counter(TelemetryCounter::DroppedBackpressure))->toBe(1);
});

it('fails open when the queue is down', function (): void {
    $this->bootTelemetry([
        'queue.connections.telemetry-down' => ['driver' => 'redis', 'connection' => 'not-configured', 'queue' => 'default'],
        'ops.telemetry.connection' => 'telemetry-down',
    ], nightwatch: false);

    app(QueueIngest::class)->write($this->telemetryRecord('query'));
    app(QueueIngest::class)->digest();

    expect($this->counter(TelemetryCounter::IngestErrors))->toBe(1)
        ->and(app(TelemetryCounters::class)->lastError()['class'] ?? null)->toBe(InvalidArgumentException::class)
        ->and(app(QueueIngest::class)->pending())->toBe(0)
        ->and($this->telemetryRows())->toHaveCount(0);
});

it('backs off for five seconds after a failure', function (): void {
    $this->bootTelemetry(nightwatch: false);

    $spy = new class implements QueueFactory
    {
        public int $calls = 0;

        public function connection($name = null): Queue
        {
            $this->calls++;

            throw new RuntimeException('queue down');
        }
    };

    $config = TelemetryConfig::fromConfig(config());
    $ingest = new QueueIngest($spy, $config, TelemetrySampler::fromConfig($config), app(TelemetryCounters::class));

    $ingest->write($this->telemetryRecord('query'));
    $ingest->digest();

    expect($spy->calls)->toBe(1)
        ->and($this->counter(TelemetryCounter::IngestErrors))->toBe(1);

    $this->travel(2)->seconds();
    $ingest->write($this->telemetryRecord('query'));
    $ingest->digest();

    expect($spy->calls)->toBe(1)
        ->and($this->counter(TelemetryCounter::IngestErrors))->toBe(2);

    $this->travel(6)->seconds();
    $ingest->write($this->telemetryRecord('query'));
    $ingest->digest();

    expect($spy->calls)->toBe(2)
        ->and($this->counter(TelemetryCounter::IngestErrors))->toBe(3);
});

it('refuses a sync connection and never writes inline', function (): void {
    $this->bootTelemetry(['ops.telemetry.connection' => 'sync'], nightwatch: false);

    expect(config('queue.connections.sync.driver'))->toBe('sync');

    app(QueueIngest::class)->write($this->telemetryRecord('query'));
    app(QueueIngest::class)->digest();

    expect($this->telemetryRows())->toHaveCount(0)
        ->and($this->telemetryWriter->calls)->toBe(0)
        ->and($this->counter(TelemetryCounter::IngestErrors))->toBe(1);
});

it('still pushes when the counters\' store is down', function (): void {
    $this->bootTelemetry([
        'cache.stores.broken' => ['driver' => 'redis', 'connection' => 'not-configured'],
        'ops.telemetry.cache_store' => 'broken',
        'ops.telemetry.sampling.requests' => 0,
    ], nightwatch: false);

    app(QueueIngest::class)->write($this->telemetryRecord('request'));
    app(QueueIngest::class)->digest();

    expect($this->telemetryRows())->toHaveCount(0);

    app(QueueIngest::class)->write($query = $this->telemetryRecord('query'));
    app(QueueIngest::class)->digest();

    expect($this->telemetryRows())->toHaveCount(1)
        ->and($this->pushedBatches()[0])->toBe([$query])
        ->and($this->counter(TelemetryCounter::SampledOut))->toBeNull();
});

it('drops records written by its own push', function (): void {
    $this->bootTelemetry(nightwatch: false);
    $heard = 0;

    Event::listen(JobQueued::class, function () use (&$heard): void {
        $heard++;
        app(QueueIngest::class)->write($this->telemetryRecord('queued-job'));
    });

    app(QueueIngest::class)->write($this->telemetryRecord('query'));
    app(QueueIngest::class)->digest();

    expect($heard)->toBe(1)
        ->and($this->telemetryRows())->toHaveCount(1)
        ->and(app(QueueIngest::class)->pending())->toBe(0);
});

it('never queues a batch about the telemetry job itself', function (): void {
    $this->bootTelemetry(nightwatch: false);

    app(QueueIngest::class)->write($this->telemetryRecord('job-attempt', ['name' => WriteTelemetryBatch::class]));
    app(QueueIngest::class)->write($this->telemetryRecord('query'));
    app(QueueIngest::class)->digest();

    expect($this->telemetryRows())->toHaveCount(0)
        ->and($this->counter(TelemetryCounter::SelfExcluded))->toBe(1);

    app(QueueIngest::class)->write($this->telemetryRecord('job-attempt', ['name' => 'App\\Jobs\\Other']));
    app(QueueIngest::class)->write($this->telemetryRecord('query'));
    app(QueueIngest::class)->digest();

    expect($this->telemetryRows())->toHaveCount(1)
        ->and($this->counter(TelemetryCounter::SelfExcluded))->toBe(1);
});

it('runs the push through the quiet hook', function (): void {
    $this->bootTelemetry(['ops.telemetry.sampling.requests' => 0], nightwatch: false);
    $calls = 0;
    app(QueueIngest::class)->useQuietly(function (callable $callback) use (&$calls): mixed {
        $calls++;

        return $callback();
    });

    app(QueueIngest::class)->digest(); // empty
    app(QueueIngest::class)->write($this->telemetryRecord('request'));
    app(QueueIngest::class)->digest(); // sampled out
    app(QueueIngest::class)->write($this->telemetryRecord('job-attempt', ['name' => WriteTelemetryBatch::class]));
    app(QueueIngest::class)->digest(); // self-excluded

    expect($calls)->toBe(0);

    app(QueueIngest::class)->write($this->telemetryRecord('query'));
    app(QueueIngest::class)->digest(); // pushed

    expect($calls)->toBe(1)
        ->and($this->telemetryRows())->toHaveCount(1);
});

it('drops records written from inside the quiet hook and keeps the batch unchanged', function (): void {
    $this->bootTelemetry(nightwatch: false);
    $ingest = app(QueueIngest::class);
    $inside = 0;

    // The push queues the job inside the quiet hook; whatever the hook's
    // callback records meanwhile (here: on JobQueued) lands while pushing.
    $ingest->useQuietly(function (callable $callback) use ($ingest, &$inside): mixed {
        Event::listen(JobQueued::class, function () use ($ingest, &$inside): void {
            $inside++;
            $ingest->write($this->telemetryRecord('queued-job'));
            $ingest->writeNow($this->telemetryRecord('exception'));
        });

        return $callback();
    });

    $records = [$this->telemetryRecord('request'), $this->telemetryRecord('query')];

    foreach ($records as $record) {
        $ingest->write($record);
    }
    $ingest->digest();

    expect($inside)->toBe(1)
        ->and($this->telemetryRows())->toHaveCount(1)
        ->and($this->pushedBatches()[0])->toBe($records)
        ->and($ingest->pending())->toBe(0);

    $ingest->pushLeftovers();

    expect($this->telemetryRows())->toHaveCount(1);
});

it('ping() reports a broken queue instead of swallowing it', function (): void {
    $this->bootTelemetry([
        'queue.connections.telemetry-down' => ['driver' => 'redis', 'connection' => 'not-configured', 'queue' => 'default'],
    ], nightwatch: false);

    app(QueueIngest::class)->ping();

    config()->set('ops.telemetry.connection', 'telemetry-down');
    expect(fn () => QueueIngest::fromContainer(app())->ping())->toThrow(InvalidArgumentException::class, 'not configured');

    config()->set('ops.telemetry.connection', 'sync');
    expect(fn () => QueueIngest::fromContainer(app())->ping())->toThrow(RuntimeException::class, 'sync driver');
});

it('samples a batch by its root record', function (): void {
    $rates = ['requests' => 1.0, 'commands' => 1.0, 'jobs' => 1.0, 'scheduled_tasks' => 1.0, 'exceptions' => 0.0];
    $sampler = static fn (array $override, float $roll = 0.99): TelemetrySampler => new TelemetrySampler([...$rates, ...$override], static fn (): float => $roll);
    $request = [$this->telemetryRecord('request'), $this->telemetryRecord('query')];

    expect($sampler(['requests' => 0.0])->keep($request))->toBeFalse()
        ->and($sampler(['commands' => 0.0])->keep($request))->toBeTrue()
        ->and($sampler(['requests' => 0.0, 'exceptions' => 1.0])->keep([...$request, $this->telemetryRecord('exception')]))->toBeTrue()
        ->and($sampler(['requests' => 0.0, 'exceptions' => 1.0])->keep($request))->toBeFalse()
        ->and($sampler(['requests' => 0.5], 0.4)->keep($request))->toBeTrue()
        ->and($sampler(['requests' => 0.5], 0.6)->keep($request))->toBeFalse()
        ->and($sampler(['requests' => 0.0, 'commands' => 0.0, 'jobs' => 0.0, 'scheduled_tasks' => 0.0])->keep([$this->telemetryRecord('query')]))->toBeTrue()
        // precedence: request wins over command
        ->and($sampler(['requests' => 0.0])->keep([$this->telemetryRecord('command'), $this->telemetryRecord('request')]))->toBeFalse()
        ->and($sampler(['commands' => 0.0])->keep([$this->telemetryRecord('command'), $this->telemetryRecord('request')]))->toBeTrue();
});

it('samples once against the higher of the root and exception rates', function (): void {
    $rates = ['requests' => 0.2, 'commands' => 1.0, 'jobs' => 1.0, 'scheduled_tasks' => 1.0, 'exceptions' => 0.6];
    $rolls = 0;
    $sampler = static function (float $roll) use ($rates, &$rolls): TelemetrySampler {
        return new TelemetrySampler($rates, static function () use ($roll, &$rolls): float {
            $rolls++;

            return $roll;
        });
    };
    $request = [$this->telemetryRecord('request'), $this->telemetryRecord('exception')];

    expect($sampler(0.5)->keep($request))->toBeTrue()
        ->and($sampler(0.7)->keep($request))->toBeFalse()
        ->and($sampler(0.1)->keep([$this->telemetryRecord('request')]))->toBeTrue()
        ->and($sampler(0.3)->keep([$this->telemetryRecord('request')]))->toBeFalse()
        ->and($rolls)->toBe(4);
});

it('keeps at rate 1.0 and drops at rate 0.0 whatever the roll', function (): void {
    $request = [$this->telemetryRecord('request')];
    $almostOne = 1.0 - PHP_FLOAT_EPSILON;

    expect((new TelemetrySampler(['requests' => 1.0], static fn (): float => $almostOne))->keep($request))->toBeTrue()
        ->and((new TelemetrySampler(['requests' => 1.0], static fn (): float => 0.999999))->keep($request))->toBeTrue()
        ->and((new TelemetrySampler(['requests' => 0.0, 'exceptions' => 0.0], static fn (): float => 0.0))->keep($request))->toBeFalse()
        ->and((new TelemetrySampler(['jobs' => 0.0]))->keep([$this->telemetryRecord('job-attempt', ['name' => 'App\\Jobs\\X'])]))->toBeFalse();

    $default = new TelemetrySampler(['requests' => 0.5]);
    $kept = 0;

    for ($i = 0; $i < 2000; $i++) {
        $kept += $default->keep($request) ? 1 : 0;
    }

    expect($kept)->toBeGreaterThan(800)->toBeLessThan(1200);
});

it('pushes a sampled-out request that carries an exception at the exceptions rate', function (): void {
    $this->bootTelemetry(['ops.telemetry.sampling.requests' => 0, 'ops.telemetry.sampling.exceptions' => 1], nightwatch: false);

    app(QueueIngest::class)->write($request = $this->telemetryRecord('request'));
    app(QueueIngest::class)->write($exception = $this->telemetryRecord('exception'));
    app(QueueIngest::class)->digest();

    expect($this->telemetryRows())->toHaveCount(1)
        ->and($this->pushedBatches()[0])->toBe([$request, $exception])
        ->and($this->counter(TelemetryCounter::SampledOut))->toBe(0);
});

it('counts an ops sampling drop', function (): void {
    $this->bootTelemetry(['ops.telemetry.sampling.requests' => 0], nightwatch: false);

    app(QueueIngest::class)->write($this->telemetryRecord('request'));
    app(QueueIngest::class)->digest();

    expect($this->telemetryRows())->toHaveCount(0)
        ->and($this->counter(TelemetryCounter::SampledOut))->toBe(1);
});
