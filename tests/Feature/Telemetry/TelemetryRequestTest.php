<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Nightwatch\Core;
use LaravelAwsOps\Telemetry\TelemetryCounter;
use LaravelAwsOps\Telemetry\TelemetryState;
use LaravelAwsOps\Tests\Support\InteractsWithTelemetry;

uses(InteractsWithTelemetry::class);

afterEach(fn () => $this->flushTelemetry());

beforeEach(function (): void {
    /** Routes the tests share; call after bootTelemetry(). */
    $this->routes = function (int $queries = 0): void {
        Route::get('/probe', function () use ($queries): string {
            for ($i = 0; $i < $queries; $i++) {
                DB::connection('testing')->select('select 1');
            }

            return 'queued in-request: '.$this->telemetryRows()->count();
        });

        Route::get('/plain', static function () use ($queries): string {
            for ($i = 0; $i < $queries; $i++) {
                DB::connection('testing')->select('select 1');
            }

            return 'plain';
        });

        Route::get('/reports', static function (): string {
            report(new RuntimeException('x'));

            return 'reported';
        });

        Route::get('/throws', static fn () => throw new RuntimeException('boom'));
    };

    /** @return array<string, int> record type => count */
    $this->types = static fn (array $batch): array => array_count_values(array_column($batch, 't'));
});

it('dispatches exactly one batch per request even past Nightwatch\'s own 500-record buffer, and writes nothing in-request', function (): void {
    $this->bootTelemetry(request: true);
    ($this->routes)(600);

    expect(app(TelemetryState::class)->connected)->toBeTrue();

    $this->get('/probe')->assertOk()->assertSeeText('queued in-request: 0');

    $rows = $this->telemetryRows();
    $batch = $this->pushedBatches()[0];
    $types = ($this->types)($batch);

    expect($rows)->toHaveCount(1)
        ->and($types['request'] ?? 0)->toBe(1)
        ->and($types['query'] ?? 0)->toBeGreaterThanOrEqual(600)
        ->and(array_unique(array_column($batch, 'trace_id')))->toHaveCount(1)
        ->and($this->telemetryWriter->calls)->toBe(0);
});

it('dispatches one batch with the request and its two queries', function (): void {
    $this->bootTelemetry(request: true);
    ($this->routes)(2);

    $this->get('/probe')->assertOk()->assertSeeText('queued in-request: 0');

    $batch = $this->pushedBatches()[0];
    $queries = array_filter($batch, static fn (array $record): bool => ($record['t'] ?? null) === 'query'
        && str_contains((string) ($record['sql'] ?? ''), 'select 1'));

    expect($this->telemetryRows())->toHaveCount(1)
        ->and($this->telemetryWriter->calls)->toBe(0)
        ->and(($this->types)($batch)['request'] ?? 0)->toBe(1)
        ->and($queries)->toHaveCount(2);
});

it('keeps a request above Nightwatch\'s buffer threshold one complete batch', function (string $mode): void {
    $this->bootTelemetry([
        'ops.telemetry.mode' => $mode,
        'nightwatch.ingest.event_buffer' => 10,
        ...($mode === 'alongside' ? ['nightwatch.ingest.uri' => '127.0.0.1:1'] : []),
    ], request: true);
    ($this->routes)(25);

    $this->get('/plain')->assertOk()->assertSeeText('plain');

    $batch = $this->pushedBatches()[0] ?? [];
    $queries = array_filter($batch, static fn (array $record): bool => ($record['t'] ?? null) === 'query'
        && str_contains((string) ($record['sql'] ?? ''), 'select 1'));

    expect(app(TelemetryState::class)->connected)->toBeTrue()
        ->and($this->telemetryRows())->toHaveCount(1)
        ->and($queries)->toHaveCount(25)
        ->and(($this->types)($batch)['request'] ?? 0)->toBe(1)
        ->and($this->telemetryWriter->calls)->toBe(0);
})->with(['instead', 'alongside']);

it('never writes in-request on a refused driver', function (): void {
    $this->bootTelemetry(['ops.telemetry.enabled' => false], request: true);
    ($this->routes)(2);
    $control = $this->get('/plain');

    $this->flushTelemetry();
    $this->bootTelemetry(['ops.telemetry.connection' => 'sync'], request: true);
    ($this->routes)(2);
    $refused = $this->get('/plain');

    expect(app(TelemetryState::class)->connected)->toBeFalse()
        ->and(app(TelemetryState::class)->reason)->toContain('sync')
        ->and($refused->getStatusCode())->toBe($control->getStatusCode())
        ->and($refused->getContent())->toBe($control->getContent())
        ->and($this->telemetryWriter->calls)->toBe(0)
        ->and($this->telemetryRows())->toHaveCount(0);
});

