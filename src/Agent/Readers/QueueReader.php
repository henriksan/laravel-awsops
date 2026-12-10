<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent\Readers;

use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use LaravelAwsOps\Support\ReadOutcome;
use Throwable;

/**
 * Queue depths and the newest failed jobs of this app, read through
 * Laravel's own queue connection and failer. A failed job is reduced to
 * its id, connection, queue, display name, exception class and time:
 * payloads and exception messages can hold secrets and never leave.
 *
 * For a Redis queue, size() runs Laravel's own read-only Lua script
 * (LLEN plus ZCARD of the delayed and reserved sets) on the host's queue
 * connection; it writes nothing.
 */
final class QueueReader
{
    public const int MaxFailedJobs = 50;

    public function read(): ReadOutcome
    {
        $connection = self::connectionName();

        return ReadOutcome::ok([
            'connection' => $connection,
            'driver' => self::stringOrNull(config("queue.connections.{$connection}.driver")),
            'queues' => array_map(static fn (string $name): array => [
                'name' => $name,
                'size' => self::size($connection, $name),
            ], self::queueNames($connection)),
            'failed' => self::failed(),
        ]);
    }

    private static function connectionName(): string
    {
        $configured = config('ops.agent.queues.connection');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return (string) config('queue.default');
    }

    /**
     * @return list<string>
     */
    private static function queueNames(string $connection): array
    {
        $configured = config('ops.agent.queues.names');
        $names = is_array($configured)
            ? array_values(array_filter($configured, static fn (mixed $name): bool => is_string($name) && $name !== ''))
            : [];

        if ($names !== []) {
            return $names;
        }

        $default = config("queue.connections.{$connection}.queue");

        return [is_string($default) && $default !== '' ? $default : 'default'];
    }

    private static function size(string $connection, string $name): ?int
    {
        try {
            return (int) Queue::connection($connection)->size($name);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{count: int, jobs: list<array<string, mixed>>}
     */
    private static function failed(): array
    {
        $failer = app('queue.failer');
        $ids = (array) $failer->ids();
        $jobs = [];

        foreach (array_slice($ids, 0, self::MaxFailedJobs) as $id) {
            $record = $failer->find($id);

            if ($record === null) {
                continue;
            }

            $jobs[] = self::job((array) $record, $id);
        }

        return ['count' => count($ids), 'jobs' => $jobs];
    }

    /**
     * @param  array<array-key, mixed>  $record
     * @return array<string, mixed>
     */
    private static function job(array $record, mixed $id): array
    {
        $payload = is_string($record['payload'] ?? null) ? json_decode($record['payload'], true) : null;
        $displayName = is_array($payload) && is_string($payload['displayName'] ?? null)
            ? mb_substr($payload['displayName'], 0, 255)
            : null;

        return [
            'id' => is_int($id) || is_string($id) ? $id : null,
            'connection' => self::stringOrNull($record['connection'] ?? null),
            'queue' => self::stringOrNull($record['queue'] ?? null),
            'job' => $displayName,
            'exception' => self::exceptionClass($record['exception'] ?? null),
            'failed_at' => self::time($record['failed_at'] ?? null),
        ];
    }

    private static function exceptionClass(mixed $exception): ?string
    {
        if (! is_string($exception) || preg_match('/^\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)/', $exception, $match) !== 1) {
            return null;
        }

        return mb_substr($match[1], 0, 255);
    }

    private static function time(mixed $value): ?string
    {
        try {
            if ($value instanceof DateTimeInterface) {
                return Carbon::instance($value)->toIso8601String();
            }

            return is_string($value) && $value !== '' ? Carbon::parse($value)->toIso8601String() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? mb_substr($value, 0, 255) : null;
    }
}
