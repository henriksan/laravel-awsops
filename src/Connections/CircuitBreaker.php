<?php

declare(strict_types=1);

namespace LaravelAwsOps\Connections;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * One circuit breaker per registry app key, kept in the console cache
 * (ops.fleet.cache_store, null: the default store).
 *
 * Closed, every call is allowed. After ops.fleet.breaker.failures failed
 * calls without a success in between it opens: no call is allowed for
 * ops.fleet.breaker.cooldown_seconds. Then it is half-open and lets
 * exactly one caller through as a probe; the probe's success closes it
 * and resets the count, its failure re-opens it for another full
 * cool-off. Callers decide what a failure is.
 *
 * It fails open: when the cache throws, every call is allowed, nothing
 * is recorded and nothing is thrown.
 */
final class CircuitBreaker
{
    private const string StatePrefix = 'ops-fleet:breaker:';

    private const string ProbePrefix = 'ops-fleet:probe:';

    /** How long a breaker's state is kept without a new failure. */
    private const int StateTtlSeconds = 86400;

    public function __construct(private readonly Repository $config) {}

    public function allows(string $key): bool
    {
        try {
            $openedAt = $this->state($key)['opened_at'];

            if ($openedAt === null) {
                return true;
            }

            $cooldown = self::cooldown($this->config);

            if (now()->getTimestamp() - $openedAt < $cooldown) {
                return false;
            }

            return $this->store()->add(self::ProbePrefix.$key, 1, $cooldown);
        } catch (Throwable) {
            return true;
        }
    }

    public function recordFailure(string $key): void
    {
        try {
            $state = $this->state($key);
            $state['failures']++;

            if ($state['opened_at'] !== null) {
                // A failed probe (or a failure while open): a full cool-off again.
                $state['opened_at'] = now()->getTimestamp();
                $this->store()->forget(self::ProbePrefix.$key);
            } elseif ($state['failures'] >= self::failures($this->config)) {
                $state['opened_at'] = now()->getTimestamp();
            }

            $this->store()->put(self::StatePrefix.$key, $state, self::StateTtlSeconds);
        } catch (Throwable) {
            // Fail open: a broken cache records nothing.
        }
    }

    public function recordSuccess(string $key): void
    {
        try {
            $this->store()->forget(self::StatePrefix.$key);
            $this->store()->forget(self::ProbePrefix.$key);
        } catch (Throwable) {
            // Fail open.
        }
    }

    /** Seconds until the breaker is half-open; null while closed (or the cache is broken). */
    public function retryIn(string $key): ?int
    {
        try {
            $openedAt = $this->state($key)['opened_at'];

            if ($openedAt === null) {
                return null;
            }

            return max(0, self::cooldown($this->config) - (now()->getTimestamp() - $openedAt));
        } catch (Throwable) {
            return null;
        }
    }

    /** ops.fleet.breaker.failures, in [1, 20]; default 3. */
    public static function failures(?Repository $config = null): int
    {
        return self::clampInt(self::read($config, 'ops.fleet.breaker.failures'), 1, 20, 3);
    }

    /** ops.fleet.breaker.cooldown_seconds, in [1, 3600]; default 30. */
    public static function cooldown(?Repository $config = null): int
    {
        return self::clampInt(self::read($config, 'ops.fleet.breaker.cooldown_seconds'), 1, 3600, 30);
    }

    /** ops.fleet.timeout in seconds, connect and total, in [0.1, 30]; default 2. */
    public static function timeout(?Repository $config = null): float
    {
        $value = self::read($config, 'ops.fleet.timeout');

        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
            return 2.0;
        }

        return max(0.1, min(30.0, (float) $value));
    }

    /** ops.fleet.read_retries, in [0, 3]; default 1. */
    public static function readRetries(?Repository $config = null): int
    {
        return self::clampInt(self::read($config, 'ops.fleet.read_retries'), 0, 3, 1);
    }

    /**
     * @return array{failures: int, opened_at: int|null}
     */
    private function state(string $key): array
    {
        $state = $this->store()->get(self::StatePrefix.$key);

        return [
            'failures' => is_array($state) && is_int($state['failures'] ?? null) ? $state['failures'] : 0,
            'opened_at' => is_array($state) && is_int($state['opened_at'] ?? null) ? $state['opened_at'] : null,
        ];
    }

    private function store(): CacheRepository
    {
        $name = $this->config->get('ops.fleet.cache_store');

        return Cache::store(is_string($name) && $name !== '' ? $name : null);
    }

    private static function read(?Repository $config, string $key): mixed
    {
        return ($config ?? app('config'))->get($key);
    }

    private static function clampInt(mixed $value, int $min, int $max, int $default): int
    {
        if (is_string($value) && preg_match('/^-?\d+\z/', $value) === 1) {
            $value = (int) $value;
        }

        if (! is_int($value)) {
            return $default;
        }

        return max($min, min($max, $value));
    }
}
