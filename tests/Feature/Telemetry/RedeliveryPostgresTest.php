<?php

declare(strict_types=1);

use LaravelAwsOps\Contracts\TelemetryWriter;
use LaravelAwsOps\Exceptions\TelemetryWriteFailed;
use LaravelAwsOps\Telemetry\BatchCodec;
use LaravelAwsOps\Telemetry\NightOwlWriter;
use LaravelAwsOps\Telemetry\TelemetryCounter;
use LaravelAwsOps\Telemetry\TelemetryCounters;
use LaravelAwsOps\Telemetry\WriteTelemetryBatch;
use LaravelAwsOps\Tests\Support\InteractsWithNightOwlPostgres;
use LaravelAwsOps\Tests\Support\KillsAfterCommitWriter;
use LaravelAwsOps\Tests\Support\RecordingTelemetryWriter;
use LaravelAwsOps\Tests\Support\StopsAfterCommitWriter;
use LaravelAwsOps\Tests\Support\WorkerStopped;

/*
 * D6 against PostgreSQL: a batch is claimed before it is written, so a
 * redelivery never writes it twice, and only a worker that dies
 * mid-transaction loses its batch (counted as ambiguous). Every case compares
 * the raw rows and the request rollup's call_count. Skipped with the reason
 * unless OPS_TEST_PGSQL_DATABASE is set; the forking cases also need pcntl
 * and posix.
 */

uses(InteractsWithNightOwlPostgres::class);

afterEach(fn () => $this->tearDownNightOwlPostgres());

beforeEach(function (): void {
    /** The request fixture as one queued telemetry batch. */
    $this->batch = function (): WriteTelemetryBatch {
        $records = $this->fixture('request');

        return new WriteTelemetryBatch('redelivery-'.bin2hex(random_bytes(6)), BatchCodec::encode($records), count($records));
    };

    /** What a queue redelivers: a fresh copy of the serialized job. */
    $this->redeliver = static fn (WriteTelemetryBatch $job): WriteTelemetryBatch => unserialize(serialize($job));

    $this->handle = static fn (WriteTelemetryBatch $job): mixed => app()->call([$job, 'handle']);

    $this->counter = static fn (TelemetryCounter $counter): ?int => TelemetryCounters::fromConfig(app())->all()[$counter->value];
});

it('never writes a batch twice when the worker stops right after COMMIT', function (): void {
    $this->setUpNightOwlPostgres();
    $job = ($this->batch)();

    app()->instance(TelemetryWriter::class, new StopsAfterCommitWriter(new NightOwlWriter));

    expect(fn () => ($this->handle)($job))->toThrow(WorkerStopped::class);
    expect($this->rows('nightowl_requests_v2'))->toBe(1)
        ->and($this->requestCalls())->toBe(1);

    app()->instance(TelemetryWriter::class, new NightOwlWriter);
    ($this->handle)(($this->redeliver)($job));

    expect($this->rows('nightowl_requests_v2'))->toBe(1)
        ->and($this->requestCalls())->toBe(1)
        ->and(($this->counter)(TelemetryCounter::Ambiguous))->toBe(1);
});

it('never writes a batch twice when the worker process is killed right after COMMIT', function (): void {
    $this->needsFork();
    $this->setUpNightOwlPostgres();
    $job = ($this->batch)();

    $pid = pcntl_fork();

    if ($pid === 0) {
        // The child leaves only by SIGKILL: no shutdown handler or destructor
        // runs, so the parent's connections stay open.
        try {
            app()->instance(TelemetryWriter::class, new KillsAfterCommitWriter(new NightOwlWriter));
            ($this->handle)($job);
        } finally {
            posix_kill(posix_getpid(), SIGKILL);
        }
    }

    expect($pid)->toBeGreaterThan(0);

    pcntl_waitpid($pid, $status);

    expect(pcntl_wifsignaled($status))->toBeTrue()
        ->and(pcntl_wtermsig($status))->toBe(SIGKILL)
        ->and($this->rows('nightowl_requests_v2'))->toBe(1)
        ->and($this->requestCalls())->toBe(1);

    ($this->handle)(($this->redeliver)($job));

    expect($this->rows('nightowl_requests_v2'))->toBe(1)
        ->and($this->requestCalls())->toBe(1)
        ->and(($this->counter)(TelemetryCounter::Ambiguous))->toBe(1);
});

it('skips a batch that was fully written and then redelivered', function (): void {
    $this->setUpNightOwlPostgres();
    $job = ($this->batch)();

    ($this->handle)($job);
    ($this->handle)(($this->redeliver)($job));

    expect($this->rows('nightowl_requests_v2'))->toBe(1)
        ->and($this->requestCalls())->toBe(1)
        ->and(($this->counter)(TelemetryCounter::DuplicatesSkipped))->toBe(1);
});

it('retries a rolled-back batch and writes it exactly once', function (): void {
    $this->setUpNightOwlPostgres(['nightowl.drain_connection.lock_timeout_ms' => 200]);
    $job = ($this->batch)();
    $lock = $this->lockTable('nightowl_requests_v2');

    try {
        ($this->handle)($job);
        $thrown = null;
    } catch (TelemetryWriteFailed $e) {
        $thrown = $e;
    } finally {
        $lock->rollBack();
    }

    expect($thrown)->toBeInstanceOf(TelemetryWriteFailed::class)
        ->and($thrown?->retryable)->toBeTrue()
        ->and($thrown?->sqlstate)->toBe('55P03')
        ->and($this->rows('nightowl_requests_v2'))->toBe(0);

    ($this->handle)(($this->redeliver)($job));

    expect($this->rows('nightowl_requests_v2'))->toBe(1)
        ->and($this->requestCalls())->toBe(1);
});

it('loses (and counts) a batch whose worker died mid-transaction instead of risking a duplicate', function (): void {
    $this->needsFork();
    $this->setUpNightOwlPostgres(['nightowl.drain_connection.lock_timeout_ms' => 30000]);
    $job = ($this->batch)();
    $lock = $this->lockTable('nightowl_requests_v2');

    $pid = pcntl_fork();

    if ($pid === 0) {
        try {
            ($this->handle)($job); // blocks on the lock until killed
        } finally {
            posix_kill(posix_getpid(), SIGKILL);
        }
    }

    expect($pid)->toBeGreaterThan(0);

    try {
        $waiting = false;
        $deadline = microtime(true) + 5.0;

        while (! $waiting && microtime(true) < $deadline) {
            $waiting = (int) $this->nightOwl()->scalar('SELECT COUNT(*) FROM pg_locks WHERE NOT granted') > 0;

            if (! $waiting) {
                usleep(50_000);
            }
        }
    } finally {
        posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);
        $lock->rollBack();
    }

    expect($waiting)->toBeTrue()
        ->and(pcntl_wtermsig($status))->toBe(SIGKILL)
        ->and($this->rows('nightowl_requests_v2'))->toBe(0); // PostgreSQL rolled the child back

    $writer = new RecordingTelemetryWriter;
    app()->instance(TelemetryWriter::class, $writer);
    ($this->handle)(($this->redeliver)($job));

    expect($this->rows('nightowl_requests_v2'))->toBe(0)
        ->and($writer->calls)->toBe(0)
        ->and(($this->counter)(TelemetryCounter::Ambiguous))->toBe(1);
});
