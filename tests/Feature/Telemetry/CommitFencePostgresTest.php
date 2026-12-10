<?php

declare(strict_types=1);

use LaravelAwsOps\Contracts\TelemetryWriter;
use LaravelAwsOps\Telemetry\BatchCodec;
use LaravelAwsOps\Telemetry\NightOwlWriter;
use LaravelAwsOps\Telemetry\TelemetryCounter;
use LaravelAwsOps\Telemetry\TelemetryCounters;
use LaravelAwsOps\Telemetry\WriteTelemetryBatch;
use LaravelAwsOps\Tests\Support\CommitAckDroppingProxy;
use LaravelAwsOps\Tests\Support\InteractsWithNightOwlPostgres;
use LaravelAwsOps\Tests\Support\RecordingTelemetryWriter;
use NightOwl\Agent\RecordWriter;

/*
 * The commit fence against a real PostgreSQL and a real network fault: a
 * forked proxy forwards COMMIT, swallows the acknowledgement and cuts the
 * connection, so PostgreSQL has committed but the client cannot know. The
 * unchanged fork reconnects and writes the batch a second time; through
 * NightOwlWriter the re-run stops before any row is re-sent and the batch is
 * counted as ambiguous. Skipped with the reason unless OPS_TEST_PGSQL_DATABASE
 * is set and pcntl and posix are loaded.
 */

uses(InteractsWithNightOwlPostgres::class);

beforeEach(function (): void {
    $this->proxy = null; // before the skips, so afterEach always finds it

    $this->setUpNightOwlPostgres();
    $this->needsFork();

    /** Starts the fault proxy in front of the real database and points the writer at it. */
    $this->fault = function (string $dropOn): CommitAckDroppingProxy {
        [$host, $port] = $this->upstreamPostgres();
        $this->proxy = CommitAckDroppingProxy::start($host, $port, $dropOn);
        $this->pointWriterAt('127.0.0.1', $this->proxy->port());

        return $this->proxy;
    };

    /** The request fixture as one queued telemetry batch. */
    $this->batch = function (): WriteTelemetryBatch {
        $records = $this->fixture('request');

        return new WriteTelemetryBatch('fence-'.bin2hex(random_bytes(6)), BatchCodec::encode($records), count($records));
    };

    $this->handle = static fn (WriteTelemetryBatch $job): mixed => app()->call([$job, 'handle']);

    $this->counter = static fn (TelemetryCounter $counter): ?int => TelemetryCounters::fromConfig(app())->all()[$counter->value];
});

afterEach(function (): void {
    $this->proxy?->stop();
    $this->tearDownNightOwlPostgres();
});

it('writes the batch exactly once when the COMMIT acknowledgement is lost', function (): void {
    $proxy = ($this->fault)('COMMIT');
    app()->instance(TelemetryWriter::class, new NightOwlWriter);
    $job = ($this->batch)();

    ($this->handle)($job); // returns normally: ambiguous, never retried

    expect($proxy->report())->toBe(['connections' => 1, 'dropped' => 1]) // the fork never reconnected
        ->and($this->rows('nightowl_requests_v2'))->toBe(1)
        ->and($this->requestCalls())->toBe(1)
        ->and(($this->counter)(TelemetryCounter::Ambiguous))->toBe(1);

    $writer = new RecordingTelemetryWriter;
    app()->instance(TelemetryWriter::class, $writer);
    ($this->handle)(unserialize(serialize($job)));

    expect($writer->calls)->toBe(0)
        ->and($this->rows('nightowl_requests_v2'))->toBe(1)
        ->and($this->requestCalls())->toBe(1);
});

it('shows why the fence exists: the unchanged fork alone writes the batch twice under the same fault', function (): void {
    $proxy = ($this->fault)('COMMIT');

    RecordWriter::fromConfig()->write($this->fixture('request')); // no exception: the fork's retry "succeeded"

    expect($proxy->report())->toBe(['connections' => 2, 'dropped' => 1])
        ->and($this->rows('nightowl_requests_v2'))->toBe(2)
        ->and($this->requestCalls())->toBe(2);
});

it('leaves the fork\'s retry of a pre-commit failure alone', function (): void {
    $proxy = ($this->fault)('BEGIN');
    $writer = new NightOwlWriter;

    $writer->write($this->fixture('request'));

    expect($proxy->report())->toBe(['connections' => 2, 'dropped' => 1])
        ->and($this->rows('nightowl_requests_v2'))->toBe(1)
        ->and($this->requestCalls())->toBe(1)
        ->and($writer->fence()?->commitSent())->toBeTrue();
});

it('stamps pg:commit on every committed batch, which the fence relies on', function (): void {
    $inner = null;
    $writer = new NightOwlWriter(static function ($heartbeat) use (&$inner): RecordWriter {
        return $inner = NightOwlWriter::recordWriter($heartbeat);
    });

    foreach ([1, 2, 3] as $n) {
        $writer->write($this->fixture('request'));

        expect($writer->fence()?->commitSent())->toBeTrue()
            ->and($inner?->lastWrittenTables)->not->toBeEmpty()
            ->and($writer->fence()?->lastPhase())->toBe('pg:commit')
            ->and($this->rows('nightowl_requests_v2'))->toBe($n);
    }
});
