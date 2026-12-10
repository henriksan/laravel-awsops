<?php

declare(strict_types=1);

use LaravelAwsOps\Contracts\TelemetryWriter;
use LaravelAwsOps\Telemetry\NightOwlWriter;
use LaravelAwsOps\Tests\Support\InteractsWithNightOwlPostgres;
use LaravelAwsOps\Tests\Support\TelemetryProbeJob;

/*
 * The recorded Nightwatch fixtures, written through the container's
 * NightOwlWriter into a real NightOwl schema (storage v2). Skipped with the
 * reason unless OPS_TEST_PGSQL_DATABASE is set.
 */

uses(InteractsWithNightOwlPostgres::class);

beforeEach(fn () => $this->setUpNightOwlPostgres());

afterEach(fn () => $this->tearDownNightOwlPostgres());

beforeEach(function (): void {
    /**
     * @param  list<array<string, mixed>>  $records
     * @param  list<string>  $types
     */
    $this->ofType = static fn (array $records, array $types): int => count(array_filter(
        $records,
        static fn (array $r): bool => in_array($r['t'], $types, true),
    ));
});

it('writes the request fixture', function (): void {
    $records = $this->fixture('request');
    $request = collect($records)->firstWhere('t', 'request');

    app(TelemetryWriter::class)->write($records);

    $method = $this->nightOwl()->scalar(
        'SELECT d.value FROM nightowl_requests_v2 r JOIN nightowl_dict_string d ON d.id = r.method_id',
    );

    expect($this->rows('nightowl_requests_v2'))->toBe(1)
        ->and($method)->toBe($request['method'])
        ->and((int) $this->nightOwl()->scalar('SELECT status_code FROM nightowl_requests_v2'))->toBe($request['status_code'])
        ->and($this->requestCalls())->toBe(1);
});

it('writes the query fixture', function (): void {
    $records = $this->fixture('query');

    app(TelemetryWriter::class)->write($records);

    $statements = array_values(array_unique(array_column(array_filter($records, static fn (array $r): bool => $r['t'] === 'query'), 'sql')));
    sort($statements);

    $stored = $this->nightOwl()->table('nightowl_dict_sql')->orderBy('sql')->pluck('sql')->all();

    expect($statements)->toBe(['select 1', 'select 2'])
        ->and($this->rows('nightowl_queries_v2'))->toBe(($this->ofType)($records, ['query']))
        ->and($stored)->toBe($statements)
        ->and($this->rows('nightowl_requests_v2'))->toBe(1);
});

it('writes the job fixture', function (): void {
    $records = $this->fixture('job');

    app(TelemetryWriter::class)->write($records);

    $linked = (int) $this->nightOwl()->scalar(
        'SELECT COUNT(*) FROM nightowl_jobs_v2 j JOIN nightowl_dict_string d ON d.id = j.job_class_id WHERE d.value = ?',
        [TelemetryProbeJob::class],
    );

    expect($this->rows('nightowl_jobs_v2'))->toBe(($this->ofType)($records, ['queued-job', 'job-attempt']))
        ->and($linked)->toBeGreaterThanOrEqual(1)
        ->and((int) $this->nightOwl()->scalar(
            "SELECT COUNT(*) FROM nightowl_queries_v2 q JOIN nightowl_dict_sql s ON s.id = q.sql_id WHERE s.sql = 'select 1'",
        ))->toBe(1);
});

it('writes the exception fixture', function (): void {
    // No alert channel is configured, so the fork dispatches nothing after
    // COMMIT, and that is not an error.
    expect($this->rows('nightowl_alert_channels'))->toBe(0);

    app(TelemetryWriter::class)->write($this->fixture('exception'));

    expect($this->rows('nightowl_exceptions_v2'))->toBe(1)
        ->and($this->nightOwl()->scalar('SELECT class FROM nightowl_exceptions_v2'))->toBe('RuntimeException')
        ->and($this->rows('nightowl_issues'))->toBe(1);
});

it('writes the cache fixture', function (): void {
    $records = $this->fixture('cache');

    app(TelemetryWriter::class)->write($records);

    expect($this->rows('nightowl_cache_events_v2'))->toBe(($this->ofType)($records, ['cache-event']));
});

it('writes the outgoing-request fixture', function (): void {
    $records = $this->fixture('outgoing-request');

    app(TelemetryWriter::class)->write($records);

    $hosts = $this->nightOwl()->table('nightowl_outgoing_requests_v2 as o')
        ->join('nightowl_dict_string as d', 'd.id', '=', 'o.host_id')
        ->pluck('d.value')
        ->unique()
        ->values()
        ->all();

    expect($this->rows('nightowl_outgoing_requests_v2'))->toBe(($this->ofType)($records, ['outgoing-request']))
        ->and($hosts)->toBe(['example.test']);
});

it('writes nothing for an empty batch and throws nothing', function (): void {
    app(TelemetryWriter::class)->write([]);

    foreach (self::nightOwlTables() as $table) {
        if ($table === 'nightowl_dict_string') {
            continue;
        }

        expect($this->rows($table))->toBe(0, $table);
    }

    // The fork's dictionary warm pass (RecordWriter, `$needString('environment',
    // ...)`) registers the writer's own environment label on every write,
    // records or not, in autocommit before the batch transaction: that one
    // label and nothing from a record.
    expect($this->nightOwl()->table('nightowl_dict_string')->get(['kind', 'value'])->map(fn ($r) => [$r->kind, $r->value])->all())
        ->toBe([['environment', 'testing']]);
});

it('is the container\'s writer, one per process, with one RecordWriter across batches', function (): void {
    $writer = app(TelemetryWriter::class);

    $writer->write($this->fixture('request'));
    $fence = $writer->fence()?->id;

    $writer->write($this->fixture('request'));

    expect($writer)->toBeInstanceOf(NightOwlWriter::class)
        ->and(app(TelemetryWriter::class))->toBe($writer)
        ->and($fence)->toBeString()
        ->and($writer->fence()?->id)->toBe($fence) // the RecordWriter was not rebuilt
        ->and($this->rows('nightowl_requests_v2'))->toBe(2)
        ->and($this->requestCalls())->toBe(2);
});
