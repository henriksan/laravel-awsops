<?php

declare(strict_types=1);

namespace LaravelAwsOps\Apm;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LaravelAwsOps\Support\ReadOutcome;
use PDOException;
use Throwable;

/**
 * NightOwl's database, read through ops.apm.connection: a connection the
 * host defines with a SELECT-only login. Every read goes through read(), so
 * a page shows "not configured" or "unavailable" instead of failing.
 */
class NightOwlDatabase
{
    public const string NotConfigured = 'APM is not configured (ops.apm.connection).';

    /** ops.apm.connection, or null when APM is not configured. */
    public static function connectionName(): ?string
    {
        $name = config('ops.apm.connection');

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    public static function isConfigured(): bool
    {
        return self::connectionName() !== null;
    }

    public function connection(): ConnectionInterface
    {
        $name = self::connectionName() ?? throw new \RuntimeException(self::NotConfigured);

        return DB::connection($name);
    }

    /**
     * @template T
     *
     * @param  Closure(ConnectionInterface): T  $read
     * @return ReadOutcome holding T
     */
    public function read(Closure $read): ReadOutcome
    {
        if (! self::isConfigured()) {
            return ReadOutcome::unavailable(self::NotConfigured);
        }

        try {
            return ReadOutcome::ok($read($this->connection()));
        } catch (Throwable $e) {
            // The message can carry the host and SQL: logged, not shown.
            Log::warning('Ops: NightOwl read failed', ['exception' => $e::class, 'message' => $e->getMessage()]);

            return ReadOutcome::unavailable('NightOwl data is unavailable: '.self::cause($e));
        }
    }

    /**
     * What went wrong, from the SQLSTATE alone (it names no host, login or
     * SQL), with generic advice.
     */
    public static function cause(Throwable $e): string
    {
        $state = $e instanceof QueryException || $e instanceof PDOException ? (string) ($e->errorInfo[0] ?? $e->getCode()) : '';

        return match (true) {
            $state === '42P01' => 'NightOwl\'s tables are not there yet. Run NightOwl\'s migrations on its database, then reload.',
            $state === '42501' => 'the APM connection\'s login may not read NightOwl\'s tables. Grant it SELECT on them once NightOwl has created them.',
            in_array($state, ['28P01', '28000'], true) => 'the APM connection\'s login was refused. Check the credentials of the connection named in ops.apm.connection.',
            $state === '3D000' => 'there is no NightOwl database. Create it, or point ops.apm.connection at the one NightOwl writes to.',
            str_starts_with($state, '08') || $state === '7' => 'the NightOwl database could not be reached. Check the host and port of the connection named in ops.apm.connection.',
            $state !== '' => "the NightOwl database refused the read (SQLSTATE {$state}).",
            default => 'the NightOwl database could not be read ('.class_basename($e).').',
        };
    }
}
