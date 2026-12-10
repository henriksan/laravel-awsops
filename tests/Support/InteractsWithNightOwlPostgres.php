<?php

declare(strict_types=1);

namespace LaravelAwsOps\Tests\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use NightOwl\NightOwlAgentServiceProvider;
use PDO;
use RuntimeException;

/**
 * Boots the NightOwl fork against a real PostgreSQL database for the
 * telemetry contract and redelivery tests. Runs only when
 * OPS_TEST_PGSQL_DATABASE names a database (host, port, user and password
 * from OPS_TEST_PGSQL_HOST/_PORT/_USERNAME/_PASSWORD); otherwise the test is
 * skipped with the reason. Each test starts with empty NightOwl tables.
 *
 * Adapted from
 * modules/infra-ops/tests/Feature/Apm/NightOwlPostgresTestCase.php (the
 * skip pattern and the truncate list).
 */
trait InteractsWithNightOwlPostgres
{
    private static bool $nightOwlMigrated = false;

    /** @var list<PDO> lock holders opened by lockTable(), rolled back after each test */
    private array $nightOwlLocks = [];

    private ?string $telemetryCacheDir = null;

    /**
     * @param  array<string, mixed>  $config  applied last, e.g. nightowl.drain_connection.lock_timeout_ms
     */
    protected function setUpNightOwlPostgres(array $config = []): void
    {
        $database = self::pgsqlEnv('DATABASE', '');

        if ($database === '') {
            $this->markTestSkipped('OPS_TEST_PGSQL_DATABASE is not set: the NightOwl contract tests need PostgreSQL (see tests/Fixtures/Telemetry/README.md).');
        }

        if (! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('The pdo_pgsql extension is not loaded: the NightOwl contract tests need it to reach PostgreSQL.');
        }

        $this->telemetryCacheDir = sys_get_temp_dir().'/ops-telemetry-cache-'.bin2hex(random_bytes(6));

        $this->rebootWith(config: [
            'nightowl.enabled' => false,
            'nightowl.database.host' => self::pgsqlEnv('HOST', '127.0.0.1'),
            'nightowl.database.port' => (int) self::pgsqlEnv('PORT', '5432'),
            'nightowl.database.database' => $database,
            'nightowl.database.username' => self::pgsqlEnv('USERNAME', 'postgres'),
            'nightowl.database.password' => self::pgsqlEnv('PASSWORD', ''),
            'nightowl.storage_v2' => true,
            'nightowl.environment' => 'testing',
            'nightowl.drain_connection.connect_timeout' => 2,
            // Claims and counters in a file store, so a forked worker shares them.
            'ops.telemetry.cache_store' => 'telemetry_file',
            'cache.stores.telemetry_file' => ['driver' => 'file', 'path' => $this->telemetryCacheDir],
            ...$config,
        ], providers: [NightOwlAgentServiceProvider::class]);

        if (! self::$nightOwlMigrated) {
            expect(Artisan::call('nightowl:migrate', ['--no-backfill' => true]))->toBe(0);
            self::$nightOwlMigrated = true;
        }

        $this->nightOwl()->statement('TRUNCATE '.implode(', ', self::nightOwlTables()).' RESTART IDENTITY CASCADE');
    }

    protected function tearDownNightOwlPostgres(): void
    {
        foreach ($this->nightOwlLocks as $pdo) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }

        $this->nightOwlLocks = [];

        if ($this->telemetryCacheDir !== null && is_dir($this->telemetryCacheDir)) {
            $this->app?->make('files')->deleteDirectory($this->telemetryCacheDir);
        }

        $this->telemetryCacheDir = null;
    }

    /**
     * @return list<string> the platform module's truncate list
     */
    protected static function nightOwlTables(): array
    {
        $tables = [];

        foreach (['request', 'exception', 'exception_server', 'job', 'query', 'outgoing_request', 'cache', 'command', 'scheduled_task'] as $type) {
            array_push($tables, "nightowl_{$type}_rollups", "nightowl_{$type}_hourly_rollups", "nightowl_{$type}_daily_rollups");
        }

        foreach (['requests', 'queries', 'exceptions', 'logs', 'cache_events', 'outgoing_requests', 'jobs', 'commands', 'scheduled_tasks'] as $type) {
            $tables[] = "nightowl_{$type}_v2";
        }

        array_push($tables, 'nightowl_dict_string', 'nightowl_dict_sql', 'nightowl_dict_route', 'nightowl_dict_trace', 'nightowl_issues', 'nightowl_issue_comments', 'nightowl_issue_activity');

        return $tables;
    }

    /** The `nightowl` connection NightOwl's provider registers. */
    protected function nightOwl(): ConnectionInterface
    {
        return DB::connection('nightowl');
    }

    protected function rows(string $table): int
    {
        return (int) $this->nightOwl()->scalar("SELECT COUNT(*) FROM {$table}");
    }

    /** SUM(call_count) of nightowl_request_rollups, 0 when empty. */
    protected function requestCalls(): int
    {
        return (int) ($this->nightOwl()->scalar('SELECT SUM(call_count) FROM nightowl_request_rollups') ?? 0);
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function fixture(string $name): array
    {
        $path = dirname(__DIR__)."/Fixtures/Telemetry/{$name}.json";
        $records = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($records) || ! array_is_list($records)) {
            throw new RuntimeException("Telemetry fixture {$name} is not a list of records.");
        }

        /** @var list<array<string, mixed>> $records */
        return $records;
    }

    /**
     * Hold ACCESS EXCLUSIVE on a table from a separate connection, until the
     * returned PDO rolls back (or the test ends).
     */
    protected function lockTable(string $table): PDO
    {
        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=%s', self::pgsqlEnv('HOST', '127.0.0.1'), (int) self::pgsqlEnv('PORT', '5432'), self::pgsqlEnv('DATABASE', '')),
            self::pgsqlEnv('USERNAME', 'postgres'),
            self::pgsqlEnv('PASSWORD', ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 2],
        );

        $pdo->beginTransaction();
        $pdo->exec("LOCK TABLE {$table} IN ACCESS EXCLUSIVE MODE");

        $this->nightOwlLocks[] = $pdo;

        return $pdo;
    }

    /** Skips unless this process can fork and SIGKILL a child. */
    protected function needsFork(): void
    {
        if (! extension_loaded('pcntl') || ! extension_loaded('posix')) {
            $this->markTestSkipped('pcntl and posix are needed to fork and SIGKILL a worker process.');
        }
    }

    /**
     * Point the NightOwl writer (not the `nightowl` assertion connection,
     * which was registered at boot) at another endpoint, e.g. a fault proxy.
     * sslmode=disable so the proxy sees plain protocol frames.
     */
    protected function pointWriterAt(string $host, int $port): void
    {
        config([
            'nightowl.database.host' => $host,
            'nightowl.database.port' => $port,
            'nightowl.database.sslmode' => 'disable',
        ]);
    }

    /** @return array{0: string, 1: int} the real PostgreSQL host and port */
    protected function upstreamPostgres(): array
    {
        return [self::pgsqlEnv('HOST', '127.0.0.1'), (int) self::pgsqlEnv('PORT', '5432')];
    }

    private static function pgsqlEnv(string $name, string $default): string
    {
        $value = getenv('OPS_TEST_PGSQL_'.$name);

        return $value === false || $value === '' ? $default : $value;
    }
}