it('keeps one batch past max_batch_records', function (): void {
    // The same request uncapped: how many non-root records it records.
    $this->bootTelemetry(request: true);
    ($this->routes)(600);
    $this->get('/plain')->assertOk();
    $uncapped = ($this->types)($this->pushedBatches()[0]);
    $nonRoot = array_sum($uncapped) - $uncapped['request'];

    $this->flushTelemetry();
    $this->bootTelemetry(['ops.telemetry.max_batch_records' => 100], request: true);
    ($this->routes)(600);
    $this->get('/plain')->assertOk();

    $types = ($this->types)($this->pushedBatches()[0]);

    expect($nonRoot)->toBeGreaterThan(600)
        ->and($this->telemetryRows())->toHaveCount(1)
        ->and($types['request'] ?? 0)->toBe(1)
        ->and($types['query'] ?? 0)->toBe(100)
        ->and(array_sum($types))->toBe(101)
        ->and($this->counter(TelemetryCounter::DroppedRecords))->toBe($nonRoot - 100);
});

it('answers the same when the queue is down', function (): void {
    $this->bootTelemetry(['ops.telemetry.enabled' => false], request: true);
    ($this->routes)(3);
    $control = $this->get('/probe');

    $this->flushTelemetry();
    $this->bootTelemetry([
        'queue.connections.telemetry-down' => ['driver' => 'redis', 'connection' => 'not-configured', 'queue' => 'default'],
        'ops.telemetry.connection' => 'telemetry-down',
    ], request: true);
    ($this->routes)(3);
    $down = $this->get('/probe');

    expect(app(TelemetryState::class)->connected)->toBeTrue()
        ->and($down->getStatusCode())->toBe(200)
        ->and($down->getStatusCode())->toBe($control->getStatusCode())
        ->and($down->getContent())->toBe($control->getContent())
        ->and($this->counter(TelemetryCounter::IngestErrors))->toBe(1)
        ->and($this->telemetryWriter->calls)->toBe(0)
        ->and($this->unrecoverable)->toBe([]);
});

it('drops and counts under backpressure on a real request', function (): void {
    $this->bootTelemetry(['ops.telemetry.max_pending' => 2], request: true);
    ($this->routes)(1);
    $this->insertTelemetryRows(3);

    $this->get('/probe')->assertOk();

    expect($this->telemetryRows())->toHaveCount(3)
        ->and($this->counter(TelemetryCounter::DroppedBackpressure))->toBe(1);
});

it('respects Nightwatch\'s sampling', function (): void {
    $this->bootTelemetry(['nightwatch.sampling.requests' => 0.0], request: true);
    ($this->routes)(1);

    $this->get('/probe')->assertOk();

    expect($this->telemetryRows())->toHaveCount(0)
        ->and($this->counter(TelemetryCounter::SampledOut))->toBe(0);
});

it('applies the ops sampling rates', function (): void {
    $this->bootTelemetry(['ops.telemetry.sampling.requests' => 0], request: true);
    ($this->routes)(1);

    $this->get('/probe')->assertOk();

    expect($this->telemetryRows())->toHaveCount(0)
        ->and($this->counter(TelemetryCounter::SampledOut))->toBe(1);

    $this->flushTelemetry();
    $this->bootTelemetry(['ops.telemetry.sampling.requests' => 0, 'ops.telemetry.sampling.exceptions' => 1.0], request: true);
    ($this->routes)();

    $this->get('/reports')->assertOk();

    expect($this->telemetryRows())->toHaveCount(1)
        ->and(($this->types)($this->pushedBatches()[0])['exception'] ?? 0)->toBe(1);
});

it('sends an unhandled exception in the same single batch', function (): void {
    $this->bootTelemetry(request: true);
    ($this->routes)();

    $this->get('/throws')->assertStatus(500);

    $types = ($this->types)($this->pushedBatches()[0] ?? []);

    expect($this->telemetryRows())->toHaveCount(1)
        ->and($types['request'] ?? 0)->toBe(1)
        ->and($types['exception'] ?? 0)->toBe(1);
});

it('gives two requests two batches with nothing carried over', function (): void {
    $this->bootTelemetry(request: true);
    ($this->routes)(2);

    $this->get('/plain')->assertOk();
    // One PHP process serves both requests here, as under Octane: Nightwatch
    // starts the next request's trace the way its Octane listener does.
    app(Core::class)->prepareForRequest(Request::create('/plain'));
    $this->get('/plain')->assertOk();

    [$first, $second] = $this->pushedBatches() + [[], []];
    $firstTraces = array_unique(array_column($first, 'trace_id'));
    $secondTraces = array_unique(array_column($second, 'trace_id'));
    $jobsQueries = array_filter($second, static fn (array $record): bool => ($record['t'] ?? null) === 'query'
        && str_contains((string) ($record['sql'] ?? ''), 'jobs'));

    expect($this->telemetryRows())->toHaveCount(2)
        ->and($firstTraces)->toHaveCount(1)
        ->and($secondTraces)->toHaveCount(1)
        ->and($firstTraces)->not->toBe($secondTraces)
        ->and(array_intersect($firstTraces, $secondTraces))->toBe([])
        ->and($jobsQueries)->toBe([]);
});
