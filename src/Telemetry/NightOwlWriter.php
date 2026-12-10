<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

use Closure;
use LaravelAwsOps\Contracts\TelemetryWriter;
use LaravelAwsOps\Exceptions\CommitOutcomeUnknown;
use LaravelAwsOps\Exceptions\TelemetryWriteFailed;
use NightOwl\Agent\AlertNotifier;
use NightOwl\Agent\DrainHeartbeat;
use NightOwl\Agent\RecordWriter;
use NightOwl\Support\IgnoredRoutes;
use Throwable;

/**
 * Writes a telemetry batch through the NightOwl fork's public RecordWriter,
 * at most once.
 *
 * One RecordWriter per worker process, built lazily on the first write (so
 * constructing this never connects or loads a NightOwl class) and rebuilt
 * when the pid changes, so a forked worker never reuses its parent's PDO.
 *
 * The fork's own reconnect-and-retry inside RecordWriter::write() is fenced
 * after COMMIT is sent (see CommitFence): a re-run after a lost COMMIT
 * acknowledgement stops before any row is re-sent. A re-run before COMMIT is
 * left alone, since nothing has committed.
 *
 * A failed write is classified by verdict() from the fork's public state
 * (lastWrittenTables, lastWriteError) and the fence. Only a write that
 * provably committed nothing is retryable; an ambiguous one never is.
 */
final class NightOwlWriter implements TelemetryWriter
{
    /** @var Closure(DrainHeartbeat): RecordWriter */
    private readonly Closure $factory;

    /** @var Closure(): (int|false) */
    private readonly Closure $pid;

    private ?RecordWriter $writer = null;

    private ?CommitFence $fence = null;

    private int|false|null $writerPid = null;

    /**
     * @param  (Closure(DrainHeartbeat): RecordWriter)|null  $factory
     * @param  (Closure(): (int|false))|null  $pid
     */
    public function __construct(?Closure $factory = null, ?Closure $pid = null)
    {
        $this->factory = $factory ?? self::recordWriter(...);
        $this->pid = $pid ?? getmypid(...);
    }

    public function write(array $records): void
    {
        try {
            [$w, $fence] = $this->writer();
        } catch (TelemetryWriteFailed) {
            // Nothing has been sent: safe to retry.
            throw TelemetryWriteFailed::fenceUnavailable();
        }

        $w->lastWrittenTables = [];
        $fence->arm();

        try {
            $w->write($records);
        } catch (Throwable $e) {
            // Read through the public property list, so a fork that drops
            // either property is classified as ambiguous instead of failing.
            $state = get_object_vars($w);
            $present = array_key_exists('lastWrittenTables', $state) && array_key_exists('lastWriteError', $state);
            $tables = $present && is_array($state['lastWrittenTables']) ? $state['lastWrittenTables'] : null;
            $error = $present && is_array($state['lastWriteError']) ? $state['lastWriteError'] : null;

            $verdict = self::verdict($tables, $error, $fence->commitSent(), $e, $present);

            if ($verdict === WriteVerdict::Committed) {
                return;
            }

            $sqlstate = $error['sqlstate'] ?? null;
            $table = $error['table'] ?? null;

            throw TelemetryWriteFailed::fromWriter(
                $e,
                retryable: $verdict === WriteVerdict::RolledBack,
                sqlstate: is_string($sqlstate) ? $sqlstate : null,
                table: is_string($table) ? $table : null,
            );
        } finally {
            $fence->disarm();
        }
    }

    /**
     * Rules, in order:
     *  1. the fork's properties are missing → ambiguous;
     *  2. tables were written → COMMIT returned in this call and only a step
     *     after it failed (including a fenced re-run): committed;
     *  3. the fence stopped a re-run after COMMIT was sent → ambiguous;
     *  4. COMMIT was never sent in this call → rolled back;
     *  5. PostgreSQL itself rejected the COMMIT (a non-connection SQLSTATE
     *     other than HY000 and class 08, e.g. a deferred constraint) → rolled back;
     *  6. anything else → ambiguous.
     *
     * @param  array<int, string>|null  $writtenTables  RecordWriter::$lastWrittenTables
     * @param  array<string, mixed>|null  $lastWriteError  RecordWriter::$lastWriteError
     */
    public static function verdict(
        ?array $writtenTables,
        ?array $lastWriteError,
        bool $commitSent,
        Throwable $e,
        bool $propertiesPresent = true,
    ): WriteVerdict {
        if (! $propertiesPresent || $writtenTables === null) {
            return WriteVerdict::Ambiguous;
        }

        if ($writtenTables !== []) {
            return WriteVerdict::Committed;
        }

        if ($e instanceof CommitOutcomeUnknown) {
            return WriteVerdict::Ambiguous;
        }

        if (! $commitSent) {
            return WriteVerdict::RolledBack;
        }

        $sqlstate = $lastWriteError['sqlstate'] ?? null;

        if (($lastWriteError['connection'] ?? null) === false
            && is_string($sqlstate)
            && $sqlstate !== 'HY000'
            && ! str_starts_with($sqlstate, '08')) {
            return WriteVerdict::RolledBack;
        }

        return WriteVerdict::Ambiguous;
    }

    /**
     * RecordWriter::fromConfig(), argument for argument, plus the heartbeat
     * that carries the commit fence. The parity test in NightOwlWriterTest
     * keeps the two in step.
     */
    public static function recordWriter(DrainHeartbeat $heartbeat): RecordWriter
    {
        return new RecordWriter(
            config('nightowl.database.host', '127.0.0.1'),
            (int) config('nightowl.database.port', 5432),
            config('nightowl.database.database', 'nightowl'),
            config('nightowl.database.username', 'nightowl'),
            config('nightowl.database.password', 'nightowl'),
            (int) config('nightowl.threshold_cache_ttl', 86400),
            AlertNotifier::fromConfig(),
            config('app.name', 'NightOwl'),
            config('nightowl.environment') ?: config('app.env', 'production'),
            config('nightowl.database.sslmode', 'prefer'),
            (bool) config('nightowl.drain_connection.timeouts_enabled', true),
            (int) config('nightowl.drain_connection.connect_timeout', 10),
            (int) config('nightowl.drain_connection.tcp_user_timeout_ms', 20000),
            (int) config('nightowl.drain_connection.keepalives_idle', 10),
            (int) config('nightowl.drain_connection.keepalives_interval', 5),
            (int) config('nightowl.drain_connection.keepalives_count', 3),
            (int) config('nightowl.drain_connection.lock_timeout_ms', 10000),
            heartbeat: $heartbeat,
            cacheKeyTemplateEnabled: (bool) config('nightowl.cache_key_template', true),
            storageV2Config: (bool) config('nightowl.storage_v2', true),
            logContextSearchable: (bool) config('nightowl.log_context_searchable', false),
            ignoredRoutes: IgnoredRoutes::parse(config('nightowl.ignore_routes', [])),
        );
    }

    /** @internal for tests and diagnostics */
    public function fence(): ?CommitFence
    {
        return $this->fence;
    }

    /**
     * @return array{0: RecordWriter, 1: CommitFence}
     *
     * @throws TelemetryWriteFailed when the fence cannot be proven live
     */
    private function writer(): array
    {
        $pid = ($this->pid)();

        if ($this->writer === null || $this->fence === null || $pid !== $this->writerPid) {
            $fence = CommitFence::create();
            $heartbeat = $fence->heartbeat();

            $this->writer = ($this->factory)($heartbeat);
            $this->fence = $fence;
            $this->writerPid = $pid;
        }

        return [$this->writer, $this->fence];
    }
}
