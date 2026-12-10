<?php

declare(strict_types=1);

use LaravelAwsOps\Contracts\TelemetryWriter;
use LaravelAwsOps\Exceptions\CommitOutcomeUnknown;
use LaravelAwsOps\Exceptions\TelemetryWriteFailed;
use LaravelAwsOps\Telemetry\NightOwlWriter;
use LaravelAwsOps\Telemetry\WriteVerdict;
use NightOwl\Agent\DrainHeartbeat;
use NightOwl\Agent\RecordWriter;

beforeEach(function (): void {
    /** One request record, enough for RecordWriter to open a transaction. */
    $this->records = [[
        't' => 'request',
        'v' => 1,
        'timestamp' => 1764763200.0,
        'deploy' => 'v1',
        'server' => 'web-1',
        '_group' => 'g',
        'trace_id' => 't-1',
        'user' => '',
        'method' => 'GET',
        'url' => 'https://example.test/',
        'route_name' => '',
        'route_methods' => ['GET'],
        'route_domain' => '',
        'route_path' => '/',
        'route_action' => 'Closure',
        'ip' => '127.0.0.1',
        'duration' => 1000,
        'status_code' => 200,
    ]];

    // Points the NightOwl writer at a port nothing listens on.
    $this->unreachable = static function (): void {
        config()->set('nightowl.database.host', '127.0.0.1');
        config()->set('nightowl.database.port', 1);
        config()->set('nightowl.database.password', 'SECRET');
        config()->set('nightowl.drain_connection.connect_timeout', 1);
    };

    $this->attempt = static function (NightOwlWriter $writer, array $records): ?Throwable {
        try {
            $writer->write($records);
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    };
});

it('never builds a RecordWriter until it writes', function (): void {
    ($this->unreachable)();

    $built = 0;
    $writer = new NightOwlWriter(static function (DrainHeartbeat $hb) use (&$built): RecordWriter {
        $built++;

        return NightOwlWriter::recordWriter($hb);
    });

    app(TelemetryWriter::class);
    expect($built)->toBe(0)
        ->and($writer->fence())->toBeNull();

    ($this->attempt)($writer, $this->records);

    expect($built)->toBe(1);
});

it('keeps one RecordWriter per process and a new fence after a fork', function (): void {
    ($this->unreachable)();

    $built = 0;
    $pid = 100;
    $writer = new NightOwlWriter(
        static function (DrainHeartbeat $hb) use (&$built): RecordWriter {
            $built++;

            return NightOwlWriter::recordWriter($hb);
        },
        static function () use (&$pid): int {
            return $pid;
        },
    );

    ($this->attempt)($writer, $this->records);
    $first = $writer->fence();
    ($this->attempt)($writer, $this->records);

    expect($built)->toBe(1)
        ->and($writer->fence())->toBe($first);

    $pid = 101;
    ($this->attempt)($writer, $this->records);

    expect($built)->toBe(2)
        ->and($writer->fence())->not->toBe($first);
});

it('builds the same RecordWriter as fromConfig, plus the heartbeat', function (): void {
    config()->set([
        'nightowl.database.host' => 'pg.example.test',
        'nightowl.database.port' => 6543,
        'nightowl.database.database' => 'telemetry_db',
        'nightowl.database.username' => 'telemetry_user',
        'nightowl.database.password' => 'not-the-default',
        'nightowl.database.sslmode' => 'require',
        'nightowl.threshold_cache_ttl' => 1234,
        'nightowl.environment' => 'prod-eu',
        'app.name' => 'Parity App',
        'nightowl.drain_connection.timeouts_enabled' => false,
        'nightowl.drain_connection.connect_timeout' => 3,
        'nightowl.drain_connection.tcp_user_timeout_ms' => 7000,
        'nightowl.drain_connection.keepalives_idle' => 11,
        'nightowl.drain_connection.keepalives_interval' => 6,
        'nightowl.drain_connection.keepalives_count' => 4,
        'nightowl.drain_connection.lock_timeout_ms' => 2500,
        'nightowl.cache_key_template' => false,
        'nightowl.storage_v2' => false,
        'nightowl.log_context_searchable' => true,
        'nightowl.ignore_routes' => ['livewire/*', 'health'],
    ]);

    $hb = new DrainHeartbeat(sys_get_temp_dir().'/ops-parity-'.getmypid());
    $ours = (array) NightOwlWriter::recordWriter($hb);
    $theirs = (array) RecordWriter::fromConfig();
    $heartbeatKey = "\0".RecordWriter::class."\0heartbeat";

    expect(array_keys($ours))->toBe(array_keys($theirs))
        ->and($ours[$heartbeatKey])->toBe($hb)
        ->and($theirs[$heartbeatKey])->toBeNull();

    foreach ($theirs as $key => $value) {
        if ($key === $heartbeatKey) {
            continue;
        }

        if (is_object($value)) {
            expect($ours[$key])->toBeObject()
                ->and($ours[$key]::class)->toBe($value::class, "class of {$key}");

            continue;
        }

        expect($ours[$key])->toBe($value, "value of {$key}");
    }

    // The non-default config reached both writers.
    expect($theirs["\0".RecordWriter::class."\0port"])->toBe(6543)
        ->and($theirs["\0".RecordWriter::class."\0ignoredRoutes"])->toBe(['livewire/*', 'health']);
});

it('keeps a pre-commit connection failure retryable and leaves the fork\'s own retry alone', function (): void {
    ($this->unreachable)();

    $writer = new NightOwlWriter;
    $thrown = ($this->attempt)($writer, $this->records);

    expect($thrown)->toBeInstanceOf(TelemetryWriteFailed::class)
        ->and($thrown->retryable)->toBeTrue()
        ->and($thrown->getPrevious())->toBeNull()
        ->and($thrown)->not->toBeInstanceOf(CommitOutcomeUnknown::class)
        ->and($writer->fence()->commitSent())->toBeFalse()
        // Nothing past connect was reached, and the fork's reconnect was not stopped.
        ->and($writer->fence()->lastPhase())->toBe('pg:connect');
});

it('never leaks the password or the host', function (): void {
    ($this->unreachable)();

    $thrown = ($this->attempt)(new NightOwlWriter, $this->records);

    expect($thrown)->toBeInstanceOf(TelemetryWriteFailed::class)
        ->and($thrown->getMessage())->not->toContain('SECRET')->not->toContain('127.0.0.1')
        ->and($thrown->getPrevious())->toBeNull();
});

it('classifies a failed write', function (?array $tables, ?array $error, bool $commitSent, Throwable $e, bool $present, WriteVerdict $expected): void {
    expect(NightOwlWriter::verdict($tables, $error, $commitSent, $e, $present))->toBe($expected);
})->with([
    'properties missing' => [null, null, true, new RuntimeException, false, WriteVerdict::Ambiguous],
    'tables written, fenced re-run' => [['nightowl_requests_v2'], ['sqlstate' => null, 'table' => null, 'connection' => true], true, CommitOutcomeUnknown::rerunAfterCommit(), true, WriteVerdict::Committed],
    'no tables, fenced re-run' => [[], ['sqlstate' => null, 'table' => null, 'connection' => true], true, CommitOutcomeUnknown::rerunAfterCommit(), true, WriteVerdict::Ambiguous],
    'COMMIT never sent, connection error' => [[], ['sqlstate' => '08006', 'table' => null, 'connection' => true], false, new PDOException('connection refused'), true, WriteVerdict::RolledBack],
    'COMMIT rejected by PostgreSQL' => [[], ['sqlstate' => '23505', 'table' => null, 'connection' => false], true, new PDOException('deferred'), true, WriteVerdict::RolledBack],
    'COMMIT sent, connection lost' => [[], ['sqlstate' => 'HY000', 'table' => null, 'connection' => true], true, new PDOException('server closed'), true, WriteVerdict::Ambiguous],
    'COMMIT sent, no error recorded' => [[], null, true, new RuntimeException, true, WriteVerdict::Ambiguous],
]);

it('is a single instance per container', function (): void {
    expect(app(TelemetryWriter::class))->toBeInstanceOf(NightOwlWriter::class)
        ->and(app(TelemetryWriter::class))->toBe(app(TelemetryWriter::class));
});
