<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent\Readers;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use LaravelAwsOps\Support\ReadOutcome;
use Throwable;

/**
 * The default database connection: driver, server version, size and, where
 * the server keeps statement statistics, the ten slowest statements with
 * every quoted literal replaced by '?'. The database name, host, port and
 * username are never returned.
 */
final class DatabaseReader
{
    public const int MaxSlowQueries = 10;

    public const int MaxStatementLength = 500;

    private const string MysqlSize = 'select sum(data_length + index_length) as bytes from information_schema.tables where table_schema = database()';

    private const string PgsqlSize = 'select pg_database_size(current_database()) as bytes';

    private const string MysqlSlow = 'select digest_text as statement, count_star as calls, round(avg_timer_wait / 1000000000, 2) as avg_ms from performance_schema.events_statements_summary_by_digest where schema_name = database() and digest_text is not null order by avg_timer_wait desc limit 10';

    private const string PgsqlSlow = <<<'SQL'
        select query as statement, calls, round(mean_exec_time::numeric, 2) as avg_ms from pg_stat_statements where dbid = (select oid from pg_database where datname = current_database()) and query ~* '^\s*(select|insert|update|delete|with)\s' order by mean_exec_time desc limit 10
        SQL;

    public function __construct(private readonly ConnectionInterface&Connection $connection) {}

    public function read(): ReadOutcome
    {
        $driver = $this->connection->getDriverName();

        return ReadOutcome::ok([
            'connection' => $this->connection->getName(),
            'driver' => $driver,
            'server_version' => $this->serverVersion(),
            'size_bytes' => $this->sizeBytes($driver),
            'slow_queries' => $this->slowQueries($driver),
        ]);
    }

    private function serverVersion(): ?string
    {
        try {
            return mb_substr($this->connection->getServerVersion(), 0, 255);
        } catch (Throwable) {
            return null;
        }
    }

    private function sizeBytes(string $driver): ?int
    {
        try {
            return match ($driver) {
                'sqlite' => $this->firstInt('pragma page_count') * $this->firstInt('pragma page_size'),
                'mysql', 'mariadb' => $this->firstInt(self::MysqlSize),
                'pgsql' => $this->firstInt(self::PgsqlSize),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<array{statement: string, calls: int, avg_ms: float}>|null
     */
    private function slowQueries(string $driver): ?array
    {
        $sql = match ($driver) {
            'mysql', 'mariadb' => self::MysqlSlow,
            'pgsql' => trim(self::PgsqlSlow),
            default => null,
        };

        if ($sql === null) {
            return null;
        }

        try {
            $rows = array_slice($this->connection->select($sql), 0, self::MaxSlowQueries);
        } catch (Throwable) {
            return null;
        }

        $queries = [];

        foreach ($rows as $row) {
            $row = (array) $row;

            if (! is_string($row['statement'] ?? null)) {
                continue;
            }

            $queries[] = [
                'statement' => mb_substr(self::withoutLiterals($row['statement']), 0, self::MaxStatementLength),
                'calls' => is_numeric($row['calls'] ?? null) ? (int) $row['calls'] : 0,
                'avg_ms' => is_numeric($row['avg_ms'] ?? null) ? (float) $row['avg_ms'] : 0.0,
            ];
        }

        return $queries;
    }

    public static function withoutLiterals(string $statement): string
    {
        return (string) preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "'?'", $statement);
    }

    /**
     * The first column of the first row, as an integer.
     */
    private function firstInt(string $sql): int
    {
        $rows = $this->connection->select($sql);
        $first = (array) ($rows[0] ?? []);
        $value = reset($first);

        return is_numeric($value) ? (int) $value : 0;
    }
}
