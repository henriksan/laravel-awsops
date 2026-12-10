<?php

declare(strict_types=1);

use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\SyncQueue;
use LaravelAwsOps\Contracts\TelemetryWriter;
use LaravelAwsOps\Exceptions\TelemetryWriteFailed;
use LaravelAwsOps\Telemetry\BatchClaims;
use LaravelAwsOps\Telemetry\BatchCodec;
use LaravelAwsOps\Telemetry\ClaimResult;
use LaravelAwsOps\Telemetry\TelemetryCounters;
use LaravelAwsOps\Telemetry\WriteTelemetryBatch;
use LaravelAwsOps\Tests\Support\RecordingTelemetryWriter;

beforeEach(function (): void {
    config()->set('cache.stores.telemetry', ['driver' => 'array']);
    config()->set('cache.stores.broken', ['driver' => 'redis', 'connection' => 'missing']);
    config()->set('ops.telemetry.cache_store', 'telemetry');

    $this->writer = new RecordingTelemetryWriter;
    app()->instance(TelemetryWriter::class, $this->writer);

    $this->records = [
        ['t' => 'request', 'trace_id' => 't-1', 'url' => 'https://example.test/'],
        ['t' => 'query', 'trace_id' => 't-1', 'sql' => 'select 1'],
    ];

    $records = $this->records;
    $this->job = static fn (string $id = 'batch-1', ?string $payload = null): WriteTelemetryBatch => new WriteTelemetryBatch($id, $payload ?? BatchCodec::encode($records), count($records));

    /** @return array<string, int|null> */
    $this->counts = static fn (): array => TelemetryCounters::fromConfig(app())->all();

    $this->handle = static function (WriteTelemetryBatch $job): ?Throwable {
        try {
            app()->call([$job, 'handle']);
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    };
});

it('is shaped for a low-priority retrying queue', function (): void {
    $job = ($this->job)();

    expect($job)->toBeInstanceOf(ShouldQueue::class)
        ->and($job->tries)->toBe(3)
        ->and($job->backoff())->toBe([10, 60])
        ->and($job->timeout)->toBe(120)
        ->and(mb_check_encoding($job->payload, 'ASCII'))->toBeTrue()
        ->and(preg_match('/^[A-Za-z0-9+\/=]+$/', $job->payload))->toBe(1);
});

it('serializes into a queue payload that is plain JSON', function (): void {
    $queue = new SyncQueue;
    $queue->setContainer(app());
    $json = (fn () => $this->createPayload(...func_get_args()))->call($queue, ($this->job)(), 'ops-telemetry');

    $decoded = json_decode($json, true);

    expect($decoded)->toBeArray()
        ->and($decoded['data']['commandName'])->toBe(WriteTelemetryBatch::class)
        ->and(mb_check_encoding($json, 'UTF-8'))->toBeTrue()
        ->and(str_contains($json, "\x1f\x8b"))->toBeFalse();
});

it('writes a batch once', function (): void {
    expect(($this->handle)(($this->job)()))->toBeNull()
        ->and($this->writer->batches)->toBe([$this->records]);

    $counts = ($this->counts)();
    expect($counts['written_batches'])->toBe(1)
        ->and($counts['written_records'])->toBe(2)
        ->and(TelemetryCounters::fromConfig(app())->lastWrite())->not->toBeNull()
        ->and(BatchClaims::fromConfig(app())->claim('batch-1'))->toBe(ClaimResult::Written);
});

it('skips a redelivered batch that was written', function (): void {
    $job = ($this->job)();

    ($this->handle)($job);
    ($this->handle)(unserialize(serialize($job)));

    expect($this->writer->calls)->toBe(1)
        ->and(($this->counts)()['duplicates_skipped'])->toBe(1);
});

it('releases the claim only for a proven rollback and then writes once', function (): void {
    $this->writer->then(new TelemetryWriteFailed('rolled back', retryable: true), null);
    $job = ($this->job)();

    expect(($this->handle)($job))->toBeInstanceOf(TelemetryWriteFailed::class)
        ->and(($this->handle)($job))->toBeNull()
        ->and($this->writer->batches)->toHaveCount(1)
        ->and(($this->counts)()['written_batches'])->toBe(1);
});

it('keeps the claim on an ambiguous failure and never retries it', function (): void {
    $this->writer->then(new TelemetryWriteFailed('lost', retryable: false, sqlstate: '08006'));
    $job = ($this->job)();

    expect(($this->handle)($job))->toBeNull()
        ->and(($this->counts)()['ambiguous'])->toBe(1)
        ->and(TelemetryCounters::fromConfig(app())->lastError()['sqlstate'])->toBe('08006');

    expect(($this->handle)(unserialize(serialize($job))))->toBeNull()
        ->and($this->writer->calls)->toBe(1)
        ->and(($this->counts)()['duplicates_skipped'])->toBe(1)
        ->and(($this->counts)()['ambiguous'])->toBe(1);
});

it('keeps the claim when anything unexpected stops the write', function (): void {
    $this->writer->then(new RuntimeException('boom'));
    $job = ($this->job)();

    expect(($this->handle)($job))->toBeInstanceOf(RuntimeException::class);

    expect(($this->handle)(unserialize(serialize($job))))->toBeNull()
        ->and($this->writer->calls)->toBe(1)
        ->and(($this->counts)()['ambiguous'])->toBe(1);
});

it('fails a corrupt batch without retrying or claiming', function (): void {
    $job = ($this->job)(payload: 'not-base64!')->withFakeQueueInteractions();

    expect(($this->handle)($job))->toBeNull();

    $job->assertFailed();

    expect($this->writer->calls)->toBe(0)
        ->and(BatchClaims::fromConfig(app())->claim('batch-1'))->toBe(ClaimResult::Claimed);

    $job->failed(TelemetryWriteFailed::corrupt());

    expect(($this->counts)()['failed'])->toBe(1);
});

it('retries rather than writes unclaimed when the claim store is down', function (): void {
    config()->set('ops.telemetry.cache_store', 'broken');

    expect(($this->handle)(($this->job)()))->toBeInstanceOf(Throwable::class)
        ->and($this->writer->calls)->toBe(0);
});

it('never throws from failed()', function (): void {
    app()->instance(TelemetryCounters::class, new TelemetryCounters(
        new class implements Factory
        {
            public function store($name = null): never
            {
                throw new RuntimeException('store down');
            }
        },
        null,
    ));

    ($this->job)()->failed(new RuntimeException('boom'));

    expect(true)->toBeTrue();

    app()->forgetInstance(TelemetryCounters::class);
    ($this->job)()->failed(new RuntimeException('boom'));

    expect(($this->counts)()['failed'])->toBe(1);
});

it('keeps only the class and SQLSTATE in failed()', function (): void {
    ($this->job)()->failed(new TelemetryWriteFailed('duplicate key: secret-row-value', retryable: false, sqlstate: '23505'));

    $error = TelemetryCounters::fromConfig(app())->lastError();

    expect($error['class'])->toBe(TelemetryWriteFailed::class)
        ->and($error['sqlstate'])->toBe('23505')
        ->and(array_keys($error))->toBe(['class', 'sqlstate', 'at'])
        ->and(json_encode($error))->not->toContain('secret-row-value');
});

it('treats NightwatchBridge::dontSample as a safe no-op without Nightwatch', function (): void {
    expect(app()->bound('Laravel\\Nightwatch\\Core'))->toBeFalse()
        ->and(($this->handle)(($this->job)()))->toBeNull()
        ->and($this->writer->batches)->toHaveCount(1);
});
