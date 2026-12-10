<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent\Readers;

use LaravelAwsOps\Redis\ReadOnlyRedis;
use LaravelAwsOps\Support\ReadOutcome;
use Throwable;

/**
 * The default cache store and, when it is Redis or Valkey, a few INFO
 * fields and the key count, read through ReadOnlyRedis only. Hosts,
 * paths and configuration are never returned.
 */
final class CacheReader
{
    /** @var list<string> */
    public const array InfoSections = ['server', 'memory', 'stats', 'clients'];

    /** @var list<string> */
    public const array InfoFields = [
        'redis_version', 'uptime_in_seconds', 'used_memory', 'used_memory_peak', 'maxmemory',
        'maxmemory_policy', 'connected_clients', 'keyspace_hits', 'keyspace_misses',
        'evicted_keys', 'expired_keys',
    ];

    public function read(): ReadOutcome
    {
        $store = (string) config('cache.default');
        $driver = config("cache.stores.{$store}.driver");
        $driver = is_string($driver) ? $driver : null;
        $redis = null;

        if ($driver === 'redis') {
            $connection = config("cache.stores.{$store}.connection");

            try {
                $redis = self::redis(ReadOnlyRedis::forConnection(is_string($connection) && $connection !== '' ? $connection : 'default'));
            } catch (Throwable) {
                return ReadOutcome::unavailable('Redis did not answer on the cache store\'s connection.');
            }
        }

        return ReadOutcome::ok(['store' => $store, 'driver' => $driver, 'redis' => $redis]);
    }

    /**
     * @return array<string, int|string|null>
     */
    private static function redis(ReadOnlyRedis $redis): array
    {
        $info = [];

        foreach (self::InfoSections as $section) {
            $info = [...$info, ...$redis->info($section)];
        }

        $fields = [];

        foreach (self::InfoFields as $field) {
            $fields[$field] = self::scalar($info[$field] ?? null);
        }

        $fields['keys'] = $redis->dbsize();

        return $fields;
    }

    private static function scalar(mixed $value): int|string|null
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value)) {
            return preg_match('/^-?\d+\z/', $value) === 1 ? (int) $value : mb_substr($value, 0, 255);
        }

        return is_float($value) ? (int) $value : null;
    }
}
